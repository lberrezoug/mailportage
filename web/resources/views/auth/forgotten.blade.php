@extends('layouts.page', ['title' => __('auth.forgotten')])
@section('door')
<form class="stack l" method="post" action="/password/forgotten">
@csrf
<h1>{{ __('auth.forgotten') }}</h1>
<p>{{ __('auth.forgotten_help') }}</p>
<label class="field">{{ __('auth.email') }}<input type="email" name="email" autocomplete="username" required autofocus></label>
<div class="row"><button type="submit" class="btn p">{{ __('auth.send_link') }}</button><a class="btn q" href="/login">{{ __('ui.back') }}</a></div>
</form>
@endsection
