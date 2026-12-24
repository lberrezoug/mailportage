@props(['entries', 'customers' => false])
<ul class="list">
@forelse ($entries as $e)
<li class="acc log-line"><strong>{{ $e->label }}@if ($e->migration)<br><span class="soft small">{{ $e->migration }}</span>@endif</strong>
<span class="soft small break bar1">{{ $e->more }}</span>
<span class="count soft small">{{ Format::when($e->at) }}</span>
<span class="what soft small break">{{ $e->actor }}@if ($customers && $e->customer), <a href="/admin/customers/{{ $e->tenant_id }}">{{ $e->customer }}</a>@endif</span></li>
@empty
<li class="acc"><span class="soft">{{ __('admin.no_entry') }}</span></li>
@endforelse
</ul>
