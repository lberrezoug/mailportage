@props(['transfer', 'issue' => null])
@php($creates = \App\Services\Destination::canCreate($transfer))
<form class="stack m" method="post" action="/migrations/{{ $transfer->id }}/accounts">
@csrf
@if ($issue)<input type="hidden" name="issue" value="{{ $issue->id }}">@endif
<div class="grid">
<label class="field">{{ __('migrations.source_account') }}<input type="text" name="source_user" value="{{ $issue?->source_user }}" required autocapitalize="none" spellcheck="false" inputmode="email"></label>
@if ($transfer->source_profile !== 'microsoft')<label class="field">{{ __('migrations.source_password') }}<input type="password" name="source_password" autocomplete="new-password" required></label>@endif
<label class="field">{{ __('migrations.dest_account') }}<input type="email" name="dest_user" value="{{ $issue?->dest_user }}" required></label>
@if ($transfer->dest_profile !== 'microsoft')<label class="field">{{ __('migrations.dest_password') }}<input type="password" name="dest_password" autocomplete="new-password" @required(! $creates)>@if ($creates)<span class="soft small hint">{{ __('destination.empty_creates') }}</span>@endif</label>@endif
</div>
<div class="do"><button type="submit" class="btn p">{{ $issue ? __('import.save_line') : __('migrations.add') }}</button></div>
</form>
