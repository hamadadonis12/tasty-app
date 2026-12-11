{{-- Plain text, so nothing is HTML-escaped. --}}
{!! __('Hello :name,', ['name' => $name]) !!}

{!! __(':requester (:email) asks to use the admin console from the network address :address. They confirmed it from their email.', ['requester' => $requester, 'email' => $requesterEmail, 'address' => $address]) !!}

{!! __('Approve it for 24 hours, 7 days or permanently, or deny it, in the admin console:') !!}

{!! $link !!}

{!! __('If you were not expecting this, check with :requester before approving.', ['requester' => $requester]) !!}

TastyLife
