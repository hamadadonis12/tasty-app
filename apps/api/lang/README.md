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

## Text in the database

**The database never holds a sentence the system wrote, and never holds a
language.** What it holds depends on who wrote the text (audit NF-054,
NF-063):

| Who wrote it | Examples | Stored | Shown |
| --- | --- | --- | --- |
| The system | a cancellation reason, a stage change, a failed delivery, a lock | a code: `no_driver_accepted`, `delivery_failed_wrong_address`, `CancellationReason`, `DeliveryStage` | worded when shown, in the language of the request: `App\Support\SystemText::render()` for stored reasons, the enum's own `label()` / `message()` for the rest. All go through `__()` |
| A restaurant | restaurant name and description, branch names and addresses, menu categories, dish names and descriptions, modifiers, combos, promotion titles | once, exactly as typed, in whatever language the restaurant wrote it | as written, to every reader, whatever their `Accept-Language`. The API does not translate it and does not ask for a second language |
| A person writing a note or a reason | an owner's cancellation note, an administrator's decision reason, a driver's note at the door, a customer's delivery instructions | as typed | as typed. `SystemText::render()` returns anything that is not one of its codes untouched, so a typed reason and a code can share a column |
| An administrator, for everyone | cuisines, tags, loyalty tier names, help articles | twice, in `*_en` and `*_fr` columns (`name_en` / `name_fr`, `title_en` / `title_fr`) | chosen when shown by `App\Support\Localized::pick()`: French, Lingala and Kikongo readers get the French column (English when it was left empty), everyone else the English one |

Two consequences:

- An order line copies the dish's name when the order is placed
  (`order_items.name`), so a receipt shows what was ordered even after the
  menu changes. It is still the restaurant's text: never translated.
- An answer that is cached and holds worded text is cached per language
  (`CatalogueCache` keys on the request's language), so one reader's language
  is never served to the next.

## Translation files

Keys are the English sentences themselves, as they appear in the code inside
`__()` or `trans_choice()`. English therefore needs no file.

| File | Coverage | Status |
| --- | --- | --- |
| `fr.json` | Every key | Complete. `TranslationCoverageTest` fails if a key is added to the code without a French translation |
| `fr/validation.php` | Every validation rule the API uses, and French field names | Complete |
| `ln/validation.php`, `kg/validation.php` | Every rule, as French for now (tracker G-49) | No Lingala or Kikongo wording yet: each file takes the French one and lays any reviewed wording over it |
| `ln.json` | The strings customers and drivers see most: codes, cart, order and delivery stages, SMS | **Draft — needs review by a native Lingala speaker** |
| `kg.json` | Order stages, codes, cart, SMS | **Draft — needs review by a native Kikongo speaker** |

For Lingala and Kikongo, a key with no entry falls back to **French**, not
English: someone in Kinshasa reading Lingala reads French, and English would
be the wrong default. Validation messages are French for them too, written
into `ln/validation.php` and `kg/validation.php` rather than left to the
translator's fallback, so it holds outside a request as well.

### Why validation messages stay in PHP files (tracker G-49)

The rest of the text is in the JSON files, keyed by the English sentence.
Validation messages are not, on purpose: Laravel's validator reads the field
names (`validation.attributes`) and per-field messages (`validation.custom`)
as arrays, which only a `lang/<locale>/validation.php` file can hold - a JSON
file holds sentences, not arrays. The rule messages alone could be JSON keys
(`"validation.required"`), but that would split one thing across two files
for no gain. So each language has one `validation.php`, with the rules and
the field names together.

The Lingala and Kikongo entries were drafted without a native speaker. They
should be checked — and the rest of the keys translated — before any customer
is shown them. Until then, a client can simply not offer those two languages;
the API will answer in French.
