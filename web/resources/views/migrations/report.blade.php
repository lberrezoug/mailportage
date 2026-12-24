@extends('layouts.page', ['title' => __('report.title', ['name' => $report->overview->transfer->name])])
@php($t = $report->overview->transfer) @php($sum = $report->totals()) @php($verdict = $report->verdict()) @php($missing = $report->missing()) @php($base = "/migrations/{$t->id}")
@section('content')
<div class="row s"><div class="stack"><a href="{{ $base }}">{{ $t->name }}</a><h1>{{ __('report.heading') }}</h1>
<span class="state {{ ['complete' => 'ok', 'duplicates' => 'warn', 'gaps' => 'warn', 'partial' => 'fail', 'nothing' => ''][$verdict] }}">{{ __("report.verdict_$verdict") }}</span><span class="soft">{{ $report->compared() }}</span></div>
@if ($verdict !== 'nothing')<div class="do"><a class="btn p" href="{{ $base }}/report.pdf">{{ __('report.get_pdf') }}</a><a class="btn" href="{{ $base }}/report.csv">{{ __('report.get_csv') }}</a></div>@endif</div>
<dl class="facts">
<div><dt>{{ __('report.at_source') }}</dt><dd>{{ Format::number($sum['source']) }}</dd></div>
<div><dt>{{ __('report.found') }}</dt><dd>{{ Format::number($sum['found']) }}</dd></div>
<div><dt>{{ __('report.set_aside') }}</dt><dd>{{ Format::number($sum['duplicates']) }}</dd></div>
<div><dt>{{ __('report.missing') }}</dt><dd>{{ Format::number($sum['missing']) }}</dd></div>
<div><dt>{{ __('report.volume') }}</dt><dd>{{ Format::bytes($sum['bytes']) }}</dd></div>
<div><dt>{{ __('report.accounts') }}</dt><dd>{{ $sum['done'] }} / {{ $sum['accounts'] }}</dd></div>
</dl>
<p class="soft">{{ __('report.how_counted') }}</p>
@if ($sum['missing'] || $missing)
<section class="stack m"><h2>{{ __('report.missing_title') }}</h2>
<ul class="list">
@foreach (array_slice($missing, 0, 50) as $m)
<li class="acc gone"><strong>{{ $m->subject === '' ? __('report.no_subject') : $m->subject }}<br><span class="soft small">{{ $m->account }}, {{ $m->folder }}</span></strong><span class="what soft small break">{{ $m->answer }}</span></li>
@endforeach
</ul>
@php($hidden = max(0, $sum['missing'] - min(50, count($missing))))
@if ($hidden)<p class="soft">{{ trans_choice('report.not_listed', $hidden, ['count' => Format::number($hidden)]) }}</p>@endif
@if ($missing)<div class="do"><a class="btn q" href="{{ $base }}/not-copied.csv">{{ __('report.get_missing') }}</a></div>@endif
</section>
@endif
<section class="stack m"><h2>{{ __('report.by_account') }}</h2>
<ul class="list"><li class="acc sums headrow" aria-hidden="true"><span>{{ __('report.account') }}</span><span class="count">{{ __('report.source') }}</span><span class="count">{{ __('report.found_short') }}</span><span class="count">{{ __('report.duplicate') }}</span><span class="count">{{ __('report.missing') }}</span><span>{{ __('report.state') }}</span></li>
@foreach ($report->accounts as $a)
<li class="acc sums"><strong>{{ $a->user }}</strong>
@foreach (['source' => 'report.source', 'found' => 'report.found_short', 'duplicates' => 'report.duplicate', 'missing' => 'report.missing'] as $key => $word)<span class="count" data-word="{{ __($word) }}">{{ $a->measured ? Format::number($a->$key) : '–' }}</span>@endforeach
<span class="what"><span class="state {{ ['success' => 'ok', 'warnings' => 'warn', 'failed' => 'fail', 'running' => 'run', 'paused_quota' => 'pause'][$a->state] ?? '' }}">{{ __("migrations.state_{$a->state}") }}</span>@if ($report->why($a) !== '')<span class="soft small">{{ $report->why($a) }}</span>@endif</span></li>
@endforeach
</ul></section>
<section class="note stack"><h2>{{ __('report.to_know') }}</h2>
@foreach ($report->leftOut() as $reason => $folders)<p>{{ __("report.left_$reason", ['folders' => implode(', ', array_slice($folders, 0, 12)).(count($folders) > 12 ? '...' : '')]) }}</p>@endforeach
@if ($report->truncated())<p>{{ __('report.truncated', ['accounts' => implode(', ', array_slice($report->truncated(), 0, 8))]) }}</p>@endif
@if ($sum['duplicates'])<p>{{ trans_choice('report.duplicates', $sum['duplicates'], ['count' => Format::number($sum['duplicates'])]) }}</p>@endif
<p>{{ __('report.not_only_mail') }}</p></section>
@can('manage')
@if ($report->passwordsUntil !== null && $verdict !== 'nothing')
<section class="stack m"><h2>{{ __('report.finish_title') }}</h2><p>{{ __('report.finish_help', ['when' => Format::when($report->passwordsUntil)]) }}</p>
<form method="post" action="{{ $base }}/finish" data-confirm="{{ __('report.finish_confirm') }}">@csrf<div class="do"><button type="submit" class="btn d">{{ __('report.finish') }}</button></div></form></section>
@elseif ($report->passwordsUntil === null)<p class="soft">{{ __('report.no_password_left') }}</p>@endif
@endcan
@endsection
