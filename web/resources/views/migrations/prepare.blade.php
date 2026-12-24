@extends('layouts.page', ['title' => $transfer->name])
@section('content')
<x-steps :at="2"/>
<div class="stack m"><h1>{{ $transfer->name }}</h1><p><strong>{{ __('prepare.before') }}</strong> {{ __('prepare.before_help') }}</p></div>
<div class="two">
@foreach (['source', 'dest'] as $side)
@php($profile = $transfer->{$side.'_profile'})
@php($guide = in_array($profile, ['google', 'microsoft'], true) ? $profile : 'server')
<section class="stack m">
<h2>{{ __('migrations.'.($side === 'source' ? 'source' : 'destination')) }}{{ app()->getLocale() === 'fr' ? ' : ' : ': ' }}{{ config("providers.$profile.host") ? config("providers.$profile.name") : $transfer->{$side.'_host'} }}</h2>
<ul class="guide">
@foreach (__("prepare.$guide") as $key => $item)
@continue(($item['only'] ?? $side) !== $side)
<li><strong>{{ $item['title'] }}</strong><span class="soft">{{ $item["text_$profile"] ?? $item['text'] }}</span></li>
@endforeach
</ul>
@if ($profile === 'microsoft')
<form class="panel stack m" method="post" action="/migrations/{{ $transfer->id }}/microsoft/{{ $side }}">
@csrf
<div class="do"><a class="btn" href="/migrations/microsoft365.ps1">{{ __('prepare.script') }}</a></div>
<label class="field">{{ __('prepare.directory') }}<input type="text" name="directory" required autocomplete="off" autocapitalize="none" spellcheck="false"></label>
<label class="field">{{ __('prepare.client') }}<input type="text" name="client" required autocomplete="off" autocapitalize="none" spellcheck="false"></label>
<label class="field">{{ __('prepare.secret') }}<input type="password" name="secret" required autocomplete="new-password"></label>
<div class="do"><button type="submit" class="btn p">{{ __('prepare.save_access') }}</button></div>
@if ($access->has($side))<span class="state ok break">{{ __('prepare.access_saved', ['client' => $access[$side]->client_id]) }}</span>@endif
</form>
@endif
</section>
@endforeach
</div>
<div class="do"><a class="btn p" href="/migrations/{{ $transfer->id }}/accounts">{{ __('prepare.next') }}</a><a class="btn q" href="/migrations">{{ __('migrations.save_draft') }}</a></div>
@endsection
