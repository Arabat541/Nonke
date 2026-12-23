{{-- Lieu d'où sort l'argent, seulement si l'utilisateur a le choix. --}}
@if (count($options) > 1)
    <div>
        <label for="{{ $id }}" class="field-label">Remboursé depuis</label>
        <select id="{{ $id }}" name="place" class="field-input">
            @foreach ($options as $place)
                <option value="{{ $place->value }}" @selected(old('place', 'tiroir') === $place->value)>{{ $place->label() }}</option>
            @endforeach
        </select>
    </div>
@endif
