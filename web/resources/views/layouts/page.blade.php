<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<meta name="theme-color" content="#0f2b23">
<title>{{ $title }} - {{ config('app.name') }}</title>
<link rel="preload" href="/fonts/IBMPlexSans-Regular.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="/app.css?v={{ filemtime(public_path('app.css')) }}">
<script src="/app.js?v={{ filemtime(public_path('app.js')) }}" defer></script>
</head>
<body>
@php($in = session('two_factor') && auth()->check())
@php($menu = ! $in ? [] : (auth()->user()->isOperator()
    ? ['/admin' => __('admin.supervision'), '/admin/customers' => __('admin.customers'), '/admin/journal' => __('admin.journal'), '/admin/settings' => __('admin.settings')]
    : ['/migrations' => __('migrations.title')] + (auth()->user()->isManager() ? ['/users' => __('users.title')] : [])))
@php($here = collect(array_keys($menu))->filter(fn ($u) => request()->is(ltrim($u, '/'), ltrim($u, '/').'/*'))->sortByDesc(fn ($u) => strlen($u))->first())
<header class="bar"><div class="wrap">
<a class="mark" href="/"><svg viewBox="0 0 34 12" aria-hidden="true"><path d="M6 6h22" stroke="#7fd1ae" stroke-width="4"/><circle cx="6" cy="6" r="4" fill="#0f2b23" stroke="#7fd1ae" stroke-width="3"/><circle cx="28" cy="6" r="6" fill="#ff8a45"/></svg>{{ config('app.name') }}</a>
@if ($in)
<nav aria-label="{{ __('ui.menu') }}">
@foreach ($menu as $url => $word)<a href="{{ $url }}" @if ($url === $here) aria-current="page" @endif>{{ $word }}</a>@endforeach
</nav>
@endif
<details class="menu">
<summary data-word="{{ __('ui.menu_short') }}"><span class="who">{{ auth()->user()?->name ?? config('mailportage.languages')[app()->getLocale()] }}</span></summary>
<div class="sheet">
@foreach ($menu as $url => $word)<a class="narrow-only" href="{{ $url }}">{{ $word }}</a>@endforeach
@if ($in && auth()->user()->role !== 'viewer')<a href="/alerts">{{ __('alerts.title') }}</a>@endif
@foreach (config('mailportage.languages') as $code => $name)
@if ($code !== app()->getLocale())@if ($in)<form method="post" action="/language/{{ $code }}">@csrf<button type="submit" lang="{{ $code }}">{{ $name }}</button></form>@else<a href="/language/{{ $code }}" lang="{{ $code }}">{{ $name }}</a>@endif @endif
@endforeach
@auth<form method="post" action="/logout">@csrf<button type="submit">{{ __('auth.sign_out') }}</button></form>@endauth
</div>
</details>
</div></header>
@hasSection('door')
<main class="door">
<div class="show"><svg viewBox="0 0 440 30" preserveAspectRatio="xMinYMid meet" aria-hidden="true"><path d="M12 15h416" stroke="#2f5145" stroke-width="8" stroke-linecap="round"/><path d="M12 15h270" stroke="#7fd1ae" stroke-width="8" stroke-linecap="round"/><circle cx="12" cy="15" r="9" fill="#0f2b23" stroke="#7fd1ae" stroke-width="5"/><circle cx="428" cy="15" r="9" fill="#0f2b23" stroke="#2f5145" stroke-width="5"/><g class="trip"><circle cx="282" cy="15" r="14" fill="#ff8a45"/></g></svg><p>{{ __('auth.promise') }}</p>@if (config('mailportage.operator_name'))<span class="by">{{ __('auth.offered_by', ['name' => config('mailportage.operator_name')]) }}</span>@endif</div>
<div class="form"><div class="in">@include('layouts.messages')@yield('door')</div></div>
</main>
@else
<main>
@yield('lane')
<div class="wrap page">@include('layouts.messages')@yield('content')</div>
</main>
@endif
</body>
</html>
