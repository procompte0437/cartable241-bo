{{-- Document à imprimer ou à enregistrer en PDF depuis la fenêtre d'impression. --}}
@php
  $n = fn ($v) => $v === null || $v === '' ? '—' : number_format((float) $v, 2, ',', ' ');
  $show = fn ($v) => is_float($v) ? $n($v) : ($v === null || $v === '' ? '—' : $v);
  $day = fn (?string $iso) => $iso ? implode('/', array_reverse(explode('-', $iso))) : '—';
@endphp
<!doctype html>
<html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>{{ $name }}</title>
<style>
@page{size:A4 {{ $cards === null ? 'landscape' : 'portrait' }};margin:11mm}
*{box-sizing:border-box;-webkit-print-color-adjust:exact;print-color-adjust:exact}
body{margin:0;background:#E9EEF5;color:#0E2A4D;font:12px/1.4 system-ui,"Segoe UI",Roboto,Arial,sans-serif}
.bar{position:sticky;top:0;display:flex;gap:12px;align-items:center;flex-wrap:wrap;background:#0E2A4D;color:#fff;padding:12px 18px}
.bar a{color:#fff;font-weight:700;text-decoration:none;padding:10px 6px}.bar button{font:inherit;font-weight:700;border:0;border-radius:10px;padding:10px 18px;background:#FFD23F;color:#0E2A4D;cursor:pointer}
section{background:#fff;margin:16px auto;padding:20px;max-width:{{ $cards === null ? '1080px' : '800px' }};overflow-x:auto}
h1{font-size:17px;margin:0 0 10px}h2{font-size:15px;text-align:center;margin:14px 0}
table{width:100%;border-collapse:collapse}th,td{border:1px solid #CDD9E8;padding:4px 6px;text-align:left}thead{display:table-header-group}tr{break-inside:avoid}
th{background:#0E2A4D;color:#fff}tfoot td{background:#EAF1FA;font-weight:700}.r{text-align:right}
.top{display:flex;justify-content:space-between;gap:16px;background:#0E2A4D;color:#fff;padding:12px 14px}.top b{color:#FFD23F;font-size:16px;display:block}
.who{display:flex;justify-content:space-between;gap:16px;background:#EAF1FA;padding:10px 14px;margin-bottom:10px}.who b{font-size:15px}
.res{display:flex;gap:12px;margin:12px 0;align-items:flex-start}.avg{background:#0E2A4D;color:#fff;padding:10px 16px;min-width:190px}.avg b{display:block;font-size:22px;color:#FFD23F}
.sign{display:flex;gap:12px}.sign div{flex:1;border:1px solid #0E2A4D;min-height:88px;padding:8px 10px;display:flex;flex-direction:column;justify-content:space-between}
small{color:#4A5D78}.foot{text-align:center;margin:10px 0 0}
@media print{body{background:#fff}.bar{display:none}section{margin:0;padding:0;max-width:none;overflow:visible}section+section{break-before:page}}
</style></head><body>
<div class="bar"><a href="{{ $back }}">‹ Retour</a><button type="button" onclick="print()">Imprimer ou enregistrer en PDF</button><span>Pour un fichier PDF, choisissez « Enregistrer au format PDF » comme imprimante.</span></div>
@foreach ($sheets as $sheet)
<section><h1>{{ $sheet['title'] }}</h1>
  <table><thead><tr>@foreach ($sheet['head'] as $h)<th>{{ $h }}</th>@endforeach</tr></thead><tbody>
  @forelse ($sheet['rows'] as $row)<tr>@foreach ($row as $v)<td @class(['r' => is_int($v) || is_float($v)])>{{ $show($v) }}</td>@endforeach</tr>
  @empty<tr><td colspan="{{ count($sheet['head']) }}">Rien pour ce choix.</td></tr>@endforelse
  </tbody></table></section>
@endforeach
@foreach ($cards ?? [] as $r)
<section>
  <div class="top"><span><b>{{ $r['school']['name'] }}</b>{{ implode(' - ', array_filter([$r['school']['city'], $r['school']['phone']])) }}</span><span>Année scolaire {{ $r['year'] }}</span></div>
  <h2>BULLETIN DE NOTES - {{ mb_strtoupper(\App\Services\StatisticsService::term($school, $r['term'])) }}</h2>
  <div class="who"><span><b>{{ $r['name'] }}</b><br>Matricule : {{ $r['matricule'] ?: '—' }}<br>Naissance : {{ $day($r['birth_date']) }}{{ $r['birth_place'] ? ' à '.$r['birth_place'] : '' }}</span><span class="r"><b>Classe : {{ $r['class'] }}</b><br>Effectif : {{ $r['size'] }}</span></div>
  <table><thead><tr><th>Matière</th><th>Coef.</th><th>Moy./20</th><th>Points</th><th>Rang</th><th>Classe</th><th>Min</th><th>Max</th><th>Appréciation</th></tr></thead><tbody>
    @foreach ($r['lines'] as $l)<tr><td><b>{{ $l['subject'] }}</b>@if ($l['teacher'])<br><small>{{ $l['teacher'] }}</small>@endif</td><td class="r">{{ str_replace('.', ',', (string) $l['coef']) }}</td><td class="r"><b>{{ $n($l['avg']) }}</b></td><td class="r">{{ $n($l['points']) }}</td><td class="r">{{ $l['rank'] ?? '—' }}</td><td class="r">{{ $n($l['classAvg']) }}</td><td class="r">{{ $n($l['min']) }}</td><td class="r">{{ $n($l['max']) }}</td><td>{{ $l['remark'] }}</td></tr>@endforeach
  </tbody><tfoot><tr><td>Total</td><td class="r">{{ str_replace('.', ',', (string) $r['coefs']) }}</td><td class="r">{{ $n($r['avg']) }}</td><td class="r">{{ $n($r['total']) }}</td><td class="r">{{ $r['rank'] }}</td><td class="r">{{ $n($r['classAvg']) }}</td><td class="r">{{ $n($r['min']) }}</td><td class="r">{{ $n($r['max']) }}</td><td></td></tr></tfoot></table>
  <div class="res"><div class="avg">Moyenne générale<b>{{ $n($r['avg']) }} / 20</b>Rang : {{ $r['rank'] }} sur {{ $r['ranked'] }}</div>
    <div style="flex:1"><table><thead><tr><th>Absences et retards</th><th>Absences</th><th>Justifiées</th><th>Non justif.</th><th>Retards</th></tr></thead><tbody>
      @foreach (array_filter([\App\Services\StatisticsService::term($school, $r['term']) => $r['absences'], 'Depuis la rentrée' => $r['absences']['year'] ?? null]) as $label => $a)<tr><td>{{ $label }}</td><td class="r">{{ $a['total'] }}</td><td class="r">{{ $a['total'] - $a['unjustified'] }}</td><td class="r">{{ $a['unjustified'] }}</td><td class="r">{{ $a['late'] }}</td></tr>@endforeach
    </tbody></table><p>Mention : <b>{{ $r['mention'] ?? '—' }}</b>@if (($r['annual'] ?? null) !== null) · Moyenne annuelle : <b>{{ $n($r['annual']) }}</b> (rang {{ $r['annualRank'] }})@endif</p></div></div>
  <div class="sign"><div><small>Avis du conseil de classe</small><span>{{ $r['remark'] }}</span><span></span></div><div><small>Signature et cachet</small><b>{{ $r['school']['head'] }}</b></div></div>
  <p class="foot"><small>{{ isset($r['publishedAt']) ? 'Publié le '.\Illuminate\Support\Carbon::createFromTimestampMs($r['publishedAt'])->format('d/m/Y') : 'Aperçu, non publié' }} - Cartable241</small></p>
</section>
@endforeach
@if ($sheets === [] && ! $cards)<section>Aucune note pour ce choix : il n'y a rien à imprimer.</section>@else
<script>addEventListener('load', () => print())</script>@endif
</body></html>
