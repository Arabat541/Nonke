<?php

namespace App\Http\Controllers;

use App\Actions\Suppliers\AnswerSupplierReturnLine;
use App\Actions\Suppliers\CancelSupplierReturn;
use App\Actions\Suppliers\SendSupplierReturn;
use App\Enums\DeviceCondition;
use App\Enums\SupplierReturnOutcome;
use App\Enums\SupplierReturnStatus;
use App\Exceptions\StockRuleViolation;
use App\Http\Controllers\Concerns\AnnouncesSupplierWrite;
use App\Models\Device;
use App\Models\Product;
use App\Models\Shop;
use App\Models\Supplier;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnLine;
use App\Models\User;
use App\Support\Imei;
use App\Support\ShopContext;
use App\Support\SupplierAccess;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Retours d'articles à un fournisseur. Les routes demandent `fournisseurs.retourner`. La boutique qui a acheté un article
 * n'est montrée qu'au patron ; le prix d'achat d'une ligne, et l'avoir qui le révèle, qu'avec `marges.voir`.
 */
class SupplierReturnController extends Controller
{
    use AnnouncesSupplierWrite;

    private const TABS = ['cours' => 'En cours', 'historique' => 'Historique'];

    /** Frais de réparation : même plafond que les autres montants saisis, la colonne est un entier de 32 bits. */
    private const MAX_FEE = 100000000;

    public function index(Request $request, ShopContext $context): View
    {
        $tab = $request->query('onglet') === 'historique' ? 'historique' : 'cours';

        return view('supplier-returns.index', [
            'returns' => SupplierReturn::query()->with(['supplier', 'shop'])->withPending()
                // En cours : le plus ancien d'abord, c'est lui qui attend depuis le plus longtemps.
                ->when($tab === 'cours',
                    fn ($q) => $q->where('status', SupplierReturnStatus::Envoye)->orderBy('sent_at')->orderBy('id'),
                    fn ($q) => $q->where('status', '!=', SupplierReturnStatus::Envoye)->latest('sent_at')->latest('id'))
                ->paginate(25)->withQueryString(),
            'tab' => $tab,
            'tabs' => self::TABS,
            'showShop' => $context->isAllShops(),
            'counts' => StockController::counts(),
        ]);
    }

    public function create(Request $request, ShopContext $context): View
    {
        $user = $request->user();
        $shops = $user->isPatron() ? Shop::active()->orderBy('city')->get() : collect();
        $suppliers = Supplier::active()->orderBy('name')->get(['id', 'name']);
        $text = fn (mixed $value) => is_scalar($value) ? (string) $value : '';
        $shopId = $user->isPatron() ? ($shops->firstWhere('id', $text($request->query('boutique')))?->id ?? $context->shopId()) : $user->shop_id;

        return view('supplier-returns.create', [
            'config' => [
                'userId' => $user->id,
                'choosesShop' => $user->isPatron(),
                // Après une erreur, le même jeton : rien n'a été écrit avec lui. Le brouillon du navigateur le garde aussi.
                'idempotencyKey' => $text($request->old('idempotency_key')) ?: (string) Str::uuid(),
                'defaults' => [
                    'shop_id' => (string) $shopId,
                    'supplier_id' => (string) $suppliers->firstWhere('id', $text($request->query('fournisseur')))?->id,
                ],
                'imei' => $text($request->query('imei')),
                'old' => $request->old() ?: null,
                'errors' => (object) ($request->session()->get('errors')?->getBag('default')->toArray() ?? []),
                'urls' => ['lookup' => route('retours-fournisseur.lookup'), 'accessories' => route('retours-fournisseur.accessories')],
            ],
            'shops' => $shops,
            'suppliers' => $suppliers,
        ]);
    }

    public function store(Request $request, SendSupplierReturn $action): RedirectResponse
    {
        $user = $request->user();
        // La boutique montrée par le formulaire, même si le patron a changé de boutique consultée dans un autre onglet.
        if (! $user->isPatron()) {
            $request->merge(['shop_id' => $user->shop_id]);
        }

        $data = $request->validate([
            'shop_id' => ['required', 'integer', Rule::exists('shops', 'id')->where('is_active', true)],
            'supplier_id' => ['required', 'integer'],
            'reason' => ['required', 'string', 'max:255'],
            'idempotency_key' => ['required', 'uuid'],
            'imeis' => ['nullable', 'list', 'max:200'],
            'imeis.*' => ['required', 'string', 'max:30'],
            'accessories' => ['nullable', 'list', 'max:200'],
            'accessories.*.purchase_id' => ['required', 'integer'],
            'accessories.*.product_id' => ['required', 'integer'],
            'accessories.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
        ], [
            'shop_id.required' => 'Choisissez la boutique.',
            'shop_id.exists' => 'Choisissez la boutique.',
            'supplier_id.required' => 'Choisissez le fournisseur.',
        ], ['shop_id' => 'boutique', 'supplier_id' => 'fournisseur', 'reason' => 'motif', 'accessories.*.quantity' => 'quantité']);

        try {
            $return = $action->handle($user, array_filter($data, fn ($value) => $value !== null));
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages($e->errors);
        }

        // `return_sent` vide le brouillon, au rejeu aussi : gardé après un double appui, il ferait renvoyer deux fois les mêmes accessoires.
        $redirect = $this->announce(redirect()->route('retours-fournisseur.show', $return)->with('return_sent', true), $user, $return, 'Retour envoyé.');
        if ($warnings = SendSupplierReturn::warnings($return)) {
            $redirect->with('warning', 'Garantie à vérifier avec le fournisseur. '.implode(' ; ', $warnings).'.');
        }

        return $redirect;
    }

