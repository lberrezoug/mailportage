@extends('layouts.page', ['title' => $transfer->name])
@php($totals = $overview->totals()) @php($counts = $overview->counts()) @php($failed = $overview->in('failed')) @php($busy = $overview->busy())
@php($groups = ['success' => 'ok', 'warnings' => 'warn', 'running' => 'run', 'paused_quota' => 'pause', 'failed' => 'fail'])
@section('lane')
<section class="lane" id="lane" data-live aria-label="{{ __('migrations.progress') }}"><div class="wrap">
<div class="head"><div class="stack"><h1>{{ $transfer->name }}</h1><p class="soft">{{ __($transfer->state === 'awaiting_approval' ? 'migrations.awaiting_help' : ($busy ? 'migrations.close_page' : ($totals['percent'] === 100 ? 'migrations.all_done' : 'migrations.nothing_running'))) }}</p></div>
@can('manage')
<div class="do duo">
@if ($busy)<form method="post" action="/migrations/{{ $transfer->id }}/stop" data-confirm="{{ __('migrations.stop_confirm') }}">@csrf<button type="submit" class="btn">{{ __('migrations.stop') }}</button></form>
@elseif ($transfer->state === 'approved')<form method="post" action="/migrations/{{ $transfer->id }}/again">@csrf<input type="hidden" name="what" value="all"><button type="submit" class="btn p">{{ __('migrations.sync_new') }}</button></form>@endif
</div>
@endcan
</div>
<x-way :transfer="$transfer" :percent="$totals['percent']" :live="$busy"/>
<div class="head">
@if ($totals['percent'] === null)<p class="soft">{{ __('migrations.progress_unknown') }}</p>@else<span class="big">{{ $totals['percent'] }}<small>%</small></span>@endif
<dl class="facts">
<div><dt>{{ __('migrations.messages_total', ['total' => Format::number($totals['total'])]) }}</dt><dd>{{ Format::number($totals['done']) }}</dd></div>
<div><dt>{{ __('results.volume') }}</dt><dd>{{ Format::bytes($totals['bytes']) }}</dd></div>
@if ($totals['rate'] > 0)<div><dt>{{ __('migrations.rate') }}</dt><dd>{{ Format::bytes($totals['rate']) }}/s</dd></div>@endif
@if ($totals['seconds'] !== null)<div><dt>{{ __('migrations.time_left') }}</dt><dd>{{ Format::duration($totals['seconds']) }}</dd></div>@endif
</dl>
</div>
@if ($overview->mailboxes->count() <= 300)
<div class="cells" aria-hidden="true">@foreach ($groups as $state => $class)@foreach ($overview->in($state) as $m)<i class="{{ $class }}"></i>@endforeach @endforeach @for ($i = $overview->in(...array_keys($groups))->count(); $i < $overview->mailboxes->count(); $i++)<i></i>@endfor</div>
@endif
<div class="key">@foreach ($groups as $state => $class)@if ($counts->get($state))<span><i class="{{ $class }}"></i>{{ $counts->get($state) }} {{ __("migrations.count_$state") }}</span>@endif @endforeach
@php($others = $overview->mailboxes->count() - $overview->in(...array_keys($groups))->count())
@if ($others)<span><i></i>{{ $others }} {{ __('migrations.count_others') }}</span>@endif</div>
</div></section>
@endsection
@section('content')
@if ($transfer->review_note && $transfer->state === 'draft')<div class="note bad" role="alert"><p><strong>{{ __('migrations.refused_title') }}</strong> {{ $transfer->review_note }}</p><p>{{ __('migrations.refused_help') }}</p></div>@endif
<x-new-passwords :transfer="$transfer"/>
<div id="failed" data-live>
@if ($failed->isNotEmpty())
<section class="stack m">
<div class="row s"><h2>{{ trans_choice('results.to_correct', $failed->count(), ['count' => $failed->count()]) }}</h2>@can('manage')<form method="post" action="/migrations/{{ $transfer->id }}/again">@csrf<input type="hidden" name="what" value="failed"><button type="submit" class="btn q">{{ __('migrations.again_failed') }}</button></form>@endcan</div>
<ul class="fix">@foreach ($failed as $m)<x-problem :overview="$overview" :mailbox="$m" :code="$m->reason" link/>@endforeach</ul>
</section>
@endif
</div>
<section class="stack m">
<div class="row s"><h2>{{ __('migrations.accounts') }}</h2>
@if ($overview->mailboxes->count() > 10)<form class="find" method="get"><input type="search" name="q" value="{{ $q }}" placeholder="{{ __('migrations.find') }}" aria-label="{{ __('migrations.find') }}"></form>@endif</div>
<div class="stack m" id="accounts" data-live>
<nav class="pick" aria-label="{{ __('migrations.filter') }}">@foreach ($filters as $key => $count)@if ($count || $key === 'all')<a href="?show={{ $key }}" @if ($key === $filter) aria-current="true" @endif>{{ __("migrations.filter_$key") }} {{ $count }}</a>@endif @endforeach</nav>
<ul class="list">
@forelse ($shown as $m)
@php($p = $overview->progress($m)) @php($run = $overview->run($m))
<li class="acc"><a href="/migrations/{{ $transfer->id }}/accounts/{{ $m->id }}">{{ $m->dest_user }}</a>
<span class="bar1">@if ($p !== null && in_array($m->state, ['running', 'paused_quota'], true))<progress max="100" value="{{ $p['percent'] }}" aria-label="{{ __('migrations.progress') }}"></progress>@endif</span>
<span class="count">{{ $p === null ? '' : (in_array($m->state, ['running', 'paused_quota'], true) ? $p['percent'].' %' : Format::number($p['total'])) }}</span>
<span class="what">@if ($m->state === 'failed')<span class="state fail">{{ Reasons::explain($transfer, $m->reason)['title'] }}</span>@else<x-state :mailbox="$m"/>@endif <span class="soft small break">
@if ($m->state === 'running'){{ ($run?->progress['folder'] ?? '') !== '' ? __('migrations.folder', ['folder' => mb_convert_encoding($run->progress['folder'], 'UTF-8', 'UTF7-IMAP')]) : __('migrations.counting') }}
@elseif ($m->state === 'paused_quota' && $run?->not_before){{ __('migrations.resumes', ['when' => Format::when($run->not_before)]) }}
@elseif ($m->reason && $m->state !== 'failed'){{ Reasons::explain($transfer, $m->reason)['title'] }}@endif</span></span></li>
@empty
<li class="acc"><span class="soft">{{ __('migrations.none_found') }}</span></li>
@endforelse
</ul>
@if ($more)<div class="do"><a class="btn" href="?show={{ $filter }}&amp;q={{ urlencode($q) }}&amp;all=1">{{ trans_choice('migrations.show_more', $more, ['count' => $more]) }}</a></div>@endif
</div>
</section>
<div class="row s"><p class="soft small">{{ __('migrations.good_to_know') }}</p>@if ($overview->in('success', 'warnings')->isNotEmpty())<a href="/migrations/{{ $transfer->id }}/report"><strong>{{ __('report.see') }}</strong></a>@endif @can('manage')<a href="/migrations/{{ $transfer->id }}/accounts">{{ __('migrations.manage_accounts') }}</a>@endcan</div>
@endsection
