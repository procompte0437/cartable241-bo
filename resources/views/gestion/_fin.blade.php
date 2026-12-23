@if ($school->blocked || $school->inDirectory())
  <span class="mut">—</span>
@elseif ($school->isExpired())
  <span style="color:var(--bad);font-weight:600">depuis le {{ $school->accessEndsAt()->translatedFormat('d M Y') }}</span>
@else
  {{ $school->accessEndsAt()->translatedFormat('d M Y') }}
  <div class="mut sm">{{ $school->daysLeft() }} {{ $school->daysLeft() > 1 ? 'jours restants' : 'jour restant' }}</div>
@endif