    /** IMEI tapé : son fournisseur et sa garantie, ou le refus que donnerait l'envoi. */
    public function lookup(Request $request, ShopContext $context): JsonResponse
    {
        $request->validate(['imei' => ['required', 'string', 'max:30'], 'supplier_id' => ['nullable', 'integer']], [], ['supplier_id' => 'fournisseur']);
        $shopId = $this->requestedShop($request, $context);
        $refuse = fn (string $message) => response()->json(['message' => $message], 422);

        $imei = Imei::normalize($request->query('imei'));
        if (! Imei::isWellFormed($imei)) {
            return $refuse("L'IMEI doit compter 15 chiffres.");
        }

        $device = Device::withoutGlobalScope('shop')->where('shop_id', $shopId)->where('imei', $imei)
            ->with(['phoneModel', 'purchase' => fn ($q) => $q->withoutGlobalScope('shop')->with('supplierRecord')])->first();
        $purchase = $device?->purchase;
        if ($refusal = SendSupplierReturn::refusal($request->user(), $shopId, $device, $purchase, $request->filled('supplier_id') ? $request->integer('supplier_id') : null)) {
            return $refuse($refusal);
        }
        if (! $purchase->supplierRecord || $purchase->supplierRecord->isArchived()) {
            return $refuse('Ce fournisseur est archivé ou introuvable.');
        }

        return response()->json([
            'imei' => $imei,
            'model' => $device->phoneModel->label(),
            'supplier_id' => $purchase->supplier_id,
            'supplier' => $purchase->supplierRecord->name,
            'warranty' => $purchase->warrantyWarning() ?? "garantie jusqu'au ".$purchase->warrantyEndsOn()->format('d/m/Y'),
            'warranty_warning' => $purchase->warrantyWarning() !== null,
        ]);
    }

    /** Accessoires qu'on peut encore renvoyer à ce fournisseur, facture par facture, sans aucun prix. */
    public function accessories(Request $request, ShopContext $context): JsonResponse
    {
        $request->validate(['supplier_id' => ['required', 'integer']], [], ['supplier_id' => 'fournisseur']);

        return response()->json(array_map(fn (array $row) => [
            'purchase_id' => $row['purchase']->id,
            'product_id' => $row['product']->id,
            'label' => $row['product']->accessory->name.' · '.$row['purchase']->displayNumber().' du '.$row['purchase']->purchased_on->format('d/m/Y'),
            'available' => $row['available'],
            'warranty_warning' => $row['purchase']->warrantyWarning(),
        ], SendSupplierReturn::returnableAccessories($this->requestedShop($request, $context), $request->integer('supplier_id'))));
    }

    public function show(Request $request, SupplierReturn $supplierReturn, ShopContext $context): View
    {
        $user = $request->user();
        $supplierReturn->load(['supplier', 'shop', 'sender', 'closer', 'canceller']);
        $lines = $supplierReturn->lines()->orderBy('id')->with([
            'item' => fn (MorphTo $morph) => $morph->morphWith([Device::class => ['phoneModel'], Product::class => ['accessory']]),
            'purchase' => fn ($q) => $q->withoutGlobalScope('shop')->with('shop'),
            'replacementDevice', 'resolver',
        ])->get()->each->setRelation('supplierReturn', $supplierReturn);

        // Sans les marges, qui paie ne voit que les avoirs du compte de sa boutique.
        $credited = $lines->filter(fn (SupplierReturnLine $line) => $this->seesAccount($user, $line));

        return view('supplier-returns.show', [
            'return' => $supplierReturn,
            'lines' => $lines->map(fn (SupplierReturnLine $line) => $this->line($request, $line, $context->shopId())),
            'creditTotal' => (int) $credited->sum('credit_amount'),
            'showShop' => $context->shopId() !== $supplierReturn->shop_id,
            'canCancel' => CancelSupplierReturn::allowed($user, $supplierReturn),
        ]);
    }

