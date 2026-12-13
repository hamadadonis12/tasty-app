# Email: setting it up and checking what went out

TastyLife sends a handful of emails: the invitation a new restaurant owner,
staff member or administrator gets to set a password, password reset links,
the "request access" emails of the admin console, and notices about a
restaurant's papers. Without a mail service none of them reach anyone.

The staging test of 13 December 2026 found exactly that: staging had
`MAIL_MAILER=log`, so the owner invitation was written to the server log and
never sent, and nothing on screen said so.

## Checking what went out

Admin console, **Emails sent** (People menu). One line per email: when, to
whom (shown as `d•••@example.cd`), what it was, and what happened:

| Shown as | Meaning |
|---|---|
| Sent | Handed to the mail service. If the person still has nothing, look in their spam folder, then in the mail service's own log. |
| Not delivered | No mail service is set up: the email was written to the server log and nobody received it. |
| Not sent | Refused before sending: a live server with no mail service never writes password links to the log. |
| Failed | The mail service refused it or could not be reached. The error is shown. |

Type a full address in the search box to find the emails sent to it. The full
address is never stored, only a fingerprint of it, so the box needs the whole
address. Lines are kept 90 days.

When the server has no mail service the page, and the Restaurants page,
show a red warning. Who sees the page: people who manage owners or
administrators, and auditors.

An invitation that was lost or ran out (links last three days) is sent again
with **Resend invitation** next to the person on the restaurant's People tab
or on the Team page. The old link stops working. At most three times an hour
per person; each resend is in the audit log.

## Setting up the mail service (staging and production)

Any SMTP service works (Brevo, Mailgun, Amazon SES, Postmark, a Google
Workspace relay). In `deploy/.env` (production) or `deploy/.env.staging`
(staging):

```
MAIL_MAILER=smtp
MAIL_HOST=<the provider's SMTP host, e.g. smtp-relay.brevo.com>
MAIL_PORT=587
MAIL_SCHEME=            # empty for port 587; "smtps" for port 465
MAIL_USERNAME=<from the provider>
MAIL_PASSWORD=<from the provider; keep it out of git>
MAIL_FROM_ADDRESS=no-reply@<a domain the provider has verified>
```

Then release again (`deploy/release.sh <name>`, with `TASTYLIFE_ENV=staging`
for staging) so the API and the queue worker read the new settings.

The sending domain must be verified with the provider (SPF and DKIM records
in DNS), or Gmail puts the emails in spam or drops them.

On staging, sending real emails is fine: only testers' addresses are used.
Use a separate provider account or key from production.

### Check it works

1. Admin console, Restaurants, a test restaurant, People tab: **Resend
   invitation** next to an owner who has not signed in yet (or invite a new
   owner with your own address).
2. **Emails sent** shows the invitation as **Sent** within a few seconds (it
   goes through the queue; if it stays missing, check that the queue worker
   runs: `deploy/tl ps`).
3. The email arrives. If it is in spam, fix SPF/DKIM for the sending domain.

## For developers

- Every email goes through `Mail::` with a class in `app/Mail`. The log is
  written by `App\Application\Monitoring\SentEmails`: sent ones from the
  framework's "message sent" event, failures from the `LogsFailedSend` trait
  every mailable uses and from the `catch` around each send. A new mailable
  must use the trait.
- `GET /api/v1/admin/emails` (filters `status`, `email`) returns the lines and,
  in `meta.mail`, whether the server delivers email.
