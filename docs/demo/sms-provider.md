# SMS provider

Customer sign-in and registration both depend on a one-time code arriving by
SMS. That code is the only thing between a phone number and an account, so how
this is configured matters more than most settings.

## Current status

**No provider is configured, and no real SMS has ever been sent from this
system.** Nothing here should be described as SMS-verified until a code arrives
on a physical handset.

| Environment | Sender | Behaviour |
|---|---|---|
| Any, with `SMS_DRIVER=africastalking` and credentials | `AfricasTalkingSmsSender` | Sends for real. Reports delivery only when Africa's Talking accepts the message (status 100–102); otherwise throws so the queued job retries. |
| `local`, `testing` | `LoggingSmsSender` | Records that a message *would* have been sent. Reports `delivered: false`, `simulated: true`. |
| Anything else | `UnconfiguredSmsSender` | **Throws.** `PROVIDER_NOT_CONFIGURED`, and no code is stored. |

The Africa's Talking adapter is written and tested against a faked API
(`tests/Feature/Customers/AfricasTalkingSmsTest.php`). It has not yet sent a
message to a real handset, because no account credentials exist for this
project. `AFRICASTALKING_SANDBOX=true` points it at the sandbox, which delivers
only to Africa's Talking's simulator — a good first check once an account
exists.

The choice is made by environment in `AppServiceProvider`, not by a
configuration flag. A flag is exactly the kind of thing that gets copied
between environments by accident, and the consequence here would be a
production deployment handing out codes nobody receives — or returning them in
API responses.

Production **fails closed**: a deployment with no provider cannot authenticate
anyone at all. That is loud and recoverable. Failing open would mean
authenticating the wrong people, which is neither.

## Configuring a real provider

Put the values in `apps/api/.env`. That file is gitignored and must never be
committed; `.env.example` carries the names with empty values.

```dotenv
# Which adapter to use. Absent or "log" keeps the simulated sender, which is
# only reachable in local and testing.
SMS_DRIVER=

# Shared by every adapter.
SMS_FROM=
SMS_API_KEY=
SMS_API_SECRET=

# Twilio
TWILIO_ACCOUNT_SID=
TWILIO_AUTH_TOKEN=
TWILIO_FROM_NUMBER=

# Africa's Talking — the usual choice for DR Congo (SMS_DRIVER=africastalking)
AFRICASTALKING_USERNAME=
AFRICASTALKING_API_KEY=
AFRICASTALKING_SENDER_ID=
AFRICASTALKING_SANDBOX=false
```

To add an adapter:

1. Implement `App\Domain\Providers\SmsSender`.
2. Return `delivered: true, simulated: false` **only** when the provider
   confirms it accepted the message. A queued-for-later response is not
   delivery, and reporting it as such puts a customer in front of a phone that
   never buzzes.
3. Register it in `AppServiceProvider` as a third branch on `SMS_DRIVER`,
   leaving the environment guard intact.
4. Never log the message body. It contains the code.

## What the provider must never do

- **Log the code, the message body, or a whole phone number.** The simulated
  sender records only the last four digits — enough to match a support call to
  a record, not enough to be a phone book.
- **Return the code in an API response**, except under the local-only demo
  affordance, which is gated on the environment before the config flag.
- **Claim delivery it cannot confirm.**

## Verifying it for real

Real SMS is verified when, and only when:

1. Credentials are in `apps/api/.env`.
2. An adapter is registered.
3. A code is requested for a real number on a real handset.
4. It arrives, and signing in with it works.

Until all four have happened, the status is **unverified**, and this document
is the record of that.
