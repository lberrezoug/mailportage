@extends('layouts.page', ['title' => __('admin.customers')])
@section('content')
<div class="row s"><h1>{{ __('admin.customers') }}</h1><form class="find" method="get"><input type="search" name="q" value="{{ $q }}" placeholder="{{ __('admin.find_customer') }}" aria-label="{{ __('admin.find_customer') }}"></form></div>
<ul class="list">
@forelse ($customers as $c)
<li class="acc"><a href="/admin/customers/{{ $c->id }}">{{ $c->name }}</a>
<span class="what"><span class="state {{ $c->status === 'suspended' ? 'fail' : ($c->running ? 'run' : 'ok') }}">{{ $c->status === 'suspended' ? __('admin.suspended') : ($c->running ? trans_choice('admin.running', $c->running, ['count' => $c->running]) : __('admin.active_state')) }}</span></span>
<span class="count">{{ $c->mailboxes }} / {{ $c->max_mailboxes }}</span>
<span class="soft small bar1">{{ trans_choice('admin.migrations_count', $c->migrations, ['count' => $c->migrations]) }}</span></li>
@empty
<li class="acc"><span class="soft">{{ __($q === '' ? 'admin.no_customer' : 'admin.none_found') }}</span></li>
@endforelse
</ul>
<form class="panel stack m" method="post" action="/admin/customers">@csrf
<div class="stack"><h2>{{ __('admin.new_customer') }}</h2><p class="soft small">{{ __('admin.new_help') }}</p></div>
<div class="grid">
<label class="field">{{ __('admin.organisation') }}<input type="text" name="organisation" value="{{ old('organisation') }}" maxlength="200" required></label>
<label class="field">{{ __('admin.manager_name') }}<input type="text" name="name" value="{{ old('name') }}" maxlength="200" required></label>
<label class="field">{{ __('auth.email') }}<input type="email" name="email" value="{{ old('email') }}" required></label>
</div>
<div class="do"><button type="submit" class="btn p">{{ __('admin.create') }}</button></div></form>
@endsection