    /**
     * Réponse sur une ligne. Champs et erreurs sous `answers.{ligne}` : la fiche porte un formulaire par ligne, une saisie
     * refusée revient sur la sienne. Les droits se vérifient dans handle() : au rejeu d'une réponse complète, allowed()
     * est déjà faux.
     */
    public function answer(Request $request, SupplierReturn $supplierReturn, SupplierReturnLine $line, AnswerSupplierReturnLine $action): RedirectResponse
    {
        $prefix = "answers.{$line->id}";
        $data = $this->validatedAnswer($request, $line, $prefix);

        try {
            $answer = $action->handle($request->user(), $line, SupplierReturnOutcome::from($data['outcome']), $data);
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages(collect($e->errors)->mapWithKeys(fn (string $message, string $field) => ["{$prefix}.{$field}" => $message])->all());
        }

        $closed = $supplierReturn->fresh()->status === SupplierReturnStatus::Clos;
        $redirect = $this->announce(redirect()->route('retours-fournisseur.show', $supplierReturn), $request->user(), $answer,
            $closed ? 'Réponse enregistrée : le retour est clos.' : 'Réponse enregistrée.');
        if (($new = $answer->replacementDevice) && ! Imei::passesLuhn($new->imei)) {
            $redirect->with('warning', "IMEI à vérifier (clé de contrôle incorrecte) : {$new->imei}. Vérifiez-le sur l'appareil reçu.");
        }

        return $redirect;
    }

    /** handle() refuse un retour déjà annulé ou répondu avec un message, au lieu d'un 403 au second appui. */
    public function cancel(Request $request, SupplierReturn $supplierReturn, CancelSupplierReturn $action): RedirectResponse
    {
        try {
            $action->handle($request->user(), $supplierReturn);
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages(['general' => array_values($e->errors)[0]]);
        }

        return redirect()->route('retours-fournisseur.show', $supplierReturn)->with('status', 'Retour annulé : les articles sont de nouveau en stock.');
    }

    /** Seuls les champs de la réponse choisie sont lus. */
    private function validatedAnswer(Request $request, SupplierReturnLine $line, string $prefix): array
    {
        $rules = [
            'outcome' => ['required', Rule::enum(SupplierReturnOutcome::class)],
            'note' => ['nullable', 'string', 'max:255'],
            'idempotency_key' => ['required', 'uuid'],
            // Toujours envoyée pour un accessoire : absente, elle vaudrait toute la ligne, qui a pu changer.
            ...($line->isDevice() ? [] : ['quantity' => ['required', 'integer', 'min:1']]),
            ...match ($request->input("{$prefix}.outcome")) {
                'avoir' => [
                    'credit_mode' => ['required', Rule::in(['entier', 'montant'])],
                    'credit_amount' => ["exclude_unless:{$prefix}.credit_mode,montant", 'required', 'integer', 'min:1'],
                ],
                'remplacement' => $line->isDevice() ? [
                    'imei' => ['required', 'string', 'max:30'],
                    'condition' => ['required', Rule::enum(DeviceCondition::class)],
                ] : [],
                'repare' => ['repair_fee' => ['required', 'integer', 'min:0', 'max:'.self::MAX_FEE]],
                'refuse' => $line->isDevice() ? [] : ['scrapped' => ['required', 'boolean']],
                default => [],
            },
        ];
        $messages = [
            'outcome.required' => 'Choisissez la réponse du fournisseur.',
            'credit_amount.required' => "Saisissez le montant de l'avoir, ou choisissez « Montant entier ».",
            'imei.required' => "Saisissez l'IMEI de l'appareil reçu.",
            'condition.required' => 'Choisissez neuf ou occasion.',
            'repair_fee.required' => "Saisissez les frais, 0 s'il n'y en a pas.",
            'repair_fee.max' => 'Les frais ne doivent pas dépasser 100 000 000 FCFA.',
        ];
        $names = [
            'outcome' => 'réponse', 'note' => 'note', 'idempotency_key' => 'jeton', 'quantity' => 'quantité', 'credit_mode' => "type d'avoir",
            'credit_amount' => 'montant', 'imei' => 'IMEI', 'condition' => 'état', 'repair_fee' => 'frais', 'scrapped' => 'devenir des pièces',
        ];
        $prefixed = fn (array $fields) => collect($fields)->mapWithKeys(fn ($value, string $field) => ["{$prefix}.{$field}" => $value])->all();

        return $request->validate($prefixed($rules), $prefixed($messages), $prefixed($names))['answers'][$line->id];
    }

