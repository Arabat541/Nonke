@if (session('status'))
    <div role="status" class="mb-4 rounded-field border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">
        {{ session('status') }}
    </div>
@endif
{{-- Jeton déjà utilisé : rien n'a été écrit, ce n'est pas une réussite. --}}
@if (session('replayed'))
    <div role="alert" class="mb-4 rounded-field border border-amber-200 bg-amber-50 px-4 py-3 text-sm font-medium text-amber-900">
        {{ session('replayed') }}
    </div>
@endif
@if (session('warning'))
    <div role="alert" class="mb-4 rounded-field border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
        {{ session('warning') }}
    </div>
@endif
@if ($errors->has('general'))
    <div role="alert" class="mb-4 rounded-field border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
        {{ $errors->first('general') }}
    </div>
@endif
