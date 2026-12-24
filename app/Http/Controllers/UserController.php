<?php

namespace App\Http\Controllers;

use App\Actions\ChangePassword;
use App\Actions\CreateUser;
use App\Http\Requests\UserRequest;
use App\Models\Shop;
use App\Models\User;
use App\Support\ShopContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class UserController extends Controller
{
    public function index(ShopContext $context): View
    {
        $users = User::with(['shop', 'roles'])
            ->when($context->shopId(), fn ($q, $id) => $q->where('shop_id', $id))
            ->orderByDesc('is_active')->orderBy('name')
            ->get()
            ->groupBy(fn (User $u) => $u->shop?->displayName() ?? 'Patrons');

        return view('users.index', ['groups' => $users->sortKeys()->sortBy(fn ($group, $label) => $label === 'Patrons' ? 0 : 1)]);
    }

    public function create(ShopContext $context): View
    {
        return view('users.create', [
            'user' => new User(['shop_id' => $context->shopId()]),
            'role' => 'vendeur',
            'shops' => Shop::active()->orderBy('city')->get(),
        ]);
    }

    public function store(UserRequest $request, CreateUser $createUser): RedirectResponse
    {
        $user = $createUser->handle($request->validated());

        return redirect()->route('utilisateurs.index')->with('status', "Compte de {$user->name} créé.");
    }

    public function edit(User $user): View
    {
        return view('users.edit', [
            'user' => $user,
            'role' => $user->roleName(),
            'shops' => Shop::active()->orderBy('city')->get(),
        ]);
    }

    public function update(UserRequest $request, User $user, ChangePassword $changePassword): RedirectResponse
    {
        $data = $request->validated();

        DB::transaction(function () use ($user, $data, $changePassword) {
            $user->fill(collect($data)->only(['name', 'phone', 'email', 'shop_id'])->all());
            $user->save();
            if (! empty($data['password'])) {
                $changePassword->handle($user, $data['password'], keepSession: $user->is(auth()->user()) ? session()->getId() : null);
            }

            if ($user->roleName() !== $data['role']) {
                $before = $user->getPermissionNames()->sort()->values()->all();
                $user->syncRoles([$data['role']]);
                $user->syncPermissions(CreateUser::defaultPermissions($data['role']));
                $this->logPermissions($user, $before, 'Rôle changé : droits remis par défaut');
            }
        });

        return redirect()->route('utilisateurs.index')->with('status', "Compte de {$user->name} enregistré.");
    }

    public function toggle(User $user): RedirectResponse
    {
        if ($user->is(auth()->user())) {
            return back()->withErrors(['general' => 'Vous ne pouvez pas désactiver votre propre compte.']);
        }

        if ($user->is_active && $user->isPatron() && UserRequest::isLastActivePatron($user)) {
            return back()->withErrors(['general' => 'Il faut garder au moins un patron actif.']);
        }

        if (! $user->is_active && $user->hasRole('gerant') && $user->shop_id
            && UserRequest::shopHasOtherActiveGerant($user->shop_id, $user)) {
            return back()->withErrors(['general' => 'Cette boutique a déjà un gérant actif. Désactivez-le d\'abord.']);
        }

        $user->update(['is_active' => ! $user->is_active]);

        return back()->with('status', $user->is_active ? "Compte de {$user->name} réactivé." : "Compte de {$user->name} désactivé.");
    }

    public static function logPermissions(User $user, array $before, string $description): void
    {
        activity('droits')
            ->performedOn($user)
            ->tap(fn ($activity) => $activity->shop_id = $user->shop_id)
            ->withProperties(['old' => $before, 'attributes' => $user->getPermissionNames()->sort()->values()->all()])
            ->log($description);
    }
}
