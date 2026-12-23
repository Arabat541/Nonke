<?php

namespace App\Http\Controllers;

use App\Actions\AfterSales\ExchangeDevice;
use App\Actions\AfterSales\FinishRepair;
use App\Actions\AfterSales\OpenAfterSale;
use App\Actions\AfterSales\RefundAfterSale;
use App\Actions\AfterSales\RefuseAfterSale;
use App\Actions\AfterSales\StartRepair;
use App\Enums\AfterSaleStatus;
use App\Enums\CashBucket;
use App\Enums\CashPlace;
use App\Enums\PaymentKind;
use App\Exceptions\StockRuleViolation;
use App\Http\Controllers\Concerns\AnnouncesReplay;
use App\Http\Requests\PaymentPartsRequest;
use App\Models\Activity;
use App\Models\AfterSale;
use App\Models\Device;
use App\Support\Imei;
use App\Support\ShopContext;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * SAV : liste, ouverture par IMEI, fiche avec les décisions (droits par allowed()), reçus.
 * Un second envoi d'une décision déjà traitée renvoie à la fiche avec « Ce SAV est déjà traité. ».
 */
class AfterSaleController extends Controller
{
    use AnnouncesReplay;

    private const ALREADY_DONE = 'Ce SAV est déjà traité.';

    public function index(Request $request, ShopContext $context): View
    {
        $statuses = array_column(AfterSaleStatus::cases(), 'value');
        $status = in_array($request->query('statut'), $statuses, true) ? $request->query('statut') : null;

        return view('after-sales.index', [
            'afterSales' => AfterSale::query()
                ->with(['sale.customer', 'sale.tradeIn', 'device.phoneModel', 'shop'])
                ->when($status, fn ($q) => $q->where('status', $status))
                ->latest('id')->paginate(25)->withQueryString(),
            'status' => $status,
            'showShop' => $context->shopId() === null,
        ]);
    }

    public function create(Request $request): View
    {
        return view('after-sales.create', [
            'imei' => Imei::normalize((string) $request->query('imei', '')),
            'idempotencyKey' => (string) Str::uuid(),
        ]);
    }

    public function store(Request $request, OpenAfterSale $action): RedirectResponse
    {
        $data = $request->validate([
            'imei' => ['required', 'string', 'max:30'],
            'reason' => ['required', 'string', 'max:500'],
            'idempotency_key' => ['required', 'uuid'],
        ], [], ['imei' => 'IMEI', 'reason' => 'motif du retour']);

        // Avant l'IMEI : au rejeu, il a pu être changé.
        if ($existing = $action->existing($request->user(), $data['idempotency_key'])) {
            return $this->announceOpened($existing);
        }

        $device = Device::withoutGlobalScope('shop')->where('imei', Imei::normalize($data['imei']))->first();
        if (! $device) {
            throw ValidationException::withMessages(['imei' => 'IMEI introuvable dans le stock de cette boutique.']);
        }

        $afterSale = $this->run(fn () => $action->handle($request->user(), $device, $data['reason'], $data['idempotency_key']));

        return $this->announceOpened($afterSale);
    }

    private function announceOpened(AfterSale $afterSale): RedirectResponse
    {
        return $this->announceOnce(
            $afterSale, $afterSale->shop_id, route('sav.show', $afterSale), route('sav.index'),
            "SAV {$afterSale->number} ouvert.", "SAV {$afterSale->number} ouvert",
        );
    }

