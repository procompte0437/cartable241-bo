{{-- Collège ou lycée : décide des classes créées à l'ouverture. --}}
<label class="f" for="{{ $id }}">Type d'établissement</label><select id="{{ $id }}" name="type"><option value="">Selon son nom</option>@foreach (\App\Models\School::TYPES as $key => $label)<option value="{{ $key }}" @selected(old('type') === $key)>{{ $label }}</option>@endforeach</select>
