@extends('layouts.page', ['title' => $customer->name])
@php($base = "/admin/customers/{$customer->id}")
@section('content')
<div class="row s"><div class="stack"><h1>{{ $customer->name }}</h1>
<p class="soft">{{ __('admin.since', ['when' => Format::when(\Illuminate\Support\Carbon::parse($customer->created_at))]) }} {{ __($customer->always_approve ? 'admin.each_approved' : ($customer->trusted ? 'admin.trusted' : 'admin.not_trusted')) }}</p>
@if ($customer->status === 'suspended')<span class="state fail">{{ __('admin.suspended') }}</span>@endif</div>
<form method="post" action="{{ $base }}/status" @if ($customer->status === 'active') data-confirm="{{ __('admin.suspend_confirm', ['name' => $customer->name]) }}" @endif>@csrf<input type="hidden" name="suspended" value="{{ $customer->status === 'active' ? 1 : 0 }}"><button type="submit" class="btn {{ $customer->status === 'active' ? 'd' : 'p' }}">{{ __($customer->status === 'active' ? 'admin.suspend' : 'admin.unsuspend') }}</button></form></div>
<section class="stack m"><h2>{{ __('migrations.title') }}</h2>
<ul class="list">
@forelse ($transfers as $t)
<li class="acc"><a href="/admin/migrations/{{ $t->id }}">{{ $t->name }}</a><span class="soft small break bar1">{{ $t->source_host }} → {{ $t->dest_host }}</span>
<span class="count">{{ $t->finished }} / {{ $t->accounts }}</span>
<span class="what"><span class="state {{ $t->state === 'awaiting_approval' ? 'pause' : ($t->failed ? 'fail' : ($t->state === 'approved' ? 'ok' : '')) }}">{{ $t->state === 'awaiting_approval' ? __('migrations.awaiting') : ($t->failed ? trans_choice('migrations.to_fix', $t->failed, ['count' => $t->failed]) : __($t->state === 'approved' ? 'admin.is_approved' : 'migrations.draft')) }}</span></span></li>
@empty
<li class="acc"><span class="soft">{{ __('migrations.none') }}</span></li>
@endforelse
</ul></section>
<div class="two">
<form class="panel stack m" method="post" action="{{ $base }}">@csrf
<h2>{{ __('admin.limits') }}</h2>
<label class="field">{{ __('admin.organisation') }}<input type="text" name="name" value="{{ old('name', $customer->name) }}" maxlength="200" required></label>
<div class="grid"><label class="field">{{ __('admin.max_running') }}<input type="number" name="max_running" min="1" max="200" value="{{ $customer->max_running }}" required></label>
<label class="field">{{ __('admin.max_mailboxes') }}<input type="number" name="max_mailboxes" min="1" max="100000" value="{{ $customer->max_mailboxes }}" required></label></div>
<label class="field">{{ __('admin.secret_days') }}<input type="number" name="secret_days" min="1" max="365" value="{{ $customer->secret_days }}" required></label>
<label class="check"><input type="checkbox" name="always_approve" value="1" @checked($customer->always_approve)><span>{{ __('admin.always_approve') }}</span></label>
<div class="do"><button type="submit" class="btn p">{{ __('admin.save') }}</button></div></form>
<div class="stack l">
<section class="stack m"><div class="stack"><h2>{{ __('admin.domains') }}</h2><p class="soft small">{{ __('admin.domains_help') }}</p></div>
@if ($domains)<ul class="list">@foreach ($domains as $d)<li class="pairline"><strong class="break">{{ $d }}</strong><form method="post" action="{{ $base }}/domains">@csrf @method('DELETE')<input type="hidden" name="domain" value="{{ $d }}"><button type="submit" class="btn q" aria-label="{{ __('migrations.remove') }} {{ $d }}">{{ __('migrations.remove') }}</button></form></li>@endforeach</ul>@endif
<form class="addline" method="post" action="{{ $base }}/domains">@csrf<label class="field">{{ __('admin.add_domain') }}<input type="text" name="domain" value="{{ old('domain') }}" placeholder="example.org" autocapitalize="none" spellcheck="false" required></label><button type="submit" class="btn">{{ __('migrations.add') }}</button></form></section>
<section class="stack m"><div class="stack"><h2>{{ __('admin.certificates') }}</h2><p class="soft small">{{ __('admin.certificates_help') }}</p></div>
@if ($exceptions)<ul class="list">@foreach ($exceptions as $h)<li class="pairline"><strong class="break">{{ $h }}</strong><form method="post" action="{{ $base }}/certificates">@csrf @method('DELETE')<input type="hidden" name="host" value="{{ $h }}"><button type="submit" class="btn q" aria-label="{{ __('migrations.remove') }} {{ $h }}">{{ __('migrations.remove') }}</button></form></li>@endforeach</ul>@endif
<form class="addline" method="post" action="{{ $base }}/certificates" data-confirm="{{ __('admin.certificate_confirm') }}">@csrf<label class="field">{{ __('migrations.server') }}<input type="text" name="host" value="{{ old('host') }}" placeholder="mail.example.org" autocapitalize="none" spellcheck="false" required></label><button type="submit" class="btn">{{ __('admin.accept_certificate') }}</button></form></section>
</div></div>
<section class="stack m"><h2>{{ __('users.title') }}</h2>
<ul class="list">
@foreach ($users as $u)
<li class="acc three below"><strong>{{ $u->name }}<br><span class="soft small break">{{ $u->email }}</span></strong>
<span class="what stack">@if ($u->password === null)<span class="state">{{ __('users.pending') }}</span>@elseif ($u->totp_confirmed_at === null)<span class="state warn">{{ __('users.unprotected') }}</span>@else<span class="state ok">{{ __('users.'.$u->role) }}</span>@endif
<span class="soft small">{{ $u->last_login_at === null ? __('users.never') : __('users.seen', ['when' => Format::when($u->last_login_at)]) }}</span></span>
<span class="act">@if ($u->password === null)<form method="post" action="{{ $base }}/users/{{ $u->id }}/invitation">@csrf<button type="submit" class="btn q">{{ __('users.resend') }}</button></form>
@elseif ($u->totp_confirmed_at !== null)<form method="post" action="{{ $base }}/users/{{ $u->id }}/two-factor" data-confirm="{{ __('users.reset_confirm', ['name' => $u->name]) }}">@csrf<button type="submit" class="btn q">{{ __('users.reset_two_factor') }}</button></form>@endif</span></li>
@endforeach
</ul>
<details class="more"><summary>{{ __('users.invite') }}</summary>
<form class="stack m" method="post" action="{{ $base }}/users">@csrf
<div class="grid"><label class="field">{{ __('users.name') }}<input type="text" name="name" maxlength="200" required></label><label class="field">{{ __('auth.email') }}<input type="email" name="email" required></label>
<label class="field">{{ __('users.role') }}<select name="role"><option value="manager">{{ __('users.manager') }}</option><option value="viewer">{{ __('users.viewer') }}</option></select></label></div>
<div class="do"><button type="submit" class="btn p">{{ __('users.send') }}</button></div></form></details></section>
<section class="stack m"><h2>{{ __('admin.last_actions') }}</h2><x-journal :entries="$entries"/></section>
<p class="soft">{{ __('admin.no_password') }}</p>
@endsection
