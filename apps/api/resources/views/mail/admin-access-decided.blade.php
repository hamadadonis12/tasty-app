{{-- Plain text, so nothing is HTML-escaped. --}}
{!! __('Hello :name,', ['name' => $name]) !!}

@if ($approved)
@if ($until)
{!! __('Your request was approved: you can use the admin console from :address until :until (UTC).', ['address' => $address, 'until' => $until]) !!}
@else
{!! __('Your request was approved: you can use the admin console from :address.', ['address' => $address]) !!}
@endif
@else
{!! __('Your request to use the admin console from :address was denied.', ['address' => $address]) !!}
@if ($reason)

{!! __('Reason: :reason', ['reason' => $reason]) !!}
@endif
@endif

TastyLife
