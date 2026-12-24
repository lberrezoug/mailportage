@props(['row', 'link' => true])
<div class="panel stack m">
<div class="stack"><h3>{{ $row->name }}</h3><p>{{ $row->customer }}. {{ __('admin.asked', ['when' => Format::when(\Illuminate\Support\Carbon::parse($row->updated_at))]) }}</p></div>
<dl class="facts"><div><dt>{{ __('admin.accounts_ready') }}</dt><dd>{{ $row->ready }} / {{ $row->accounts }}</dd></div><div><dt>{{ __('results.messages') }}</dt><dd>{{ Format::number($row->messages) }}</dd></div><div><dt>{{ __('results.volume') }}</dt><dd>{{ Format::bytes($row->bytes) }}</dd></div></dl>
@if ($row->review_note)<p class="state warn">{{ __('admin.refused_before', ['note' => $row->review_note]) }}</p>@endif
<p class="break"><strong>{{ __('migrations.source') }}</strong> {{ $row->sources }}<br><strong>{{ __('migrations.destination') }}</strong> {{ $row->dest_host }}</p>
<div class="do"><form method="post" action="/admin/migrations/{{ $row->id }}/approve">@csrf<input type="hidden" name="version" value="{{ $row->version }}"><button type="submit" class="btn p">{{ __('admin.approve') }}</button></form>
@if ($link)<a class="btn" href="/admin/migrations/{{ $row->id }}">{{ __('admin.examine') }}</a>@endif</div>
<details class="more"><summary>{{ __('admin.refuse') }}</summary>
<form class="stack m" method="post" action="/admin/migrations/{{ $row->id }}/refuse">@csrf
<label class="field">{{ __('admin.note') }}<input type="text" name="note" maxlength="500" required></label>
<div class="do"><button type="submit" class="btn d">{{ __('admin.refuse_send') }}</button></div></form></details>
</div>
