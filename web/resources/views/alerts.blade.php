@extends('layouts.page', ['title' => __('alerts.title')])
@section('content')
<h1>{{ __('alerts.title') }}</h1>
<form class="stack m" method="post" action="/alerts">@csrf
<p>{{ __('alerts.address', ['email' => $user->email]) }}</p>
<ul class="guide">@foreach (__($user->isOperator() ? 'alerts.list_operator' : 'alerts.list_manager') as $line)<li>{{ $line }}</li>@endforeach</ul>
<label class="check"><input type="checkbox" name="alerts" value="1" @checked($user->alerts)><span>{{ __('alerts.want') }}<br><span class="soft small">{{ __('alerts.want_help') }}</span></span></label>
<div class="do"><button type="submit" class="btn p">{{ __('admin.save') }}</button></div>
</form>
@endsection
