{{-- « replayed » : jeton déjà utilisé, rien n'a été écrit, ce n'est pas une réussite. --}}
@foreach ([
    ['status', session('status'), 'check', 'border-green-200 bg-green-50 text-green-800'],
    ['alert', session('replayed'), 'alert', 'border-amber-200 bg-amber-50 font-medium text-amber-900'],
    ['alert', session('warning'), 'alert', 'border-amber-200 bg-amber-50 text-amber-900'],
    ['alert', $errors->first('general'), 'alert', 'border-red-200 bg-red-50 text-red-800'],
] as [$role, $message, $icon, $classes])
    @if ($message)
        <div role="{{ $role }}" class="mb-4 flex gap-3 rounded-field border px-4 py-3 text-sm {{ $classes }}">
            <x-icon :name="$icon" /><p class="min-w-0 flex-1">{{ $message }}</p>
        </div>
    @endif
@endforeach
