# API translations

The API answers in the language the client asks for in `Accept-Language`:
`fr`, `en`, `ln` (Lingala) or `kg` (Kikongo). With no header, or another
language, it answers in French.

## The language rule

**Each request is answered in the language it asks for. The API keeps no
language setting for a person.** The apps follow the phone's language (or the
one chosen in the app) and say so on every request; the portals follow the
browser.

**One exception: push notifications** (tracker N-10). A push answers no
request, so there is nothing to ask. Each phone's device record
(`device_tokens.locale`) holds the language that phone's app last asked in,
and every notification is rendered once per phone in that language - two
phones on one account can get it in two languages. It is not a preference
the person sets: it is set when the phone registers and kept in step by
every signed-in app request that names one of our languages
(`RememberPhoneLanguage`). A phone that never named one stays in French.
Nothing else may read it as "the person's language" - an SMS or email goes
out in the language of the request that caused it.

Keys are the English sentences themselves, as they appear in the code inside
`__()` or `trans_choice()`. English therefore needs no file.

| File | Coverage | Status |
| --- | --- | --- |
| `fr.json` | Every key | Complete. `TranslationCoverageTest` fails if a key is added to the code without a French translation |
| `fr/validation.php` | Every validation rule the API uses | Complete |
| `ln.json` | The strings customers and drivers see most: codes, cart, order and delivery stages, SMS | **Draft — needs review by a native Lingala speaker** |
| `kg.json` | Order stages, codes, cart, SMS | **Draft — needs review by a native Kikongo speaker** |

For Lingala and Kikongo, a key with no entry falls back to **French**, not
English: someone in Kinshasa reading Lingala reads French, and English would
be the wrong default. Validation messages fall back to French the same way.

The Lingala and Kikongo entries were drafted without a native speaker. They
should be checked — and the rest of the keys translated — before any customer
is shown them. Until then, a client can simply not offer those two languages;
the API will answer in French.
