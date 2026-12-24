@extends('layouts.page', ['title' => $overview->transfer->name])
@php($t = $overview->transfer) @php($counts = $overview->counts())
@section('content')
<div class="stack"><a href="/admin/customers/{{ $row->tenant_id }}">{{ $row->customer }}</a><h1>{{ $t->name }}</h1>
<p class="soft">{{ __('admin.created', ['when' => Format::when(\Illuminate\Support\Carbon::parse($row->created_at))]) }}@if ($row->attested_name) {{ __('admin.attested', ['name' => $row->attested_name, 'when' => Format::when(\Illuminate\Support\Carbon::parse($row->attested_at))]) }}@endif</p></div>
@if ($waiting)<x-approval :row="$waiting" :link="false"/>@endif
<x-way :transfer="$t" :percent="$overview->totals()['percent']" :live="$overview->busy()"/>
<dl class="facts">@foreach ($counts as $state => $n)<div><dt>{{ __("migrations.state_$state") }}</dt><dd>{{ $n }}</dd></div>@endforeach</dl>
@if ($overview->busy())<form method="post" action="/admin/migrations/{{ $t->id }}/stop" data-confirm="{{ __('admin.stop_confirm', ['name' => $t->name]) }}">@csrf<div class="do"><button type="submit" class="btn d">{{ __('migrations.stop') }}</button></div></form>@endif
<section class="stack m"><h2>{{ trans_choice('migrations.accounts_count', $overview->mailboxes->count(), ['count' => $overview->mailboxes->count()]) }}</h2>
<ul class="list">
@foreach ($overview->mailboxes as $m)
<li class="acc"><strong>{{ $m->dest_user }}@if ($m->source_user !== $m->dest_user)<br><span class="soft small">{{ __('migrations.from', ['account' => $m->source_user]) }}</span>@endif</strong>
<span class="soft small break bar1">{{ $m->source_host ?? $t->source_host }}</span><span class="count">{{ Format::number($m->messages) }}</span>
<span class="what">@if ($m->state === 'failed')<span class="state fail">{{ Reasons::explain($t, $m->reason)['title'] }}</span>@else<x-state :mailbox="$m"/>@endif</span></li>
@endforeach
</ul></section>
@endsection
