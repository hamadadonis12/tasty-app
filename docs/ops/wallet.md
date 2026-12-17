# The customer wallet

What it is, how the money moves, what finance can do, and what must be in
place before it is switched on.

## Read this first: the licence

**Every wallet switch is OFF, and must stay off in production until TastyLife
has the right to hold customer money.**

Keeping money for customers (a balance they top up and spend later) and
letting them send it to each other is **electronic money**. In the
Democratic Republic of the Congo that needs either:

- an e-money licence from the Banque Centrale du Congo (BCC), or
- a licensed partner (a bank or an e-money issuer) who holds the customers'
  money in its own name, with TastyLife acting as its agent or technical
  provider.

Until one of those is signed, turn nothing on outside local and staging.
The same words are shown at the top of the admin console's **Wallet
settings** page.

With a partner, the money customers hold (the "customer money held" total on
the Wallet report) must be matched, at all times, by money in the partner's
safeguarded account. Finance reconciles the two every day.

## Switches and limits

Admin console → **Finance → Wallet settings** (permission `admin.finance.manage`).
Every change is written to the audit trail with what it was before.

| Switch | What it turns on | Default |
|---|---|---|
| Wallet | The Wallet page and row on Profile, the balance, history | off |
| Top-ups | Adding money by mobile money (and by card, once a card provider exists) | off |
| Transfers | Sending money to another TastyLife account | off |
| Pay with wallet | The "Use wallet balance" switch at checkout | on (only works when Wallet is on) |

Limits (all amounts in the wallet currency, FC by default):

| Limit | Default |
|---|---|
| Most a wallet may hold | 2 000 000 FC |
| Top-up: smallest / largest / most in 24 hours | 1 000 / 500 000 / 1 000 000 FC |
| Transfer: smallest / largest | 500 / 200 000 FC |
| Transfers: most sent in 24 hours / 30 days | 500 000 / 3 000 000 FC |
| Transfers: how many in 24 hours / to how many people | 10 / 5 |
| Transfers: how many in one hour before it is refused and flagged | 5 |
| Account age before it may send money | 1 day |
| One transfer this big or bigger is flagged for review | 100 000 FC |
| Code to confirm a transfer: minutes / wrong tries | 10 / 3 |
| Largest manual adjustment | 500 000 FC |

The defaults live in `apps/api/config/wallet.php`; what finance saves is laid
over them. The wallet currency can only change while nobody holds money.

## How the money is recorded (the ledger)

The wallet is a double-entry ledger, so every franc can be traced:

