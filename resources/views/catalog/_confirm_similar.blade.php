@if (str_contains((string) $errors->first('name'), 'proche existe déjà'))
    <label class="mt-3 flex min-h-12 cursor-pointer items-start gap-3 rounded-field border border-amber-200 bg-amber-50 px-4 py-3">
        <input type="checkbox" name="confirm_similar" value="1" class="mt-0.5 size-5 shrink-0 accent-primary">
        <span class="text-sm text-amber-900">Ce n'est pas un doublon : créer quand même.</span>
    </label>
@endif
