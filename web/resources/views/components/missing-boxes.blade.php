@props(['transfer', 'overview', 'admin', 'task'])
@php
$busy = $task !== null && $task->state !== 'done';
$refused = ! $busy && $task?->reason !== null && str_starts_with($task->reason, 'admin_');
$why = $refused ? Reasons::explain($transfer, $task->reason) : null;
$verified = $admin !== null && ! $busy && ! $refused;
@endphp
<section class="stack m" id="destination" @if ($busy) data-live @endif>
<h2>{{ __('destination.title') }}</h2>
@if ($busy)
<span class="state run">{{ __($task->kind === 'create' ? 'destination.busy_create' : 'destination.busy_compare') }}</span>
@elseif ($verified)
<span class="state ok">{{ __('destination.verified') }}</span>
<p class="break">{{ $admin->admin_user }}<br><span class="soft small">{{ $admin->host }}</span></p>
<dl class="facts"><div><dt>{{ __('destination.there') }}</dt><dd>{{ $overview->mailboxes->whereIn('presence', ['present', 'created'])->count() }}</dd></div><div><dt>{{ __('destination.state_absent') }}</dt><dd>{{ $overview->mailboxes->where('presence', 'absent')->count() }}</dd></div></dl>
<p class="soft small">{{ __('destination.erased') }}</p>
<form method="post" action="/migrations/{{ $transfer->id }}/destination">@csrf @method('DELETE')<button type="submit" class="btn q">{{ __('destination.forget') }}</button></form>
@else
<div class="choose">
<label class="check"><input type="radio" name="missing" value="tell" form="none" @checked(! $refused && ! old('admin_address'))><span>{{ __('destination.tell') }}<br><span class="soft small">{{ __('destination.tell_help') }}</span></span></label>
<label class="check"><input type="radio" name="missing" value="create" form="none" @checked($refused || old('admin_address'))><span>{{ __('destination.do_create') }}<br><span class="soft small">{{ __('destination.do_create_help') }}</span></span></label>
@if ($refused)<div class="note bad"><p><strong>{{ $why['title'] }}</strong> {{ $why['action'] }}</p></div>@endif
<form class="stack m when-create" method="post" action="/migrations/{{ $transfer->id }}/destination">@csrf
<label class="field">{{ __('destination.address') }}<input type="text" name="admin_address" value="{{ old('admin_address', 'https://'.($admin->host ?? $transfer->dest_host)) }}" required autocapitalize="none" autocorrect="off" spellcheck="false" inputmode="url"></label>
<label class="field">{{ __('destination.user') }}<input type="email" name="admin_user" value="{{ old('admin_user', $admin->admin_user ?? '') }}" required autocomplete="off"></label>
<label class="field">{{ __('destination.password') }}<input type="password" name="admin_password" required autocomplete="new-password"></label>
<p class="soft small">{{ __('destination.domain_only') }}</p>
<div class="do"><button type="submit" class="btn">{{ __('destination.verify') }}</button></div>
</form>
</div>
@endif
</section>
