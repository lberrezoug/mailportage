@extends('layouts.page', ['title' => __('auth.recovery_codes')])
@section('door')
<div class="stack l">
<h1>{{ __('auth.recovery_codes') }}</h1>
<p>{{ __('auth.recovery_help') }}</p>
<ul class="keys">@foreach ($codes as $code)<li>{{ $code }}</li>@endforeach</ul>
<a class="btn p" href="/">{{ __('auth.codes_saved') }}</a>
</div>
@endsection
