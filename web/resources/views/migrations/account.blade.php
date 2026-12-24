@extends('layouts.page', ['title' => $mailbox->dest_user])
@php($p = $overview->progress($mailbox)) @php($last = $runs->first(fn ($r) => $r->kind === 'sync')) @php($g = $last?->progress ?? []) @php($report = $last?->report ?? [])
@php($busy = in_array($mailbox->state, ['running', 'checking', 'queued', 'paused_quota'], true))
@php($decode = fn (string $f): string => (string) mb_convert_encoding($f, 'UTF-8', 'UTF7-IMAP'))
@section('lane')
<section class="lane" id="lane" data-live><div class="wrap">
<a class="small" href="/migrations/{{ $transfer->id }}">{{ $transfer->name }}</a>
<div class="head"><div class="stack"><h1>{{ $mailbox->dest_user }}</h1>@if ($mailbox->source_user !== $mailbox->dest_user)<span class="soft break">{{ __('migrations.from', ['account' => $mailbox->source_user]) }}</span>@endif<x-state :mailbox="$mailbox"/></div>
@can('manage')<form class="do duo" method="post" action="/migrations/{{ $transfer->id }}/accounts/{{ $mailbox->id }}/{{ $busy ? 'stop' : 'restart' }}">@csrf<button type="submit" class="btn">{{ __($busy ? 'migrations.stop_account' : 'migrations.restart') }}</button></form>@endcan</div>
<x-way :transfer="$transfer" :percent="$p['percent'] ?? null" :live="$mailbox->state === 'running'"/>
<div class="head">
@if ($p !== null)<span class="big">{{ $p['percent'] }}<small>%</small></span>@else<p class="soft">{{ __('migrations.progress_unknown') }}</p>@endif
<dl class="facts">
@if ($p !== null)<div><dt>{{ __('migrations.messages_total', ['total' => Format::number($p['total'])]) }}</dt><dd>{{ Format::number($p['done']) }}</dd></div>@endif
<div><dt>{{ __('migrations.copied_volume') }}</dt><dd>{{ Format::bytes($g['copied_bytes'] ?? 0) }}</dd></div>
@if ($g['skipped'] ?? 0)<div><dt>{{ __('migrations.skipped') }}</dt><dd>{{ Format::number($g['skipped']) }}</dd></div>@endif
@if ($g['errors'] ?? 0)<div><dt>{{ __('migrations.errors') }}</dt><dd>{{ Format::number($g['errors']) }}</dd></div>@endif
</dl></div>
</div></section>
@endsection
@section('content')
<div id="figures" class="stack l" data-live>
@if ($mailbox->state === 'failed')<ul class="fix"><li><div class="open"><span></span><h2>{{ Reasons::explain($transfer, $mailbox->reason)['title'] }}</h2><p>{{ Reasons::explain($transfer, $mailbox->reason)['action'] }}</p><x-fix :overview="$overview" :mailbox="$mailbox"/></div></li></ul>
@elseif ($mailbox->reason)<div class="note"><strong>{{ Reasons::explain($transfer, $mailbox->reason)['title'] }}.</strong> {{ Reasons::explain($transfer, $mailbox->reason)['action'] }}</div>@endif
@if (! empty($report['source_folders']))
<section class="stack m"><h2>{{ __('migrations.by_folder') }}</h2>
<ul class="list"><li class="acc fold headrow" aria-hidden="true"><span>{{ __('migrations.folder_name') }}</span><span class="count opt">{{ __('migrations.at_source') }}</span><span class="count opt">{{ __('migrations.volume') }}</span><span class="count">{{ __('migrations.copied_last') }}</span></li>
@foreach ($report['source_folders'] as $folder => $size)<li class="acc fold"><strong>{{ $decode((string) $folder) }}</strong><span class="count opt">{{ Format::number($size['messages']) }}</span><span class="count opt">{{ Format::bytes($size['bytes']) }}</span><span class="count">{{ Format::number($report['copied_in'][$folder] ?? 0) }}</span></li>@endforeach
</ul>
@if (! empty($report['plan']['skipped']))<p class="soft small">{{ __('migrations.not_copied') }} {{ implode(', ', array_map(fn ($s) => $decode($s['name']), $report['plan']['skipped'])) }}</p>@endif
</section>
@endif
@if (! empty($report['errors']))<section class="stack m"><h2>{{ __('migrations.error_details') }}</h2><div class="log">@foreach (array_slice($report['errors'], 0, 50) as $line){{ $line."\n" }}@endforeach</div></section>@endif
<section class="stack m"><h2>{{ __('migrations.history') }}</h2>
<ul class="list">
@foreach ($runs as $r)
<li class="acc hist"><span>{{ Format::when($r->started_at ?? $r->queued_at) }}</span><span class="kind soft">{{ __("migrations.kind_{$r->kind}") }}</span>
<span class="what">@if ($r->state !== 'done')<span class="state {{ $r->state === 'running' ? 'run' : '' }}">{{ __('migrations.state_'.($r->state === 'running' ? 'running' : 'queued')) }}@if ($r->not_before?->isFuture()), {{ Format::when($r->not_before) }}@endif</span>@else<span class="state {{ ['success' => 'ok', 'warnings' => 'warn', 'failed' => 'fail', 'paused_quota' => 'pause'][$r->status] ?? '' }}">{{ $r->reason ? Reasons::explain($transfer, $r->reason)['title'] : __("migrations.state_{$r->status}") }}</span>@endif</span>
<span class="count">{{ $r->kind === 'sync' ? Format::number($r->progress['copied'] ?? 0) : '' }}</span></li>
@endforeach
</ul>
@if ($log)<p><a href="/runs/{{ $log }}/log">{{ __('migrations.log') }}</a> <span class="soft small">{{ __('migrations.log_help') }}</span></p>@endif
</section>
</div>
@if ($mailbox->state !== 'failed')@can('manage')
<details class="more"><summary>{{ __('migrations.change_password') }}</summary>
<form class="stack m" method="post" action="/migrations/{{ $transfer->id }}/accounts/{{ $mailbox->id }}/passwords">
@csrf
<p class="soft">{{ __('migrations.change_password_help') }}</p>
<div class="grid">@foreach (['source', 'dest'] as $one)@if ($transfer->{$one.'_profile'} !== 'microsoft')<label class="field">{{ __("migrations.new_{$one}_password") }}<input type="password" name="{{ $one }}_password" autocomplete="new-password"></label>@endif @endforeach</div>
<div class="do"><button type="submit" class="btn p">{{ __('migrations.save_and_restart') }}</button></div>
</form></details>
@endcan @endif
@endsection