    public function show(Request $request, AfterSale $afterSale, ExchangeDevice $exchange): View
    {
        $user = $request->user();
        $afterSale->load(['sale.customer', 'saleItem', 'device.phoneModel', 'replacement.phoneModel', 'opener', 'decider', 'closer', 'previous', 'next', 'payments.user']);

        // Aperçu d'un échange : remplaçant et complément pour l'IMEI saisi.
        $quote = null;
        $quoteError = null;
        $replacementImei = Imei::normalize((string) $request->query('remplacant', ''));
        if ($replacementImei !== '' && ExchangeDevice::allowed($user, $afterSale)) {
            try {
                $quote = $exchange->quote($afterSale, $replacementImei);
            } catch (StockRuleViolation $e) {
                $quoteError = $e->errors['imei'] ?? reset($e->errors);
            }
        }

        $deviceIds = array_filter([$afterSale->device_id, $afterSale->replacement_device_id]);

        return view('after-sales.show', [
            'afterSale' => $afterSale,
            'showCosts' => $user->can('marges.voir'),
            'visibleDevices' => Device::whereIn('id', $deviceIds)->pluck('id')->all(),
            // Troc : l'ancien téléphone, s'il peut encore être rendu avec le complément.
            'returnable' => $afterSale->sale->tradeIn?->returnableDevice(),
            'can' => [
                'repair' => StartRepair::allowed($user, $afterSale),
                'finish' => FinishRepair::allowed($user, $afterSale),
                'exchange' => ExchangeDevice::allowed($user, $afterSale),
                'refund' => RefundAfterSale::allowed($user, $afterSale),
                'refuse' => RefuseAfterSale::allowed($user, $afterSale),
            ],
            'places' => array_values(array_filter(CashPlace::cases(), fn (CashPlace $place) => FinishRepair::allowed($user, $afterSale, $place)
                || RefundAfterSale::allowed($user, $afterSale, $place))),
            'replacementImei' => $replacementImei,
            'quote' => $quote,
            'quoteError' => $quoteError,
            'idempotencyKey' => (string) Str::uuid(),
            'history' => Activity::where('subject_type', $afterSale->getMorphClass())->where('subject_id', $afterSale->id)
                ->with('causer')->oldest('id')->get(),
        ]);
    }

    public function startRepair(Request $request, AfterSale $afterSale, StartRepair $action): RedirectResponse
    {
        if ($this->isDone($request, $afterSale, AfterSaleStatus::Ouvert)) {
            return $this->alreadyDone($afterSale);
        }
        abort_unless(StartRepair::allowed($request->user(), $afterSale), 403);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']], [], ['note' => 'note']);

        return $this->decide($afterSale, fn () => $action->handle($request->user(), $afterSale, $data['note'] ?? null), 'Réparation lancée.');
    }

    public function finishRepair(Request $request, AfterSale $afterSale, FinishRepair $action): RedirectResponse
    {
        if ($this->isDone($request, $afterSale, AfterSaleStatus::EnReparation)) {
            return $this->alreadyDone($afterSale);
        }
        $user = $request->user();
        abort_unless(FinishRepair::allowed($user, $afterSale), 403);
        $data = $request->validate([
            'repair_cost' => ['required', 'integer', 'min:0'],
            'place' => ['nullable', 'required_unless:repair_cost,0', Rule::enum(CashPlace::class)],
            'bucket' => ['nullable', 'required_unless:repair_cost,0', Rule::enum(CashBucket::class)],
            'reference' => ['nullable', 'string', 'max:100'],
        ], [], $this->cashAttributes() + ['repair_cost' => 'coût de la réparation']);

        $place = isset($data['place']) ? CashPlace::from($data['place']) : null;
        $this->ensurePlace(FinishRepair::allowed($user, $afterSale, $place));

        return $this->decide($afterSale, fn () => $action->handle(
            $user, $afterSale, $data['repair_cost'], $place,
            isset($data['bucket']) ? CashBucket::from($data['bucket']) : null, $data['reference'] ?? null,
        ), 'Réparation terminée.');
    }

    public function exchange(Request $request, AfterSale $afterSale, ExchangeDevice $action): RedirectResponse
    {
        if ($this->isDone($request, $afterSale, AfterSaleStatus::Ouvert)) {
            return $this->alreadyDone($afterSale);
        }
        abort_unless(ExchangeDevice::allowed($request->user(), $afterSale), 403);
        $data = $request->validate(PaymentPartsRequest::partRules() + [
            'imei' => ['required', 'string', 'max:30'],
            'idempotency_key' => ['required', 'uuid'],
        ], [], PaymentPartsRequest::partAttributes() + ['imei' => 'IMEI du remplaçant']);

        return $this->decide($afterSale, fn () => $action->handle(
            $request->user(), $afterSale, $data['imei'], $data['payments'] ?? [], $data['idempotency_key'],
        ), 'Appareil échangé.');
    }

