@extends('layouts.page', ['title' => __('users.title')])
@section('content')
<div class="stack"><h1>{{ __('users.title') }}</h1><p class="soft">{{ __('users.intro', ['organisation' => $organisation]) }}</p></div>
<ul class="list">
@foreach ($users as $person)
<li class="acc three"><strong>{{ $person->name }}@if ($person->is(auth()->user())) {{ __('users.you') }}@endif<br><span class="soft small break">{{ $person->email }}</span></strong>
<span class="what stack">@if ($person->password === null)<span class="state">{{ __('users.pending') }}</span>@elseif ($person->totp_confirmed_at === null)<span class="state warn">{{ __('users.unprotected') }}</span>@else<span class="state ok">{{ __('users.'.$person->role) }}</span>@endif
<span class="soft small">{{ $person->password === null ? __('users.'.$person->role) : ($person->last_login_at === null ? __('users.never') : __('users.seen', ['when' => Format::when($person->last_login_at)])) }}</span></span>
<span class="act">@unless ($person->is(auth()->user()))
<details class="menu light"><summary>{{ __('users.change') }}</summary><div class="sheet">
@if ($person->password === null)<form method="post" action="/users/{{ $person->id }}/invitation">@csrf<button type="submit">{{ __('users.resend') }}</button></form>
@elseif ($person->totp_confirmed_at !== null)<form method="post" action="/users/{{ $person->id }}/two-factor" data-confirm="{{ __('users.reset_confirm', ['name' => $person->name]) }}">@csrf<button type="submit">{{ __('users.reset_two_factor') }}</button></form>@endif
<form method="post" action="/users/{{ $person->id }}" data-confirm="{{ __('users.remove_confirm', ['name' => $person->name]) }}">@csrf @method('DELETE')<button type="submit">{{ __('users.remove') }}</button></form>
</div></details>@endunless</span></li>
@endforeach
</ul>
<form class="panel stack m" method="post" action="/users">
@csrf
<div class="stack"><h2>{{ __('users.invite') }}</h2><p class="soft small">{{ __('users.roles_help') }}</p></div>
<div class="grid">
<label class="field">{{ __('users.name') }}<input type="text" name="name" value="{{ old('name') }}" maxlength="200" required></label>
<label class="field">{{ __('auth.email') }}<input type="email" name="email" value="{{ old('email') }}" required></label>
<label class="field">{{ __('users.role') }}<select name="role"><option value="viewer">{{ __('users.viewer') }}</option><option value="manager" @selected(old('role') === 'manager')>{{ __('users.manager') }}</option></select></label>
</div>
<div class="do"><button type="submit" class="btn p">{{ __('users.send') }}</button></div>
</form>
<p class="soft small">{{ __('users.lost_phone_help') }}</p>
@endsection
