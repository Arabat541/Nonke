{{-- Jeton du formulaire : un double envoi (réseau, rechargement) n'écrit qu'une fois. Gardé après une erreur. --}}
<input type="hidden" name="idempotency_key" value="{{ old('idempotency_key') ?: \Illuminate\Support\Str::uuid() }}">