    public function refund(Request $request, AfterSale $afterSale, RefundAfterSale $action): RedirectResponse
    {
        if ($this->isDone($request, $afterSale, AfterSaleStatus::Ouvert)) {
            return $this->alreadyDone($afterSale);
        }
        $user = $request->user();
        abort_unless(RefundAfterSale::allowed($user, $afterSale), 403);
        $data = $request->validate([
            'place' => ['required', Rule::enum(CashPlace::class)],
            'bucket' => ['required', Rule::enum(CashBucket::class)],
            'reference' => ['nullable', 'string', 'max:100'],
        ], [], $this->cashAttributes());

        $place = CashPlace::from($data['place']);
        $this->ensurePlace(RefundAfterSale::allowed($user, $afterSale, $place));

        return $this->decide($afterSale, fn () => $action->handle(
            $user, $afterSale, $place, CashBucket::from($data['bucket']), $data['reference'] ?? null,
        ), $afterSale->sale->isTradeIn()
            ? "Rendez au client son ancien téléphone et l'argent : l'appareil échangé revient en stock « à réparer »."
            : 'Client remboursé : l\'appareil revient en stock « à réparer ».');
    }

    public function refuse(Request $request, AfterSale $afterSale, RefuseAfterSale $action): RedirectResponse
    {
        if ($this->isDone($request, $afterSale, AfterSaleStatus::Ouvert)) {
            return $this->alreadyDone($afterSale);
        }
        abort_unless(RefuseAfterSale::allowed($request->user(), $afterSale), 403);
        $data = $request->validate(['decision_note' => ['required', 'string', 'max:500']], [], ['decision_note' => 'motif du refus']);

        return $this->decide($afterSale, fn () => $action->handle($request->user(), $afterSale, $data['decision_note']), 'SAV refusé.');
    }

    public function ticket(AfterSale $afterSale): View
    {
        return view('receipts.ticket', $this->receiptData($afterSale));
    }

    public function pdf(AfterSale $afterSale): Response
    {
        return Pdf::loadView('receipts.a5', $this->receiptData($afterSale))->setPaper('a5', 'portrait')
            ->stream('sav-'.$afterSale->number.'.pdf');
    }

    /** Données du reçu (ticket et PDF) : jamais de coût. */
    private function receiptData(AfterSale $afterSale): array
    {
        abort_unless($afterSale->hasReceipt(), 404);
        $afterSale->load(['shop', 'sale.customer', 'device.phoneModel', 'replacement.phoneModel', 'closer', 'payments', 'sale.tradeIn']);

        return [
            'afterSale' => $afterSale,
            'shop' => $afterSale->shop,
            'title' => 'SAV '.$afterSale->number,
            'body' => 'receipts._after-sale',
            'collected' => $afterSale->payments->where('kind', PaymentKind::Encaissement),
            'refund' => $afterSale->payments->firstWhere('kind', PaymentKind::Remboursement),
        ];
    }

    /** Le SAV n'est plus dans le statut attendu et l'utilisateur pouvait décider : c'est un second envoi. */
    private function isDone(Request $request, AfterSale $afterSale, AfterSaleStatus $expected): bool
    {
        return $afterSale->status !== $expected && $request->user()->can('sav.valider');
    }

    private function decide(AfterSale $afterSale, callable $fn, string $message): RedirectResponse
    {
        try {
            $fn();
        } catch (StockRuleViolation $e) {
            // Deux envois simultanés : le second voit le statut changé sous le verrou.
            if (($e->errors['after_sale'] ?? null) === self::ALREADY_DONE) {
                return $this->alreadyDone($afterSale);
            }
            throw ValidationException::withMessages($e->errors);
        }

        return redirect()->route('sav.show', $afterSale)->with('status', $message);
    }

    private function run(callable $fn): AfterSale
    {
        try {
            return $fn();
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages($e->errors);
        }
    }

    private function ensurePlace(bool $allowed): void
    {
        if (! $allowed) {
            throw ValidationException::withMessages(['place' => "Vous n'avez pas le droit de sortir de l'argent du coffre."]);
        }
    }

    private function alreadyDone(AfterSale $afterSale): RedirectResponse
    {
        return redirect()->route('sav.show', $afterSale)->with('warning', self::ALREADY_DONE);
    }

    /** @return array<string, string> */
    private function cashAttributes(): array
    {
        return ['place' => 'lieu', 'bucket' => 'moyen', 'reference' => 'référence'];
    }
}
