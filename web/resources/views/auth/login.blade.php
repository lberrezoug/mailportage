@extends('layouts.page', ['title' => __('auth.sign_in')])
@section('door')
<form class="stack l" method="post" action="/login">
@csrf
<h1>{{ __('auth.sign_in') }}</h1>
<label class="field">{{ __('auth.email') }}<input type="email" name="email" value="{{ old('email') }}" autocomplete="username" required autofocus></label>
<label class="field">{{ __('auth.password') }}<input type="password" name="password" autocomplete="current-password" required></label>
@if ($recovery)
<label class="field code">{{ __('auth.recovery_code') }}<input type="text" name="code" autocomplete="off" autocapitalize="none" spellcheck="false"></label>
@else
<label class="field code">{{ __('auth.code') }}<input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" placeholder="000000"></label>
<p class="soft small">{{ __('auth.first_visit') }}</p>
@endif
<button type="submit" class="btn p">{{ __('auth.sign_in') }}</button>
<div class="row s small"><a href="/password/forgotten">{{ __('auth.forgotten') }}</a>
@if ($recovery)<a href="/login">{{ __('auth.use_code') }}</a>@else<a href="/login?recovery=1">{{ __('auth.use_recovery') }}</a>@endif
</div>
</form>
@endsection
