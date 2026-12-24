@props(['transfer'])
@can('manage')
@php($service = app(\App\Services\Destination::class)) @php($n = \App\Services\Destination::canCreate($transfer) ? $service->waitingPasswords($transfer) : 0)
<div id="passwords" data-live>
@if ($n)
<section class="once">
<h2>{{ trans_choice('destination.take_title', $n, ['count' => $n]) }}</h2>
<p>{{ __('destination.take_once') }}</p><p>{{ __('destination.take_later') }}</p>
<form class="stack m" method="post" action="/migrations/{{ $transfer->id }}/destination/passwords.csv">@csrf
<label class="field code">{{ __('auth.code') }}<input type="text" name="code" required autocomplete="one-time-code" inputmode="numeric" maxlength="40"></label>
<div class="do"><button type="submit" class="btn p">{{ __('destination.take') }}</button><span class="soft small">{{ __('destination.take_until', ['when' => Format::when($service->passwordsExpire($transfer))]) }}</span></div>
</form>
</section>
@endif
</div>
@endcan
