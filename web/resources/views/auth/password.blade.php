@extends('layouts.page', ['title' => __('auth.choose_password')])
@section('door')
<form class="stack l" method="post" action="/access/{{ $token }}">
@csrf
<h1>{{ __('auth.choose_password') }}</h1>
<p>{{ $user->email }}</p>
<input type="hidden" name="username" value="{{ $user->email }}" autocomplete="username">
<label class="field">{{ __('auth.password') }}<input type="password" name="password" autocomplete="new-password" minlength="12" required autofocus></label>
<label class="field">{{ __('auth.repeat') }}<input type="password" name="password_confirmation" autocomplete="new-password" minlength="12" required></label>
<p class="soft small">{{ __('auth.password_rule') }}</p>
<button type="submit" class="btn p">{{ __('ui.continue') }}</button>
</form>
@endsection
