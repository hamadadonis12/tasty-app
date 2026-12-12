{{-- Plain text, so nothing is HTML-escaped. --}}
{!! __('Hello :name,', ['name' => $name]) !!}

@foreach ($lines as $line)
{!! __($line, $replace) !!}

@endforeach
{!! __('Open the Compliance page of the TastyLife restaurant portal to see the details.') !!}

TastyLife
