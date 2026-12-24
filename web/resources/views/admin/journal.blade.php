@extends('layouts.page', ['title' => __('admin.journal')])
@section('content')
<div class="row s"><h1>{{ __('admin.journal') }}</h1><form class="find" method="get"><input type="search" name="q" value="{{ $q }}" placeholder="{{ __('admin.find_entry') }}" aria-label="{{ __('admin.find_entry') }}"></form></div>
<p class="soft">{{ __('admin.journal_help') }}</p>
<x-journal :entries="$entries" customers/>
@if ($next)<div class="do"><a class="btn" href="?before={{ $next }}&amp;q={{ urlencode($q) }}">{{ __('admin.older') }}</a></div>@endif
@endsection
