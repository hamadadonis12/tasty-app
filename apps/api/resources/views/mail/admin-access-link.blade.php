{{-- Plain text, so nothing is HTML-escaped: {{ }} would turn the link's & into &amp;. --}}
{!! __('Hello :name,', ['name' => $name]) !!}

{!! __('Someone asked to use the TastyLife admin console with your account from the network address :address.', ['address' => $address]) !!}

{!! __('If it was you, open this link on the same computer or phone, on the same network, within :minutes minutes:', ['minutes' => $minutes]) !!}

{!! $link !!}

{!! __('Then the administrators who decide are told, and you get an email when they have.') !!}

{!! __('If it was not you, ignore this email: nothing changes. Tell your administrator, as someone knows your account\'s email address.') !!}

TastyLife
