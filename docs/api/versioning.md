# API versions and deprecation

The API lives under `/api/v1`. This page is the promise made to every client
of it — the customer and driver apps, the portals, and anyone integrating
later.

## What can change in v1 without notice

Additions that an existing client can ignore:

- new endpoints;
- new optional request fields;
- new fields in a response;
- new values in a field documented as open-ended (an `error.code` the client
  does not know must be treated as a general failure — every client already
  does this);
- clearer error messages. Clients act on `error.code`, never on the text.

## What needs notice

Anything that could break a client that is working today:

- removing an endpoint, a field or an accepted value;
- renaming any of them, or changing a type;
- making an optional field required;
- changing what an `error.code` means.

These are made only after a deprecation period:

| Client | Notice before removal |
|---|---|
| Portals (we deploy them) | 30 days |
| Customer and driver apps | 180 days, and not before the minimum version on the console's "App settings" page has been raised past every version that uses it |
| Outside integrations | 180 days |

## How a deprecation is announced

1. The route gets `->middleware('deprecated:<deprecated-on>,<removed-on>')`,
   which adds `Deprecation` (RFC 9745) and `Sunset` (RFC 8594) headers and a
   `Link` to this page to every response.
2. An entry goes in [the changelog](changelog.md) with the date, what is
   going, and what to use instead.
3. The OpenAPI document (`apps/api/api.json`) marks it deprecated.

Nothing is removed before its Sunset date.

## v2

A `/api/v2` is opened only for a change that cannot be made additively. v1
then keeps working for at least 12 months, and both are served side by side.

## Forcing an app update

`GET /api/v1/app/version?app=customer&version=1.4.0` answers with
`update_required` and `update_available`. The limits are the ones on the
admin console's "App settings" page — the same values `GET /system/config`
serves (defaults in `config/client_config.php`). An app may add
`&platform=android|ios`; without it the lower of the two systems' limits
applies, so raising one system's minimum never stops phones on the other.
Below a minimum that is not forced, `update_required` stays false and
`update_available` is true. Raising `minimum` is how a version that must stop
being used is retired — after the replacement is live in the stores.
