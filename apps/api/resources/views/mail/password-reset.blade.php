{{-- Plain text, so nothing is HTML-escaped: {{ }} turned the link's & into &amp; and broke it. --}}
{!! __('Hello :name,', ['name' => $user->name]) !!}

{!! __('Someone asked to reset the password for your TastyLife account. If it was you, choose a new password here:') !!}

{!! $link !!}

{!! __('This link works once and expires in one hour. Every device signed in to your account will be signed out.') !!}

{!! __('If you did not ask for this, ignore this email. Your password has not changed.') !!}

TastyLife
