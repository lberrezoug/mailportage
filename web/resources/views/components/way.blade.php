@props(['transfer', 'percent' => null, 'live' => false])
@php
$name = fn (string $side): string => config("providers.{$transfer->{$side.'_profile'}}.host") !== null ? config("providers.{$transfer->{$side.'_profile'}}.short") : $transfer->{$side.'_host'};
$p = $percent ?? 0;
$x = $p;
@endphp
<div @class(['way', 'live' => $live])>
<svg role="img" aria-label="{{ __('migrations.from_to', ['from' => $name('source'), 'to' => $name('dest')]) }}{{ $percent === null ? '' : ', '.$percent.' %' }}">
<line class="rail" x1="0" y1="13" x2="100%" y2="13"/>
@if ($p > 0)<line class="gone" x1="0" y1="13" x2="{{ $x }}%" y2="13"/>@endif
<circle class="stop" cx="0" cy="13" r="7"/><circle class="stop" cx="100%" cy="13" r="7"/>
@if ($p > 0 && $p < 100)<circle class="dot" cx="{{ $x }}%" cy="13" r="11"/>@endif
</svg>
<span>{{ $name('source') }}</span><span>{{ $name('dest') }}</span>
</div>
