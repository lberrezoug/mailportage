@extends('layouts.page', ['title' => __('migrations.new')])
@section('content')
@php($known = implode(',', array_keys(array_filter(config('providers'), fn ($p) => $p['host'] !== null))))
<x-steps :at="1"/>
<h1>{{ __('migrations.new') }}</h1>
<form class="stack l" method="post" action="/migrations">
@csrf
<label class="field">{{ __('migrations.name') }}<input type="text" name="name" value="{{ old('name') }}" maxlength="200" required placeholder="{{ __('migrations.name_example') }}"></label>
<div class="pair">
@foreach (['source', 'dest'] as $side)
@if ($side === 'dest')<span class="link" aria-hidden="true"></span>@endif
<fieldset>
<h2>{{ __('migrations.'.($side === 'source' ? 'source' : 'destination')) }}</h2>
<label class="field">{{ __('migrations.platform') }}<select name="{{ $side }}_profile" data-known="{{ $known }}" data-server="{{ $side }}-server">
@foreach (config('providers') as $id => $p)<option value="{{ $id }}" @selected(old($side.'_profile', $side === 'source' ? 'google' : 'imap') === $id)>{{ $id === 'imap' ? __('migrations.other_imap') : $p['name'] }}</option>@endforeach
</select></label>
<div class="stack m" id="{{ $side }}-server">
<label class="field">{{ __('migrations.server') }}<input type="text" name="{{ $side }}_host" value="{{ old($side.'_host') }}" placeholder="mail.example.com" autocapitalize="none" autocorrect="off" spellcheck="false" inputmode="url"></label>
<label class="field">{{ __('migrations.connection') }}<select name="{{ $side }}_port"><option value="993">{{ __('migrations.port_993') }}</option><option value="143" @selected(old($side.'_port') === '143')>{{ __('migrations.port_143') }}</option></select></label>
</div>
</fieldset>
@endforeach
</div>
<div class="two">
<section class="stack m">
<div class="stack"><h2>{{ __('migrations.what') }}</h2><p>{{ __('migrations.everything') }}</p></div>
<div>
<label class="check"><input type="checkbox" name="include_junk" value="1" @checked(old('include_junk'))><span>{{ __('migrations.include_junk') }}</span></label>
<label class="check"><input type="checkbox" name="include_bin" value="1" @checked(old('include_bin'))><span>{{ __('migrations.include_bin') }}</span></label>
<label class="check"><input type="checkbox" name="after_cutover" value="1" @checked(old('after_cutover'))><span>{{ __('migrations.after_cutover') }}<br><span class="soft small">{{ __('migrations.after_cutover_help') }}</span></span></label>
</div>
</section>
<section class="stack m">
<h2>{{ __('migrations.after_first') }}</h2>
<div>
<label class="check"><input type="radio" name="follow" value="0" @checked(! old('follow'))><span>{{ __('migrations.follow_no') }}<br><span class="soft small">{{ __('migrations.follow_no_help') }}</span></span></label>
<label class="check"><input type="radio" name="follow" value="1" @checked(old('follow'))><span>{{ __('migrations.follow_yes') }}<br><span class="soft small">{{ __('migrations.follow_yes_help') }}</span></span></label>
</div>
</section>
</div>
<label class="check panel"><input type="checkbox" name="attested" value="1" required><span><strong>{{ __('migrations.attest') }}</strong><br><span class="soft small">{{ __('migrations.attest_help') }}</span></span></label>
<div class="do"><button type="submit" class="btn p">{{ __('ui.continue') }}</button><a class="btn q" href="/migrations">{{ __('ui.back') }}</a></div>
</form>
@endsection
