@extends('layouts.page', ['title' => __('migrations.title')])
@section('content')
<div class="row s"><h1>{{ __('migrations.mine') }}</h1>@can('manage')@if ($overviews->isNotEmpty())<a class="btn p" href="/migrations/new">{{ __('migrations.new') }}</a>@endif @endcan</div>
<div id="list" data-live>
@if ($overviews->isEmpty())
<div class="panel stack m"><h2>{{ __('migrations.none') }}</h2><p>{{ __('migrations.none_help') }}</p>@can('manage')<div class="do"><a class="btn p" href="/migrations/new">{{ __('migrations.new') }}</a></div>@endcan</div>
@else
<ul class="list lanes">
@foreach ($overviews as $o)
@php($t = $o->transfer) @php($totals = $o->totals()) @php($failed = $o->in('failed')->count()) @php($count = $o->mailboxes->count()) @php($on = $o->launched())
<li>
<div class="stack"><h2><a href="/migrations/{{ $t->id }}">{{ $t->name }}</a></h2>
<span class="state {{ ! $on ? '' : ($t->state === 'awaiting_approval' ? 'pause' : ($o->busy() ? 'run' : ($totals['percent'] === 100 ? ($o->in('warnings')->count() ? 'warn' : 'ok') : 'fail'))) }}">{{ ! $on ? __('migrations.draft') : ($t->state === 'awaiting_approval' ? __('migrations.awaiting') : ($o->busy() ? __('migrations.running') : ($totals['percent'] === 100 ? __('migrations.finished') : __('migrations.incomplete')))) }}, {{ trans_choice('migrations.accounts_count', $count, ['count' => $count]) }}</span></div>
<span class="pct">@if ($on && $totals['percent'] !== null){{ $totals['percent'] }} %@endif</span>
<x-way :transfer="$t" :percent="$on ? $totals['percent'] : 0" :live="$o->busy()"/>
@if ($failed || ($on && $totals['total']) || ! $on)
<div class="foot"><span class="soft num">@if ($on && $totals['total']){{ __('migrations.messages_of', ['done' => Format::number($totals['done']), 'total' => Format::number($totals['total'])]) }}@endif</span>
@if ($failed)<a href="/migrations/{{ $t->id }}{{ $on ? '#failed' : '/results' }}"><strong>{{ trans_choice('migrations.to_fix', $failed, ['count' => $failed]) }}</strong></a>
@elseif (! $on)@can('manage')<a href="/migrations/{{ $t->id }}"><strong>{{ __('migrations.resume') }}</strong></a>@endcan @endif</div>
@endif
</li>
@endforeach
</ul>
@endif
</div>
<p class="soft">{{ __('migrations.what_is_copied') }}</p>
@endsection
