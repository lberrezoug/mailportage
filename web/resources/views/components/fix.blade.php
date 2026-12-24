@props(['overview', 'mailbox', 'stay' => false])
@can('manage')
@php
$transfer = $overview->transfer;
$side = Reasons::passwordSide($mailbox->reason);
$missing = $overview->missing($mailbox);
$stay = $stay || $mailbox->reason === 'dest_box_password_rules'; // to be created again, not tested
// Ask only for what is missing or refused; both when the address has changed.
$sides = array_unique(array_merge($missing, $side !== null && $transfer->{$side.'_profile'} !== 'microsoft' ? [$side] : []));
if ($mailbox->reason === 'passwords_outdated') { $sides = array_filter(['source', 'dest'], fn ($s) => $transfer->{$s.'_profile'} !== 'microsoft'); }
@endphp
@if ($mailbox->presence === 'absent' && $mailbox->reason !== 'dest_box_password_rules' && ($mailbox->state === 'draft' || str_starts_with((string) $mailbox->reason, 'dest_box_') || str_starts_with((string) $mailbox->reason, 'admin_')))
<div class="do"><a class="btn p" href="/migrations/{{ $transfer->id }}/accounts#destination">{{ __('destination.go_create') }}</a></div>
@elseif ($sides !== [])
<form class="stack m" method="post" action="/migrations/{{ $transfer->id }}/accounts/{{ $mailbox->id }}/passwords">@csrf @if ($stay)<input type="hidden" name="stay" value="1">@endif
@foreach ($sides as $one)<label class="field">{{ __("migrations.new_{$one}_password") }}<input type="password" name="{{ $one }}_password" autocomplete="new-password"></label>@endforeach
<div class="do"><button type="submit" class="btn p">{{ __($stay ? 'destination.save' : ($transfer->state === 'approved' && $mailbox->state !== 'draft' ? 'migrations.save_and_restart' : 'migrations.save_and_test')) }}</button></div></form>
@else
<form method="post" action="/migrations/{{ $transfer->id }}/accounts/{{ $mailbox->id }}/restart">@csrf<div class="do"><button type="submit" class="btn">{{ __($mailbox->state === 'draft' ? 'migrations.test_one' : 'migrations.try_again') }}</button></div></form>
@endif
@endcan
