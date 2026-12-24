{!! $body !!}
@if ($details)

@foreach ($details as $line)
- {!! $line !!}
@endforeach
@endif

{!! $link !!}

{!! __('alerts.footer', ['link' => $settings]) !!}
