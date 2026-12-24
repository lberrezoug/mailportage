@extends('layouts.page', ['title' => $transfer->name])
@section('content')
@php($n = $overview->mailboxes->count())
<x-steps :at="3"/>
<h1>{{ $transfer->name }}</h1>
@if ($creates)<div class="two">@endif
<form class="panel stack m" method="post" action="/migrations/{{ $transfer->id }}/import" enctype="multipart/form-data">
@csrf
<div class="stack"><h2>{{ __('import.title') }}</h2><p class="soft">{{ __('import.help') }}</p></div>
<label class="field">{{ __('import.file') }}<input type="file" name="file" accept=".csv,.txt,text/csv" required></label>
<div class="do"><button type="submit" class="btn p">{{ __('import.send') }}</button><a class="btn" href="/migrations/{{ $transfer->id }}/template.csv">{{ __('import.template') }}</a></div>
</form>
@if ($creates)<x-missing-boxes :transfer="$transfer" :overview="$overview" :admin="$admin" :task="$task"/></div>@endif
@if ($issues->isNotEmpty())
<section class="stack m">
<h2>{{ trans_choice('import.to_correct', $issues->count(), ['count' => $issues->count()]) }}</h2>
<ul class="fix">
@foreach ($issues as $i => $issue)
@php($codes = array_values(array_filter(explode(',', trim($issue->codes, '{}')))))
@php($words = array_map(fn ($code) => Lang::has("import.code.$code") ? ['title' => __("import.code.$code", ['line' => $issue->other_line]), 'action' => ''] : Reasons::explain($transfer, $code), $codes))
<li><details @if ($i === 0) open @endif><summary><strong>{{ __('import.line', ['line' => $issue->line]) }}@if ($issue->dest_user !== ''), {{ $issue->dest_user }}@endif</strong><span class="state fail">{{ $words[0]['title'] }}</span></summary>
<div class="open">@foreach ($words as $j => $w)@if ($j > 0 || $w['action'] !== '')<p>{{ $j > 0 ? $w['title'] : '' }} {{ $w['action'] }}</p>@endif @endforeach<x-account-form :transfer="$transfer" :issue="$issue"/></div></details></li>
@endforeach
</ul>
</section>
@endif
@if ($creates && $n)
@php($waiting = $overview->mailboxes->filter(fn ($m) => in_array($m->state, ['draft', 'failed'], true) && $m->presence !== 'absent' && in_array('dest', $overview->missing($m), true))->values())
@php($known = $task !== null && $task->state === 'done' && $task->reason === null)
@if ($waiting->isNotEmpty())
<section class="stack m">
<h2>{{ trans_choice('destination.need_password', $waiting->count(), ['count' => $waiting->count()]) }}</h2>
@if (! $known)<p class="note">{{ __('destination.need_access') }}</p>@endif
@if ($known || $waiting->count() <= 3)
@if ($known)<p class="soft">{{ __('destination.need_password_help') }}</p>@endif
<ul class="fix">@foreach ($waiting as $m)<x-problem :overview="$overview" :mailbox="$m" :code="$m->presence === null ? 'dest_password_missing' : 'dest_box_present'" stay/>@endforeach</ul>
@endif
</section>
@endif
@endif
<details class="more"><summary>{{ __('migrations.add_one') }}</summary><x-account-form :transfer="$transfer"/></details>
@if ($n)
<section class="stack m">
<h2>{{ trans_choice('migrations.accounts_count', $n, ['count' => $n]) }}</h2>
<ul class="list">
@foreach ($overview->mailboxes as $m)
<li class="acc three"><strong>{{ $m->dest_user }}@if ($m->source_user !== $m->dest_user)<br><span class="soft small">{{ __('migrations.from', ['account' => $m->source_user]) }}</span>@endif</strong><span class="what"><x-state :mailbox="$m"/></span>
<form class="act" method="post" action="/migrations/{{ $transfer->id }}/accounts/{{ $m->id }}" data-confirm="{{ __('migrations.remove_confirm', ['account' => $m->dest_user]) }}">@csrf @method('DELETE')<button type="submit" class="btn q" aria-label="{{ __('migrations.remove') }} {{ $m->dest_user }}">{{ __('migrations.remove') }}</button></form></li>
@endforeach
</ul>
</section>
@php($absent = $overview->mailboxes->where('presence', 'absent')->whereIn('state', ['draft', 'failed'])->count())
@if ($creates && $absent && $admin !== null && $task?->state === 'done')
@php($complete = $overview->mailboxes->filter(fn ($m) => $m->presence !== 'absent' && in_array($m->state, ['draft', 'failed'], true) && $overview->missing($m) === [])->count())
<form class="panel stack m" method="post" action="/migrations/{{ $transfer->id }}/destination/create">@csrf
<div class="stack"><h2>{{ trans_choice('destination.create_title', $absent, ['count' => $absent]) }}</h2><p>{{ __('destination.create_help') }}@if ($complete) {{ trans_choice('destination.create_others', $complete, ['count' => $complete]) }}@endif</p></div>
<label class="check"><input type="checkbox" name="confirmed" value="1" required><span>{{ __('destination.confirm', ['host' => $transfer->dest_host]) }}<br><span class="soft small">{{ __('destination.confirm_help') }}</span></span></label>
<div class="do"><button type="submit" class="btn p">{{ trans_choice('destination.create', $absent, ['count' => $absent]) }}</button><a class="btn q" href="/migrations/{{ $transfer->id }}/prepare">{{ __('ui.back') }}</a></div></form>
@else
<form class="stack m" method="post" action="/migrations/{{ $transfer->id }}/check">@csrf<p class="soft">{{ __('migrations.test_help') }}</p><div class="do"><button type="submit" class="btn p">{{ trans_choice('migrations.test_accounts', $n, ['count' => $n]) }}</button><a class="btn q" href="/migrations/{{ $transfer->id }}/prepare">{{ __('ui.back') }}</a></div></form>
@endif
@endif
@endsection
