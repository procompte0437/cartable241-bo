@php([$label, $class] = ['received' => ['Reçu', 'p-abonne'], 'waiting' => ['En attente', 'p-essai'], 'todo' => ['À envoyer', 'p-repertoire'], 'failed' => ['Non reçu', 'p-expire'], 'missing' => ['Sans contact', 'p-expire']][$state])
<span class="pill {{ $class }}">{{ $label }}</span>
