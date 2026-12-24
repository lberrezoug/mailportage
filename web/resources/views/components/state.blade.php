@props(['mailbox'])
@php($class = ['running' => 'run', 'checking' => 'run', 'success' => 'ok', 'ready' => 'ok', 'warnings' => 'warn', 'paused_quota' => 'pause', 'failed' => 'fail'][$mailbox->state] ?? '')
<span class="state {{ $class }}">{{ __($mailbox->state === 'draft' && $mailbox->presence === 'absent' ? 'destination.state_absent' : 'migrations.state_'.($mailbox->wanted ? 'waiting' : $mailbox->state)) }}</span>
