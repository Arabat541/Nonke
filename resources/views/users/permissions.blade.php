<x-layouts.app :title="'Droits · '.$user->name">
    <x-page-header :title="'Droits de '.$user->name" :back="route('utilisateurs.edit', $user)"
                   :subtitle="config('nonke_permissions.roles.'.$user->roleName()).($user->shop ? ' · '.$user->shop->displayName() : '')" />

    <p class="mb-4 text-sm text-slate-600">« ajouté » et « retiré » signalent les écarts avec les droits par défaut du rôle.</p>

    @if ($user->isPatron())
        <p class="mb-4 rounded-field border border-slate-200 bg-white px-4 py-3 text-sm text-slate-700">Un patron a tous les droits, quelles que soient les cases cochées.</p>
    @endif

    <form method="POST" action="{{ route('utilisateurs.droits.update', $user) }}" x-data="{ envoi: false }" @submit="envoi = true">
        @csrf @method('PUT')
        @php
            $defaults = \App\Actions\CreateUser::defaultPermissions($user->roleName() ?? 'vendeur');
            $checked = old('permissions', $granted);
        @endphp
        <div class="space-y-4">
            @foreach (config('nonke_permissions.groups') as $group => $names)
                <fieldset class="rounded-field border border-slate-200 bg-white">
                    <legend class="sr-only">{{ $group }}</legend>
                    <p class="border-b border-slate-200 px-4 py-2.5 text-sm font-semibold text-slate-900">{{ $group }}</p>
                    <ul class="divide-y divide-slate-100">
                        @foreach ($names as $name)
                            @if (! $user->isPatron() && in_array($name, config('nonke_permissions.patron_only'), true))
                                <li class="flex min-h-12 items-start gap-3 px-4 py-3 text-sm text-slate-500">
                                    <span class="mt-0.5 size-5 shrink-0" aria-hidden="true"></span>
                                    <span>{{ config('nonke_permissions.labels')[$name] }} <span class="whitespace-nowrap text-xs">(réservé au patron)</span></span>
                                </li>
                                @continue
                            @endif
                            <li>
                                <label class="flex min-h-12 cursor-pointer items-start gap-3 px-4 py-3 hover:bg-slate-50">
                                    <input type="checkbox" name="permissions[]" value="{{ $name }}" class="mt-0.5 size-5 shrink-0 accent-primary"
                                           @checked(in_array($name, $checked, true))>
                                    <span class="text-sm text-slate-900">
                                        {{ config('nonke_permissions.labels')[$name] }}
                                        @php $isDefault = in_array($name, $defaults, true); $isOn = in_array($name, $granted, true); @endphp
                                        @if ($isOn && ! $isDefault)
                                            <span class="ml-1 whitespace-nowrap rounded bg-amber-50 px-1.5 py-0.5 text-xs font-medium text-amber-800 ring-1 ring-amber-200 ring-inset">ajouté</span>
                                        @elseif (! $isOn && $isDefault)
                                            <span class="ml-1 whitespace-nowrap rounded bg-slate-100 px-1.5 py-0.5 text-xs font-medium text-slate-700 ring-1 ring-slate-300 ring-inset">retiré</span>
                                        @endif
                                    </span>
                                </label>
                            </li>
                        @endforeach
                    </ul>
                </fieldset>
            @endforeach
        </div>
        @error('permissions.*')<p class="field-error">{{ $message }}</p>@enderror

        <div class="sticky bottom-16 mt-6 flex gap-3 border-t border-slate-200 bg-slate-50 py-3 lg:static lg:border-0 lg:bg-transparent">
            <button type="submit" class="btn-primary flex-1 sm:flex-none" :disabled="envoi">Enregistrer les droits</button>
            <a href="{{ route('utilisateurs.edit', $user) }}" class="btn-secondary">Annuler</a>
        </div>
    </form>
</x-layouts.app>
