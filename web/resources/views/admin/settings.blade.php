@extends('layouts.page', ['title' => __('admin.settings')])
@php($hosts = implode("\n", json_decode($settings->hosts)))
@section('content')
<h1>{{ __('admin.settings') }}</h1>
<form class="stack l" method="post" action="/admin/settings">@csrf
<section class="stack m"><h2>{{ __('admin.identity') }}</h2>
<div class="grid"><label class="field">{{ __('admin.product_name') }}<input type="text" name="product_name" maxlength="60" value="{{ old('product_name', $settings->product_name) }}" placeholder="MailPortage"></label>
<label class="field">{{ __('admin.operator_name') }}<input type="text" name="operator_name" maxlength="60" value="{{ old('operator_name', $settings->operator_name) }}"></label></div></section>
<section class="stack m"><h2>{{ __('admin.destinations') }}</h2>
<div>
<label class="check"><input type="radio" name="destination_mode" value="any" @checked(old('destination_mode', $settings->destination_mode) === 'any')><span>{{ __('admin.mode_any') }}<br><span class="soft small">{{ __('admin.mode_any_help') }}</span></span></label>
<label class="check"><input type="radio" name="destination_mode" value="own" @checked(old('destination_mode', $settings->destination_mode) === 'own')><span>{{ __('admin.mode_own') }}<br><span class="soft small">{{ __('admin.mode_own_help') }}</span></span></label></div>
<label class="field">{{ __('admin.own_hosts') }}<textarea name="own_hosts" rows="3" spellcheck="false" autocapitalize="none">{{ old('own_hosts', $hosts) }}</textarea></label></section>
<section class="stack m"><h2>{{ __('admin.service_limits') }}</h2>
<div class="grid">
@foreach (['max_running' => [1, 200], 'max_per_host' => [1, 200], 'max_memory_mb' => [512, 1048576], 'tenant_memory_percent' => [10, 100], 'errors_before_hold' => [1, 1000]] as $name => [$min, $max])
<label class="field">{{ __("admin.set_$name") }}<input type="number" name="{{ $name }}" min="{{ $min }}" max="{{ $max }}" value="{{ old($name, $settings->$name) }}" required></label>
@endforeach
</div><p class="soft small">{{ __('admin.memory_help') }}</p>
<label class="field">{{ __('admin.host_limits') }}<textarea name="host_limits" rows="4" spellcheck="false" autocapitalize="none">{{ old('host_limits', implode("\n", array_map(fn ($l) => $l->host.' '.$l->max_running, $limits))) }}</textarea><span class="soft small hint">{{ __('admin.host_limits_help') }}</span></label></section>
<div class="do"><button type="submit" class="btn p">{{ __('admin.save') }}</button></div>
</form>
<section class="panel stack m"><div class="stack"><h2>{{ __('admin.emails') }}</h2><p class="soft">{{ __('admin.emails_help') }}</p></div>
<form method="post" action="/admin/settings/test-email">@csrf<div class="do"><button type="submit" class="btn">{{ __('admin.test_email') }}</button></div></form></section>
@endsection
