@props(['overview', 'mailbox', 'code', 'link' => false, 'stay' => false])
@php($transfer = $overview->transfer) @php($why = Reasons::explain($transfer, $code))
<li><details id="p-{{ $mailbox->id }}"><summary><strong>{{ $mailbox->dest_user }}</strong><span class="state fail">{{ $why['title'] }}</span></summary>
<div class="open"><p>{{ $why['action'] }}</p><x-fix :overview="$overview" :mailbox="$mailbox" :stay="$stay"/>
@if ($link)<p class="small"><a href="/migrations/{{ $transfer->id }}/accounts/{{ $mailbox->id }}">{{ __('migrations.see_account') }}</a></p>@endif</div></details></li>
