@extends('layouts.page', ['title' => $transfer->name])
@section('content')
@php($bad = $overview->mailboxes->filter(fn ($m) => $m->state === 'failed' || ($m->state === 'draft' && ! $m->wanted))->values())
@php($busy = $overview->in('checking')->count())
@php($ready = $overview->in('ready')) @php($clean = $ready->filter(fn ($m) => $m->warningCodes() === [])->count()) @php($doubt = $ready->filter(fn ($m) => $m->warningCodes() !== [])->values())
<x-steps :at="4"/>
@if ($transfer->review_note && $transfer->state === 'draft')<div class="note bad" role="alert"><p><strong>{{ __('migrations.refused_title') }}</strong> {{ $transfer->review_note }}</p><p>{{ __('migrations.refused_help') }}</p></div>@endif
<x-new-passwords :transfer="$transfer"/>
<div id="results" class="stack l" @if ($busy) data-live @endif>
<div class="stack m"><h1>{{ $busy ? trans_choice('results.testing', $busy, ['count' => $busy]) : ($bad->isEmpty() ? __('results.all_good') : trans_choice('results.to_correct', $bad->count(), ['count' => $bad->count()])) }}</h1><p class="soft">{{ $transfer->name }}. {{ __('results.nothing_copied') }}</p></div>
<dl class="facts">
<div><dt>{{ __('results.ready') }}</dt><dd>{{ $clean }}</dd></div>
@if ($doubt->isNotEmpty())<div><dt>{{ __('results.doubt') }}</dt><dd>{{ $doubt->count() }}</dd></div>@endif
<div><dt>{{ __('results.messages') }}</dt><dd>{{ Format::number($overview->mailboxes->sum('messages')) }}</dd></div>
<div><dt>{{ __('results.volume') }}</dt><dd>{{ Format::bytes($overview->mailboxes->sum('bytes')) }}</dd></div>
</dl>
@if ($bad->isNotEmpty())
<section class="stack m">
<h2>{{ __('results.bad') }}</h2>
<ul class="fix">
@foreach ($bad as $m)<x-problem :overview="$overview" :mailbox="$m" :code="$overview->problem($m)"/>@endforeach
</ul>
<div class="do"><form method="post" action="/migrations/{{ $transfer->id }}/check">@csrf @foreach ($bad as $m)<input type="hidden" name="mailboxes[]" value="{{ $m->id }}">@endforeach<button type="submit" class="btn">{{ trans_choice('results.test_again', $bad->count(), ['count' => $bad->count()]) }}</button></form>
<a class="btn q" href="/migrations/{{ $transfer->id }}/problems.csv">{{ __('results.download') }}</a><a class="btn q" href="/migrations/{{ $transfer->id }}/accounts">{{ __('results.accounts') }}</a></div>
</section>
@endif
@unless ($busy)
<form class="stack l" method="post" action="/migrations/{{ $transfer->id }}/launch">
@csrf
@if ($doubt->isNotEmpty())
<section class="stack m"><h2>{{ __('results.doubt') }}</h2>
<ul class="fix warn">
@foreach ($doubt as $m)
<li><label class="check"><input type="checkbox" name="accepted[]" value="{{ $m->id }}"><span><strong class="break">{{ $m->dest_user }}</strong>@foreach ($m->warningCodes() as $code)<br><span class="state warn">{{ __("reasons.$code.title") }}</span><br><span class="soft small">{{ __("reasons.$code.action") }}</span>@endforeach<br>{{ __('results.anyway') }}</span></label></li>
@endforeach
</ul></section>
@endif
@if ($ready->isNotEmpty())
<div class="panel stack m"><h2>{{ __($bad->isEmpty() ? 'results.go_title' : 'results.go_some_title') }}</h2>
<p>{{ __($bad->isEmpty() ? 'results.go_text' : 'results.go_some_text') }}@if ($needsApproval) {{ __('results.approval') }}@endif</p>
<div class="do"><button type="submit" class="btn p">{{ trans_choice('results.go_button', $clean, ['count' => $clean]) }}</button>@if ($bad->isNotEmpty())<a class="btn" href="/migrations">{{ __('results.wait_button') }}</a>@endif</div></div>
@else
<div class="do"><a class="btn" href="/migrations">{{ __('results.wait_button') }}</a></div>
@endif
</form>
@endunless
</div>
@endsection
