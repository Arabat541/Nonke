<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class UserPermissionController extends Controller
{
    public function edit(User $user): View
    {
        return view('users.permissions', [
            'user' => $user,
            'granted' => $user->getPermissionNames()->all(),
        ]);
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'permissions' => ['array'],
            'permissions.*' => [Rule::in(array_keys(config('nonke_permissions.labels')))],
        ]);

        $permissions = $data['permissions'] ?? [];
        if (! $user->isPatron()) {
            $permissions = array_values(array_diff($permissions, config('nonke_permissions.patron_only')));
        }

        $before = $user->getPermissionNames()->sort()->values()->all();
        $user->syncPermissions($permissions);
        UserController::logPermissions($user, $before, 'Droits modifiés');

        return redirect()->route('utilisateurs.edit', $user)->with('status', "Droits de {$user->name} enregistrés.");
    }
}
