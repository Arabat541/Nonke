<?php

namespace App\Http\Controllers;

use App\Enums\IdentityType;
use App\Models\Customer;
use App\Models\CustomerIdentity;
use App\Support\ShopContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Pièce d'identité d'un client, prise par la boutique consultée : visible dans cette boutique avec `credits.creer`, et par le
 * patron. Chaque consultation de la photo est inscrite au journal.
 */
class CustomerIdentityController extends Controller
{
    /** Ce qu'il faut savoir d'un client avant un crédit ; un retard ailleurs est signalé sans aucun détail. */
    public function status(Customer $customer, ShopContext $context): JsonResponse
    {
        $shopId = $context->shopId();
        abort_if($shopId === null, 404);

        return response()->json([
            'address' => $customer->address,
            'late' => $customer->lateFlags($shopId),
            'identity' => self::summary($this->latest($customer, $shopId)),
        ]);
    }

    public function store(Request $request, Customer $customer, ShopContext $context): JsonResponse|RedirectResponse
    {
        $shopId = $context->shopId();
        if ($shopId === null) {
            throw ValidationException::withMessages(['shop' => 'Choisissez la boutique qui prend la pièce.']);
        }
        $data = $request->validate([
            'type' => ['required', Rule::enum(IdentityType::class)],
            'number' => ['required', 'string', 'max:60'],
            'issued_on' => ['required', 'date', 'before_or_equal:today'],
            'expires_on' => ['required', 'date', 'after:issued_on'],
            'photo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
        ], [], [
            'type' => 'type de pièce', 'number' => 'numéro de la pièce', 'issued_on' => 'date de délivrance',
            'expires_on' => "date d'expiration", 'photo' => 'photo de la pièce',
        ]);

        $identity = CustomerIdentity::create([
            'shop_id' => $shopId,
            'customer_id' => $customer->id,
            'photo_path' => $request->file('photo')->store("boutiques/{$shopId}/identites", 'local'),
            'user_id' => $request->user()->id,
        ] + $data);
        $this->log($request, $identity, "Pièce d'identité ajoutée");

        return $request->expectsJson()
            ? response()->json(self::summary($identity), 201)
            : back()->with('status', "Pièce d'identité enregistrée.");
    }

    public function photo(Request $request, CustomerIdentity $identity): StreamedResponse
    {
        abort_unless(Storage::disk('local')->exists($identity->photo_path), 404);
        $this->log($request, $identity, "Pièce d'identité consultée");

        return Storage::disk('local')->response($identity->photo_path, null, ['Cache-Control' => 'private, no-store']);
    }

    private function latest(Customer $customer, int $shopId): ?CustomerIdentity
    {
        return $customer->identities()->where('shop_id', $shopId)->latest('id')->first();
    }

    /** @return array{label: string, expired: bool}|null jamais le numéro en entier */
    private static function summary(?CustomerIdentity $identity): ?array
    {
        return $identity ? [
            'label' => $identity->type->label().' n° …'.mb_substr($identity->number, -4).", valable jusqu'au ".$identity->expires_on->format('d/m/Y'),
            'expired' => $identity->isExpired(),
        ] : null;
    }

    private function log(Request $request, CustomerIdentity $identity, string $description): void
    {
        activity('credit')->performedOn($identity)->causedBy($request->user())
            ->withProperties(['customer' => $identity->customer->name])
            ->tap(fn ($activity) => $activity->shop_id = $identity->shop_id)
            ->log($description);
    }
}