    /** Boutique qui renvoie : celle du formulaire pour le patron (sinon celle qu'il consulte), la sienne pour un autre. */
    private function requestedShop(Request $request, ShopContext $context): int
    {
        $user = $request->user();
        if (! $user->isPatron()) {
            return $user->shop_id;
        }
        $request->validate(['shop_id' => ['nullable', 'integer']], [], ['shop_id' => 'boutique']);

        return $request->integer('shop_id') ?: ($context->shopId() ?? throw ValidationException::withMessages(['shop_id' => "Choisissez d'abord la boutique."]));
    }

    /** Montants du compte de cette ligne : marges, ou droit de payer pour un article acheté par la boutique du retour. */
    private function seesAccount(User $user, SupplierReturnLine $line): bool
    {
        return SupplierAccess::seesAmounts($user) && ($user->can('marges.voir') || $line->purchase->shop_id === $line->supplierReturn->shop_id);
    }

    /**
     * Ligne prête à afficher : rien n'y figure que le lecteur ne puisse lire.
     *
     * @return array<string, mixed>
     */
    private function line(Request $request, SupplierReturnLine $line, ?int $viewedShop): array
    {
        $user = $request->user();
        $item = $line->item;
        $purchase = $line->purchase;
        $showCosts = $user->can('marges.voir');
        $elsewhere = $purchase->shop_id !== $line->supplierReturn->shop_id;
        // Liens seulement vers les fiches de la boutique consultée : les autres répondraient 404.
        $opens = fn (?int $shopId) => $viewedShop === null || $viewedShop === $shopId;
        $sheet = fn (?Device $device) => $device && $opens($device->shop_id) ? route('appareils.show', $device) : null;
        $errors = $request->session()->get('errors')?->getBag('default')->get("answers.{$line->id}.*") ?? [];
        $errors = collect($errors)->mapWithKeys(fn (array $messages, string $key) => [Str::after($key, "answers.{$line->id}.") => $messages[0]])->all();
        $canAnswer = AnswerSupplierReturnLine::allowed($user, $line);

        return [
            'id' => $line->id,
            'device' => $line->isDevice(),
            'label' => $line->isDevice() ? $item->phoneModel->label() : $item->accessory->name,
            'imei' => $line->isDevice() ? $item->imei : null,
            'quantity' => $line->quantity,
            'url' => $line->isDevice() ? $sheet($item) : ($opens($item->shop_id) ? route('accessoires-stock.show', $item) : null),
            'invoice' => $user->isPatron() || ! $elsewhere ? [
                'label' => $purchase->displayNumber(),
                'url' => $opens($purchase->shop_id) ? route('arrivages.show', $purchase) : null,
                'shop' => $elsewhere ? $purchase->shop->displayName() : null,
            ] : null,
            'unit_cost' => $showCosts ? $line->unit_cost : null,
            'pending' => $line->isPending(),
            'outcome' => $line->outcome,
            'scrapped' => $line->scrapped,
            'note' => $line->note,
            'resolved' => $line->resolved_at ? $line->resolved_at->format('d/m/Y H:i').' · '.$line->resolver->name : null,
            // L'avoir entier est le prix d'achat : même droit que lui.
            'credit' => $showCosts ? $line->credit_amount : null,
            'fee' => $this->seesAccount($user, $line) ? $line->repair_fee : null,
            'replacement' => $line->replacementDevice ? ['imei' => $line->replacementDevice->imei, 'url' => $sheet($line->replacementDevice)] : null,
            // Refus d'une réponse sur une ligne finie entre-temps : montré sans le formulaire.
            'error' => $canAnswer ? null : (array_values($errors)[0] ?? null),
            'form' => $canAnswer ? $this->answerForm($request, $line, $errors, $showCosts) : null,
        ];
    }

    /**
     * Valeurs du formulaire d'une ligne : celles saisies après un refus de cette ligne, même vides, sinon celles de départ.
     *
     * @param  array<string, string>  $errors
     * @return array<string, mixed>
     */
    private function answerForm(Request $request, SupplierReturnLine $line, array $errors, bool $showCosts): array
    {
        $typed = $request->old("answers.{$line->id}");
        $typed = is_array($typed) ? $typed : [];
        $value = fn (string $field, string $default) => ! array_key_exists($field, $typed) ? $default
            : (is_scalar($typed[$field]) ? (string) $typed[$field] : '');

        return [
            'key' => $value('idempotency_key', '') ?: (string) Str::uuid(),
            'outcome' => $value('outcome', ''),
            'quantity' => $value('quantity', (string) $line->quantity),
            'credit_mode' => $value('credit_mode', 'entier'),
            'credit_amount' => $value('credit_amount', ''),
            'imei' => $value('imei', ''),
            'condition' => $value('condition', ''),
            'repair_fee' => $value('repair_fee', '0'),
            'scrapped' => $value('scrapped', '0'),
            'note' => $value('note', ''),
            'unit_cost' => $showCosts ? $line->unit_cost : null,
            'errors' => $errors,
        ];
    }
}