- `wallet_accounts`: one per customer (per currency) and three platform
  accounts: **topups** (money received from payment providers), **orders**
  (wallet money spent on orders, and given back on refunds) and
  **adjustments** (finance's corrections).
- `wallet_transactions`: one row per movement (top-up, order payment, order
  refund, transfer, transfer reversal, adjustment), with who did it and why.
- `wallet_entries`: two or more lines per movement, one per account, that
  always add up to zero. Each line keeps the account's balance just after it.

A customer's balance is the sum of their lines. The balance on
`wallet_accounts` is a copy kept in step in the same database transaction.
Lines and movements are **never changed or deleted** - the database refuses
it. A mistake is put right with a new movement (an adjustment or a reversal).

Safety rules built in:

- **No overspending, even at the same instant.** The accounts a movement
  touches are locked, always in the same order, and the new balance is
  checked under the lock. The database also refuses a negative customer
  balance. A test runs two transfers from the same wallet at the same moment
  and proves only one goes through.
- **No double movements.** Each movement has a unique key (the app's
  Idempotency-Key, or the payment / order / transfer it belongs to). Sending
  the same request twice moves money once.
- **Checked every 15 minutes.** `wallet:chores` checks that every balance
  equals its lines and every movement adds up to zero; any mismatch is
  logged as critical and shown on the Wallet report ("Ledger problems"). It
  also closes transfers nobody confirmed in time.

Total customer money held = the sum of all customer balances = minus the sum
of the three platform accounts. That figure is TastyLife's liability to
customers.

## Top-ups

**Mobile money.** The customer picks an amount and a network; the app starts a
payment of its own (no order) through the same payment provider and signed
callback as order payments. The wallet is credited only when the provider's
signed callback confirms the money, and only once. Top-ups still waiting
count toward the daily limit.

**Card.** Only once a card provider is connected (`WALLET_CARD_GATEWAY`; none
today, so cards are hidden in the app). The customer types the card on the
provider's own page; TastyLife keeps only the provider's token (encrypted),
the brand, the last four digits and the expiry. **The card number and the
security code never reach TastyLife**, and there is no column to store them.
Connecting a provider means writing an adapter for `App\Domain\Payments\CardGateway`
(start setup, verify its signed callback, charge a token with an idempotency
key) and setting `WALLET_CARD_GATEWAY`.

## Paying for an order

At checkout the customer can switch on **Use wallet balance**. The app sends
`wallet_centimes` (up to the amount to pay). In the same database transaction
as the order:

- the wallet part is taken from the wallet, or the whole order is refused if
  the money is not there or the wallet is off (nothing is half-placed);
- the rest is paid the way the customer chose: mobile money is charged only
  for the rest (`left_to_pay_centimes`), cash on delivery collects only the
  rest (the driver's "cash to collect" is reduced);
- if the wallet covers everything, the order is paid at once.

Only orders in the wallet currency can use the wallet.

**Refunds.** When an order is cancelled, the part paid from the wallet goes
straight back to the wallet, whatever the switches say - it is the
customer's money. The part paid by mobile money is refunded through the
provider as before.

## Sending money to another customer

1. The sender types the recipient's phone number. The app shows who it is as
   "Amani K." with a masked number - never the full name or number.
2. Amount and an optional note.
3. The server checks the switches, the limits, the risk page's blocks, and
   that there is enough money, then texts a code to the **sender's** phone.
4. The sender types the code. Under the sender's account lock the limits are
   checked again and the money moves. Three wrong codes end the attempt.
5. Both people get a notification and a message in their inbox.

Fraud rules: a phone or number blocked on the risk page cannot send; too
many transfers in an hour are refused and flagged (`wallet_velocity`); a large
transfer goes through but is flagged for review (`wallet_large_transfer`);
new accounts must wait a day; limits per transfer, day and month; a limit on
how many different people one customer may send to in a day.

**Reversal is admin only.** Finance → Wallet → Transfers → Reverse, with a
reason. The money comes back from the recipient to the sender, both are told,
and it is on the audit trail. If the recipient has already spent it, the
reversal is refused; finance then corrects by hand with an adjustment.

## Finance's tools

- **Customer wallet** (from the customer's page): balance, every line with
  its balance after, transfers in and out.
- **Adjustment**: add or take money, with a reason the customer also sees.
  Audited, safe to retry, refused below zero, capped by the largest
  adjustment setting.
- **Report**: customer money held per currency, the platform accounts,
  money in and out by kind over a period, transfers reversed, and ledger
  problems (should always be empty).

## Endpoints

Customer (signed in): `GET customer/wallet`, `GET customer/wallet/history`,
`POST customer/wallet/top-ups`, `GET customer/wallet/top-ups/{payment}`,
`POST customer/wallet/cards/setup`, `DELETE customer/wallet/cards/{card}`,
`POST customer/wallet/recipient`, `POST customer/wallet/transfers`,
`POST customer/wallet/transfers/{transfer}/confirm`,
`POST customer/wallet/transfers/{transfer}/cancel`, and `wallet_centimes` on
`POST customer/orders`.

Admin: `GET|PUT admin/wallet/settings`, `GET admin/wallet/report`,
`GET admin/wallet/transfers`, `POST admin/wallet/transfers/{transfer}/reverse`,
`GET admin/wallet/customers/{customer}`,
`POST admin/wallet/customers/{customer}/adjustments`.

Provider: `POST payments/card-webhooks/{provider}` (signed).

## Before switching it on

1. A signed e-money licence or licensed-partner agreement (see the top).
2. A real mobile-money provider connected (`PAYMENT_GATEWAY`), tested with
   small top-ups end to end.
3. SMS sending connected, so transfer codes reach people.
4. Limits agreed with the partner and compliance, and entered on the
   settings page.
5. A daily reconciliation between "customer money held" and the partner's
   safeguarded account.
6. Account deletion: a customer who still holds money should get it back
   before their account is deleted. Today deletion does not check the
   wallet; support must settle the balance first (follow-up).
