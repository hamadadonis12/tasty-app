# Data protection in the DRC: what the code does, and what the owner and the lawyer must do

TastyLife handles personal data of customers, drivers and restaurant owners in
the Democratic Republic of the Congo. The law that applies is the Digital Code
(Code du numérique, ordonnance-loi n° 23/010 of 13 March 2023), whose data
protection part asks, among other things, for consent that is free, specific
and informed, proof of that consent, a declaration to the data protection
authority before processing starts, authorisation for transfers abroad, and
people's rights to see, correct and delete their data.

This page says what the software already does (close-out A5 and A6) and,
above all, the steps only the owner and a Congolese lawyer can take. **Nothing
here is legal advice**: it is the engineering team's reading, for the lawyer
to confirm or correct. Where a step depends on texts or an authority not yet
in place, the lawyer says what applies on the day.

## 1. What the owner and the lawyer must do

Tick each one off with its date and reference number.

| # | Step | Who | Notes |
| --- | --- | --- | --- |
| 1 | **Declare the processing to the data protection authority** (Autorité de protection des données, APD), or to the body the lawyer names while the APD is being set up (ARPTIC has acted for the sector). One declaration per purpose, or one covering them, as the authority accepts | Owner, with the lawyer | List below (section 3): purposes, data, who sees it, how long it is kept, where it is hosted. Keep the receipt; it may be asked for by app stores and partners |
| 2 | **Ask for authorisation to transfer data abroad** | Owner, with the lawyer | The servers, backups, email, SMS, push and crash-reporting providers are outside the DRC (section 4). Each is a transfer. The lawyer says whether one authorisation covers them and what contract terms each provider must sign |
| 3 | **Name a data protection officer (DPO)** and publish how to reach them | Owner | A person, not a mailbox nobody reads. Put their contact in the privacy policy (docs/store/privacy-policy.md), the apps' store listings and the restaurant contract |
| 4 | **Write the consent texts** for each purpose (section 2) in French, and Lingala where the app speaks it | Lawyer | Replace the plain wording now in the apps. When a text changes materially, raise that purpose's version in `App\Application\Privacy\Consents::VERSIONS`: people who agreed to the old text are asked again |
| 5 | **Write the restaurant contract** (commission, payout terms, data each side handles) and publish it in the console (Restaurant papers, Contracts) | Lawyer, then an administrator with the finance permission | No restaurant can go live until a contract is published and accepted |
| 6 | **Complete the privacy policy**: legal entity, address, RCCM and NIF, DPO contact, hosting country, transfers, retention periods (docs/ops/data-retention.md), how to exercise rights | Owner, lawyer | docs/store/privacy-policy.md is the draft |
| 7 | **Sign data processing terms** with every provider that receives personal data | Owner | Section 4 |
| 8 | **Decide the retention periods** for restaurant papers and consent records with the lawyer, if the defaults below do not fit Congolese tax and commercial rules | Lawyer | Set in `config/retention.php` through environment variables, no code change |
| 9 | **Agree how to answer a request** to see, correct or delete data, and a breach notification plan (who tells the authority and the people concerned, and how fast) | Owner, DPO | The customer can download and delete their own data in the app; drivers and owners ask support |

## 2. Consent: what the software records

Every person's choices are kept in the `consents` table, one row per change,
never edited:

- **who**: the login, and as what (customer, driver, restaurant owner);
- **what**: the purpose - `marketing_push`, `marketing_sms`,
  `marketing_email`, `analytics`, `location_background`, `personalised_ads`;
- **which wording**: the version of the text they saw;
- **the answer**: given or withdrawn, and when;
- **where**: the settings screen, the first-launch question, the question
  after the first order, the restaurant portal, or support.

Rules the code follows:

- Nothing is assumed: with no answer on record, the answer is no.
- Each purpose is asked on its own; refusing one never blocks the app.
- Saying no is as easy as saying yes: same size buttons, the same switch.
- Customers are asked about analytics on the first launch, and about offers
  by notification after their **first delivered order**, never at sign-up.
