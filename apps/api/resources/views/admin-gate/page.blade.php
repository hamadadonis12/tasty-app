{{--
    The admin console's "not allowed" page and the "Request access" steps
    (docs/ops/admin-vpn.md). Served by the API through Caddy on the admin
    console's address, to people the console itself does not let in. No
    scripts: forms only, posting to /_access/* on the same address.
--}}
<!DOCTYPE html>
<html lang="{{ $locale }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ __('TastyLife admin console') }}</title>
    <style>
        body { margin: 0; font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; background: #f6f5f2; color: #141414; }
        main { max-width: 32rem; margin: 10vh auto; padding: 2rem; background: #fff; border: 1px solid rgba(0,0,0,.1); border-radius: 1rem; }
        h1 { font-size: 1.25rem; margin: 0 0 .75rem; }
        p { line-height: 1.5; margin: .5rem 0; }
        .muted { color: rgba(0,0,0,.65); font-size: .9rem; }
        code { background: #f1efe9; padding: .1rem .35rem; border-radius: .3rem; }
        label { display: block; margin-top: 1rem; font-size: .9rem; }
        input[type=email] { display: block; width: 100%; box-sizing: border-box; margin-top: .3rem; padding: .55rem .7rem; border: 1px solid rgba(0,0,0,.2); border-radius: .7rem; font-size: 1rem; }
        button { margin-top: 1rem; padding: .6rem 1rem; border: 0; border-radius: .7rem; background: #141414; color: #fff; font-weight: 600; font-size: .95rem; cursor: pointer; }
        .error { margin-top: .75rem; padding: .5rem .75rem; border-radius: .6rem; background: #fdecec; color: #8a1c1c; }
        .ok { margin-top: .75rem; padding: .5rem .75rem; border-radius: .6rem; background: #eaf6ee; color: #145a2c; }
    </style>
</head>
<body>
<main>
    <p class="muted">{{ __('TastyLife admin console') }}</p>

    @switch($state)
        @case('blocked')
            <h1>{{ __('This address isn’t allowed') }}</h1>
            <p>{{ __('The admin console can only be used from approved networks, such as the office or the admin VPN.') }}</p>
            <p class="muted">{{ __('Your network address:') }} <code>{{ $address }}</code></p>
            <p>{{ __('If you are an administrator, connect to the admin VPN, or ask for access from this address:') }}</p>
            <form method="post" action="/_access/request">
                <label>{{ __('Your administrator email') }}
                    <input type="email" name="email" required autocomplete="email" maxlength="190">
                </label>
                @if ($error)
                    <p class="error" role="alert">{{ $error }}</p>
                @endif
                <button type="submit">{{ __('Request access') }}</button>
            </form>
            <p class="muted">{{ __('We email you a link to confirm it is you; then an administrator decides.') }}</p>
            @break

        @case('sent')
            <h1>{{ __('Check your email') }}</h1>
            <p class="ok" role="status">{{ __('If that address belongs to an administrator, we have emailed a link to it.') }}</p>
            <p>{{ __('Open the link on this computer or phone, on this network, within :minutes minutes. An administrator then decides, and you are told by email.', ['minutes' => $minutes]) }}</p>
            @break

        @case('confirm')
            <h1>{{ __('Confirm your request') }}</h1>
            <p>{{ __('Ask the administrators to let you use the admin console from this address:') }} <code>{{ $address }}</code></p>
            <form method="post" action="/_access/confirm">
                <input type="hidden" name="token" value="{{ $token }}">
                <button type="submit">{{ __('Confirm and send') }}</button>
            </form>
            @break

        @case('confirmed')
            <h1>{{ __('Your request has been sent') }}</h1>
            <p class="ok" role="status">{{ __('The administrators who decide have been told. You will get an email when one of them has approved or denied it.') }}</p>
            @break

        @case('invalid')
            <h1>{{ __('This link no longer works') }}</h1>
            <p>{{ __('This link has expired or has already been used. Ask again from the page that said your address is not allowed.') }}</p>
            @break

        @case('limited')
            <h1>{{ __('Too many requests') }}</h1>
            <p>{{ __('Too many requests from this address. Wait a few minutes and try again.') }}</p>
            @break

        @default
            <h1>{{ __('Not confirmed') }}</h1>
            <p class="error" role="alert">{{ $error }}</p>
    @endswitch
</main>
</body>
</html>
