@extends('layouts.page', ['title' => __('auth.protect')])
@section('door')
<form class="stack l" method="post" action="/two-factor">
@csrf
<h1>{{ __('auth.protect') }}</h1>
<p>{{ __('auth.scan') }}</p>
<div class="qr" role="img" aria-label="QR code">{!! $qr !!}</div>
<p class="small soft">{{ __('auth.type_key') }}<br><strong class="break">{{ $secret }}</strong></p>
<label class="field code">{{ __('auth.code') }}<input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" placeholder="000000" required autofocus></label>
<button type="submit" class="btn p">{{ __('auth.enable') }}</button>
</form>
@endsection
