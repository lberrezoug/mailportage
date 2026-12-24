@extends('layouts.page', ['title' => __('admin.supervision')])
@php($busy = array_sum(array_column($places, 'running'))) @php($memory = array_sum(array_column($places, 'memory_mb')))
@section('lane')
<section class="lane" id="service" data-live aria-label="{{ __('admin.supervision') }}"><div class="wrap">
<div class="head"><div class="stack"><h1>{{ __('admin.supervision') }}</h1>
<span class="state {{ ! $figures->alive ? 'fail' : ($settings->paused ? 'pause' : 'ok') }}">{{ ! $figures->alive ? ($figures->seen === null ? __('admin.never_seen') : __('admin.silent', ['when' => Format::when($figures->seen)])) : __($settings->paused ? 'admin.is_paused' : 'admin.is_running') }}</span></div>
<div class="do duo">
<form method="post" action="/admin/pause">@csrf<input type="hidden" name="paused" value="{{ $settings->paused ? 0 : 1 }}"><button type="submit" class="btn {{ $settings->paused ? 'p' : '' }}">{{ __($settings->paused ? 'admin.resume' : 'admin.pause') }}</button></form>
<form method="post" action="/admin/emergency-stop" data-confirm="{{ __('admin.emergency_confirm') }}">@csrf<button type="submit" class="btn">{{ __('admin.emergency') }}</button></form>
</div></div>
<div class="head"><span class="big">{{ $busy }}<small> / {{ $settings->max_running }}</small></span>
<dl class="facts">
<div><dt>{{ trans_choice('admin.queued', $figures->queued) }}</dt><dd>{{ Format::number($figures->queued) }}</dd></div>
<div><dt>{{ __('migrations.rate') }}</dt><dd>{{ Format::bytes($figures->rate) }}/s</dd></div>
<div><dt>{{ __('admin.memory') }}</dt><dd>{{ Format::number($memory) }} / {{ Format::number($settings->max_memory_mb) }}</dd></div>
<div><dt>{{ __('admin.failed_hour') }}</dt><dd>{{ Format::number($figures->failed) }}</dd></div>
</dl></div>
<p class="soft">{{ __('admin.copies_now') }}@if ($places) {{ implode(', ', array_map(fn ($p) => $p->name.' : '.$p->running, $places)) }}.@endif</p>
<div class="cells" aria-hidden="true">@for ($i = 0; $i < max($settings->max_running, $busy); $i++)<i @class(['run' => $i < $busy])></i>@endfor</div>
</div></section>
@endsection
@section('content')
@if ($figures->deaf !== false)<div class="note bad" role="alert"><p><strong>{{ __('admin.deaf') }}</strong> {{ __('admin.deaf_help') }}</p></div>@endif
@if ($waiting)
<section class="stack m"><h2>{{ trans_choice('admin.waiting', count($waiting), ['count' => count($waiting)]) }}</h2>
@foreach ($waiting as $w)<x-approval :row="$w"/>@endforeach
</section>
@endif
<div id="holds" data-live>
@if ($holds)
<section class="stack m"><h2>{{ __('admin.holds') }}</h2><p class="soft">{{ __('admin.holds_help') }}</p>
<ul class="list">
@foreach ($holds as $h)
<li class="acc three below"><strong>{{ $h->host }}<br><a class="small" href="/admin/customers/{{ $h->tenant_id }}">{{ $h->customer }}</a></strong><span class="what"><span class="state pause">{{ __('admin.hold_until', ['when' => Format::when($h->hold_until), 'count' => $h->errors]) }}</span></span>
<form class="act" method="post" action="/admin/release">@csrf<input type="hidden" name="customer" value="{{ $h->tenant_id }}"><input type="hidden" name="host" value="{{ $h->host }}"><button type="submit" class="btn q">{{ __('admin.release') }}</button></form></li>
@endforeach
</ul></section>
@endif
</div>
<section class="stack m"><h2>{{ __('admin.active') }}</h2>
<div id="active" data-live>
@if ($active['list'] === [])<p class="soft">{{ __('admin.none_active') }}</p>@else
<ul class="list lanes">
@foreach ($active['list'] as $a)
@php($o = $a['overview']) @php($t = $o->transfer) @php($totals = $o->totals())
<li><div class="stack"><h2><a href="/admin/migrations/{{ $t->id }}">{{ $t->name }}</a></h2><a href="/admin/customers/{{ $a['customer']->tenant_id }}">{{ $a['customer']->name }}</a></div>
<span class="pct">@if ($totals['percent'] !== null){{ $totals['percent'] }} %@endif</span>
<x-way :transfer="$t" :percent="$totals['percent']" :live="$o->busy()"/>
<div class="foot"><span class="num">{{ __('admin.counts', ['running' => $o->in('running', 'checking')->count(), 'waiting' => $o->in('queued', 'paused_quota')->count(), 'failed' => $o->in('failed')->count()]) }}</span>
<form method="post" action="/admin/migrations/{{ $t->id }}/stop" data-confirm="{{ __('admin.stop_confirm', ['name' => $t->name]) }}">@csrf<button type="submit" class="btn d">{{ __('migrations.stop') }}</button></form></div></li>
@endforeach
</ul>
@if ($active['more'])<p class="soft">{{ __('admin.more_active') }}</p>@endif
@endif
</div></section>
<p class="soft small">{{ __('admin.database', ['size' => Format::bytes($figures->size), 'customers' => $figures->customers]) }}</p>
@endsection
