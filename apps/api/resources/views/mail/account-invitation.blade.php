{{-- Plain text, so nothing is HTML-escaped: {{ }} turned the link's & into &amp; and broke it. --}}
{!! __('Hello :name,', ['name' => $user->name]) !!}

@if ($invitedBy)
{!! __(':who has created a TastyLife account for you.', ['who' => $invitedBy]) !!}
@else
{!! __('A TastyLife account has been created for you.') !!}
@endif

{!! __('Choose your password here to sign in for the first time:') !!}

{!! $link !!}

{!! __('This link works once and expires in three days. If it has expired, use "Forgot password" on the sign-in page.') !!}

{!! __('If you were not expecting this, you can ignore this email.') !!}

TastyLife
