<?php

namespace App\Http\Controllers;

use App\Actions\Stock\CancelTransfer;
use App\Actions\Stock\ReceiveTransfer;
use App\Actions\Stock\SendTransfer;
use App\Actions\Stock\SettleTransfer;
use App\Enums\TransferStatus;
use App\Exceptions\StockRuleViolation;
use App\Http\Controllers\Concerns\AnnouncesReplay;
use App\Models\Device;
use App\Models\Product;
use App\Models\Shop;
use App\Models\StockTransfer;
use App\Support\Imei;
use App\Support\ShopContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class StockTransferController extends Controller
{
    use AnnouncesReplay;

    private const TABS = ['recevoir' => 'À recevoir', 'envoyes' => 'Envoyés', 'regler' => 'À régler', 'historique' => 'Historique'];

    public function index(Request $request, ShopContext $context): View
    {
        $tab = array_key_exists($request->query('onglet'), self::TABS) ? $request->query('onglet') : 'recevoir';
        $shopId = $context->shopId();

        $transfers = StockTransfer::query()
            ->with(['fromShop', 'toShop'])->withCount('items')
            ->when($tab === 'recevoir', fn ($q) => $q->where('status', TransferStatus::EnTransit)
                ->when($shopId, fn ($q) => $q->where('to_shop_id', $shopId)))
            ->when($tab === 'envoyes', fn ($q) => $q->where('status', TransferStatus::EnTransit)
                ->when($shopId, fn ($q) => $q->where('from_shop_id', $shopId)))
            ->when($tab === 'regler', fn ($q) => $q->where('status', TransferStatus::ARegler))
            ->latest('sent_at')->latest('id')
            ->paginate(25)->withQueryString();

        return view('transfers.index', ['transfers' => $transfers, 'tab' => $tab, 'tabs' => self::TABS, 'shopId' => $shopId]);
    }

    public function create(Request $request, ShopContext $context): View
    {
        $user = $request->user();
        $fromId = $context->shopId();

        return view('transfers.create', [
            'config' => [
                'userId' => $user->id,
                'idempotencyKey' => $request->old('idempotency_key') ?: (string) Str::uuid(),
                'old' => $request->old() ?: null,
                'errors' => (object) ($request->session()->get('errors')?->getBag('default')->toArray() ?? []),
                'lookupUrl' => route('transferts.imei'),
                'products' => $fromId
                    ? Product::with('accessory')->where('quantity', '>', 0)->get()
                        ->sortBy('accessory.name')
                        ->map(fn (Product $p) => ['id' => $p->id, 'label' => $p->accessory->name, 'available' => $p->quantity])->values()
                    : [],
            ],
            'needsShop' => $fromId === null,
            'shops' => Shop::active()->orderBy('city')->get(),
            'fromId' => $fromId,
        ]);
    }

    public function store(Request $request, ShopContext $context, SendTransfer $action): RedirectResponse
    {
        abort_unless($request->user()->can('transferts.valider'), 403);

        if (! $context->isAllShops()) {
            $request->merge(['from_shop_id' => $context->shopId()]);
        }

        $data = $request->validate([
            'from_shop_id' => ['required', 'integer', Rule::exists('shops', 'id')->where('is_active', true)],
            'to_shop_id' => ['required', 'integer', Rule::exists('shops', 'id')],
            'idempotency_key' => ['required', 'uuid'],
            'note' => ['nullable', 'string', 'max:500'],
            'imeis' => ['array'],
            'imeis.*' => ['nullable', 'string', 'max:30'],
            'accessories' => ['array'],
            'accessories.*.product_id' => ['required', 'integer'],
            'accessories.*.quantity' => ['required', 'integer', 'min:0', 'max:100000'],
        ], [], ['from_shop_id' => "boutique d'envoi", 'to_shop_id' => 'boutique de destination']);

        $data['imeis'] = array_values(array_filter($data['imeis'] ?? [], fn ($imei) => trim((string) $imei) !== ''));

        try {
            $transfer = $action->handle($request->user(), $data);
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages($e->errors);
        }

        // `transfer_sent` vide le brouillon du navigateur, au rejeu aussi.
        return $this->announceOnce(
            $transfer, $transfer->from_shop_id, route('transferts.show', $transfer), route('transferts.index'),
            'Transfert envoyé.', "transfert {$transfer->number} envoyé",
        )->with('transfer_sent', true);
    }

    /** Vérification d'un IMEI à la saisie : seulement dans la boutique d'envoi, réponse générique sinon. */
    public function lookup(Request $request, ShopContext $context): JsonResponse
    {
        abort_unless($request->user()->can('transferts.valider'), 403);

        $device = Device::with('phoneModel')
            ->when($context->isAllShops() && $request->integer('from'), fn ($q) => $q->where('shop_id', $request->integer('from')))
            ->where('imei', Imei::normalize((string) $request->query('imei')))
            ->whereIn('status', SendTransfer::SENDABLE)
            ->first();

        if (! $device) {
            return response()->json(['message' => 'IMEI introuvable dans le stock à envoyer.'], 404);
        }

        return response()->json(['model' => $device->phoneModel->label(), 'sale_price' => $device->sale_price]);
    }

    public function show(Request $request, StockTransfer $transfer): View
    {
        $transfer->load(['fromShop', 'toShop', 'items.item', 'extras', 'sender', 'receiver', 'canceller', 'settler']);

        return view('transfers.show', ['transfer' => $transfer, 'lines' => $this->lines($transfer)]);
    }

    public function cancel(Request $request, StockTransfer $transfer, CancelTransfer $action): RedirectResponse
    {
        if ($redirect = $this->alreadyDone($request, $transfer, TransferStatus::EnTransit)) {
            return $redirect;
        }
        abort_unless(CancelTransfer::allowed($request->user(), $transfer), 403);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        try {
            $action->handle($request->user(), $transfer, $data['reason'] ?? null);
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages($e->errors);
        }

        return redirect()->route('transferts.show', $transfer)->with('status', 'Transfert annulé : les articles sont de retour en stock.');
    }

    public function receiveForm(Request $request, StockTransfer $transfer): View|RedirectResponse
    {
        if ($redirect = $this->alreadyDone($request, $transfer, TransferStatus::EnTransit)) {
            return $redirect;
        }
        abort_unless(ReceiveTransfer::allowed($request->user(), $transfer), 403);
        $transfer->load(['fromShop', 'toShop', 'items.item']);

        return view('transfers.receive', ['transfer' => $transfer, 'lines' => $this->lines($transfer)]);
    }

    public function receive(Request $request, StockTransfer $transfer, ReceiveTransfer $action): RedirectResponse
    {
        if ($redirect = $this->alreadyDone($request, $transfer, TransferStatus::EnTransit)) {
            return $redirect;
        }
        abort_unless(ReceiveTransfer::allowed($request->user(), $transfer), 403);

        $data = $request->validate([
            'received_devices' => ['array'],
            'received_devices.*' => ['integer'],
            'received' => ['array'],
            'received.*' => ['required', 'integer', 'min:0', 'max:100000'],
            'extra_imeis' => ['array'],
            'extra_imeis.*' => ['nullable', 'string', 'max:30'],
        ], [], ['received.*' => 'quantité reçue']);

        $checked = array_map('intval', $data['received_devices'] ?? []);
        $missing = $transfer->items()->where('item_type', 'device')->pluck('id')
            ->reject(fn ($id) => in_array($id, $checked, true))->values()->all();

        try {
            $transfer = $action->handle($request->user(), $transfer, [
                'missing_item_ids' => $missing,
                'received' => $data['received'] ?? [],
                'extra_imeis' => $data['extra_imeis'] ?? [],
            ]);
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages($e->errors);
        }

        return redirect()->route('transferts.show', $transfer)->with('status', $transfer->status === TransferStatus::Recu
            ? 'Réception confirmée : les articles sont dans votre stock.'
            : 'Réception enregistrée avec un écart : le patron va le régler.');
    }

    public function settleForm(Request $request, StockTransfer $transfer): View|RedirectResponse
    {
        if ($request->user()->isPatron() && ($redirect = $this->alreadyDone($request, $transfer, TransferStatus::ARegler))) {
            return $redirect;
        }
        abort_unless(SettleTransfer::allowed($request->user(), $transfer), 403);
        $transfer->load(['fromShop', 'toShop', 'items.item', 'extras']);

        return view('transfers.settle', ['transfer' => $transfer, 'lines' => $this->lines($transfer)->filter(fn ($l) => $l['difference'])]);
    }

    public function settle(Request $request, StockTransfer $transfer, SettleTransfer $action): RedirectResponse
    {
        if ($request->user()->isPatron() && ($redirect = $this->alreadyDone($request, $transfer, TransferStatus::ARegler))) {
            return $redirect;
        }
        abort_unless(SettleTransfer::allowed($request->user(), $transfer), 403);

        $data = $request->validate([
            'resolutions' => ['array'],
            'resolutions.*' => ['string', Rule::in([...SettleTransfer::MISSING, ...SettleTransfer::EXTRA])],
            'note' => ['required', 'string', 'max:1000'],
        ]);

        try {
            $action->handle($request->user(), $transfer, $data['resolutions'] ?? [], $data['note']);
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages($e->errors);
        }

        return redirect()->route('transferts.show', $transfer)->with('status', 'Écart réglé, transfert clôturé.');
    }

    /**
     * Formulaire renvoyé après coup (bouton retour, double envoi) par quelqu'un de l'une des deux boutiques :
     * le transfert a déjà changé de statut, on le montre au lieu d'un refus.
     */
    private function alreadyDone(Request $request, StockTransfer $transfer, TransferStatus $expected): ?RedirectResponse
    {
        if ($transfer->status === $expected) {
            return null;
        }

        $user = $request->user();
        $involved = $user->isPatron() || in_array($user->shop_id, [$transfer->from_shop_id, $transfer->to_shop_id], true);
        $message = $expected === TransferStatus::ARegler ? "Ce transfert n'a pas ou plus d'écart à régler." : 'Ce transfert a déjà été reçu ou annulé.';

        return $involved ? redirect()->route('transferts.show', $transfer)->with('warning', $message) : null;
    }

    /**
     * Lignes lisibles, sans coût (le coût d'un transfert n'est jamais affiché).
     *
     * @return Collection<int, array{id: int, device: bool, label: string, imei: ?string, sale_price: ?int, sent: int, received: ?int, difference: ?int, resolution: ?string, url: ?string}>
     */
    private function lines(StockTransfer $transfer): Collection
    {
        return $transfer->items->map(function ($item) {
            $model = $item->item;
            $device = $item->isDevice();

            return [
                'id' => $item->id,
                'device' => $device,
                'label' => $device ? $model?->phoneModel?->label() : $model?->accessory?->name,
                'imei' => $device ? $model?->imei : null,
                'sale_price' => $model?->sale_price,
                'sent' => $item->quantity_sent,
                'received' => $item->quantity_received,
                'difference' => $item->difference(),
                'resolution' => $item->resolution,
                'url' => $device && $model && Device::whereKey($model->id)->exists() ? route('appareils.show', $model) : null,
            ];
        });
    }
}
