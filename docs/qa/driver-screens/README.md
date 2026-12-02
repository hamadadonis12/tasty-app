# Driver app — screens

Two sets, captured differently, because the machine could do one honestly and
not the other.

## Device captures

Real screenshots from the iPhone 17 Pro Simulator, running the Driver app
against the local PostgreSQL-backed API with the seeded demo data. Everything
visible came from the backend over HTTP.

| File | What it shows |
|---|---|
| `01-login.png` | Sign-in |
| `02-online-idle.png` | Online, waiting, location fresh |
| `03-new-offer.png` | A live offer — server countdown, area not address |
| `04-assigned.png` | Accepted |
| `05-at-restaurant.png` | At the restaurant |
| `06-to-customer.png` | Carrying the order — the address is now released |
| `07-arrived.png` | At the customer, code entry offered |
| `08-delivered-idle.png` | Back to idle after a completed delivery |

The sequence was driven by changing the backend and letting the app follow,
because the simulator cannot be driven by tap — `simctl` has no tap command.
That is also why there is no device capture of the handover sheet or the
earnings screen: both are behind a tap, and reaching them would have meant
faking an input the platform does not offer.

## Rendered screens

`rendered/` holds every screen drawn by the widget tests, including the ones a
tap would have been needed to reach, and the large-text case. They are real
renderings of the real widgets, produced by
`flutter test test/driver_screens_test.dart --update-goldens`.

**Text is not drawn in these.** Flutter's test renderer has no fonts loaded and
the app's typefaces are fetched at runtime, so text shows as filled blocks.
They are useful for layout, spacing and composition, and they are not a
substitute for the device captures above. `16-offer-320-at-2x.png` is the
combination most likely to break: the smallest phone at the largest text size.

## What none of these prove

Keyboard behaviour, the system back gesture, and anything requiring a real tap
have not been exercised on a device. They need a person with the app in their
hand.
