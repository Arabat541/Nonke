@foreach (['shop', 'closing', 'note', 'place', 'decision'] as $key)
    @error($key)<div role="alert" class="mb-4 rounded-field border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</div>@enderror
@endforeach