- The history goes with the customer's data download (`GET
  /customer/account/export`, `consents`), and is erased when the account is
  deleted, plus a daily sweep of any account marked deleted
  (`privacy:sweep-consents`).
- Customers, drivers and owners each have their own screen or endpoint:
  `GET` / `PUT /customer|driver|owner/privacy/consents`.

Order updates (your order is on its way) are part of the service, not
marketing, and stay a separate notification setting.

### Campaigns (for the marketing worker, closeout/admin-advanced)

Before a campaign is sent, and again before a held-back message goes, its
audience must keep only people who agree to the channel used. One filter, in
`App\Application\Notifications\CampaignAudience` (Reporting's
`CampaignRecipients`), on top of the existing `customers.notify_offers` check:

```php
use App\Application\Privacy\Consents;

// A query of customers (or users) - push campaign:
Consents::whereAllowed($query, 'marketing_push', 'customers.user_id');

// A list of login ids already picked:
$userIds = Consents::filter($userIds, 'marketing_sms');

// One person:
Consents::allows($userId, 'marketing_email');

// Or as a subquery, from the model's scope:
$query->whereIn('customers.user_id', Consent::query()->allowing('marketing_push')->select('user_id'));
```

Use `marketing_push` for app notifications, `marketing_sms` for texts and
`marketing_email` for email. The Privacy module is part of the Platform: every
module may call it (docs/architecture/service-boundaries.md).

`analytics` gates product analytics in the apps (close-out B3): the customer
app's `ConsentPrompts.analyticsAllowed()` answers on the phone, even before
sign-in. `personalised_ads` must be checked before ranking offers or
restaurants on a person's order history.

## 3. What to declare (draft for the lawyer)

| Purpose | People | Data | Seen by | Kept |
| --- | --- | --- | --- | --- |
| Taking and delivering orders | Customers, drivers, restaurants | Name, phone, delivery address and position, order, payment status | The restaurant (order), the driver (name, address, phone through in-app calls), support | docs/ops/data-retention.md |
| Paying drivers and restaurants | Drivers, restaurant owners | Mobile money number or bank account (encrypted), statements | Finance administrators; every look at a full number is audited | While the account exists |
| Checking drivers and restaurants (KYC) | Drivers, restaurant owners | Identity documents, RCCM, Id.Nat, NIF, health permit (files encrypted) | Administrators allowed to decide; every opening audited | Deleted on schedule after the decision (data-retention.md) |
| Contracts and terms | Drivers, restaurant owners | Version accepted, when, from which address | Administrators | While the account exists |
| Marketing (only with consent) | Customers, drivers, owners | Name, phone, email, order history (for offers chosen for them) | Marketing administrators | Until consent is withdrawn |
| Analytics (only with consent) | App users | How the app is used, without name | Product team | Provider's retention, to be set |
| Security and fraud | Everyone | IP addresses, device ids, audit trail | Security administrators | 90 days for personal details in the audit trail |

## 4. Transfers abroad (to list in the authorisation)

Fill in the actual providers and countries chosen for production:

- Servers and database (hosting country: ______)
- Off-site backups (bucket and country: ______)
- Email delivery (provider: ______)
- SMS delivery for sign-in codes (provider: ______)
- Push notifications: Google Firebase Cloud Messaging and Apple Push
  Notification service (United States)
- Crash reporting: Firebase Crashlytics (United States)
- Mobile money aggregator (provider and country: ______)

## 5. Restaurant KYC (close-out A5), for the record

- Papers: RCCM, Id.Nat, NIF, owner's identity document, health permit when
  there is one. Uploaded by the owner in the portal (Compliance), stored
  encrypted with the application's key on the private documents disk; the
  file path is encrypted too. Only the owner and administrators with the
  restaurant-status permission can see them; each opening is audited.
- An administrator approves or refuses each paper with a reason, which the
  owner receives by email. Owners are reminded 30, 7 and 1 days before an
  identity document or health permit expires.
- Files are deleted 30 days after a refusal or replacement, 90 days after an
  approved paper expired, and 90 days after the restaurant closed.
- Payout accounts are encrypted, shown masked, verified by finance, used 24
  hours after a change at the earliest, and every change is emailed to all of
  the restaurant's owners.
- A restaurant cannot go live until its four required papers are approved
  and in date, it has accepted the contract in force, and a payout account is
  verified. A live restaurant whose paper expires is not switched off
  automatically; its owners are warned and administrators see it in the
  "Expired or expiring" list.
