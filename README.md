# Herald

A free, open-source newsletter plugin for Craft CMS 5: subscriber management, double opt-in, and
batched campaign sending through Craft’s own mailer. No external ESP, no license key, no edition caps.

## Requirements

- Craft CMS 5.0+ (PHP 8.2+)
- A working Craft mailer configuration (SMTP, Mailgun, Postmark, SES, sendmail…)

## Installation

```bash
composer require apogee/craft-herald
php craft plugin/install herald
php craft project-config/rebuild   # commit the generated config
```

Optionally add a dedicated secret for unlimited-lifetime unsubscribe links to `.env`:

```dotenv
HERALD_SECRET=<64 hex characters>
```

`php craft herald/secret` will check and explain this. Without it, Herald falls back to Craft’s
security key (rotating that key invalidates old unsubscribe links).

## Quick start

1. Open **Herald** in the control panel.
2. Go to **Herald → Settings** (or Settings → Plugins → Herald) and set the From name/email (or leave
   blank to use Craft’s system email settings).
3. Drop a signup form into any Twig template:

```twig
{{ craft.herald.signupForm('newsletter', {
    askName: true,
    emailLabel: 'Your email address',
    buttonLabel: 'Subscribe',
    consentText: 'I agree to receive the newsletter and accept the [privacy policy](/privacy-policy/).',
    source: 'footer',
    formId: 'footer-signup',
}) }}
```

4. Create a campaign under **Herald → Campaigns**, save it, send a test to yourself, then send it.

## How it works

- **Subscribers** are a Craft element type (`Apogee\Herald\elements\Subscriber`) with statuses
  `pending`, `active`, `unsubscribed`, `bounced`, `complained`.
- **Lists** group subscribers by handle (a `newsletter` list is created on install).
- **Double opt-in**: a signup creates a `pending` subscriber and emails a single-use confirmation link
  (48 h by default). Opening the link does not subscribe anyone; pressing the button does.
- **Unsubscribe**: every email carries a signed, permanent unsubscribe link, plus the
  `List-Unsubscribe` and `List-Unsubscribe-Post` (RFC 8058 one-click) headers.
- **Campaigns** snapshot their recipients into a send log, then hand batches to Craft’s queue. Each
  email is rendered per recipient with Twig, using Craft’s mailer.

## Routes

| Method | Route | Purpose |
|---|---|---|
| POST | `/herald/signup/subscribe` | Signup endpoint used by `craft.herald.signupForm()` |
| GET | `/herald/confirm/<code>` | Confirmation page |
| POST | `/herald/signup/confirm` | Confirmation form handler |
| GET | `/herald/unsubscribe/<token>` | Unsubscribe landing page |
| POST | `/herald/unsubscribe/<token>` | One-click unsubscribe (CSRF-exempt, token-signed) |

## Templates

Override any default by creating the file in your site’s `templates/` folder:

| Template | Variables |
|---|---|
| `herald/_emails/campaign.twig` | `campaign`, `subscriber`, `bodyHtml`, `unsubscribeUrl`, `preferencesUrl`, `siteName`, `siteUrl`, `logoUrl` |
| `herald/_emails/confirmation.twig` | `subscriber`, `lists`, `listsText`, `confirmUrl`, `hours`, `unsubscribeUrl`, `siteName`, `siteUrl`, `bodyText` |
| `herald/confirm.twig` | `state` (`pending` / `confirmed` / `invalid`), `subscriber`, `lists`, `code` |
| `herald/unsubscribe.twig` | `subscriber`, `lists`, `token`, `invalid`, `unsubscribed` |

The `confirmationTemplate` and `unsubscribeTemplate` settings can point at any site template path.

## Console commands

```bash
php craft herald/import file.csv [--list=newsletter] [--status=active]
php craft herald/export [--list=newsletter] [--status=active] [--out=file.csv]
php craft herald/import-dispatch [--dry-run]
php craft herald/send-test <campaignId> <email>
php craft herald/send-scheduled          # run every 5 minutes via cron
php craft herald/prune [--days=90]
php craft herald/secret
```

Cron line for scheduled campaigns:

```
*/5 * * * * cd /path/to/project && php craft herald/send-scheduled >> /dev/null 2>&1
```

## Permissions

- `herald:manageSubscribers`
- `herald:manageCampaigns`
- `herald:sendCampaigns`
- `herald:manageSettings`

## Settings reference

| Setting | Default | Notes |
|---|---|---|
| `defaultFromName` / `defaultFromEmail` / `defaultReplyToEmail` | `null` | `null` = use Craft’s system email settings |
| `doubleOptIn` | `true` | |
| `confirmationExpiryHours` | `48` | |
| `confirmationSubject` | `Confirm your {siteName} subscription` | `{siteName}` token |
| `confirmationBody` | text | `{lists}`, `{siteName}`, `{link}`, `{hours}` tokens |
| `confirmationTemplate` | `herald/confirm` | |
| `unsubscribeTemplate` | `herald/unsubscribe` | |
| `signupsPerMinute` | `5` | per-IP rate limit; `0` disables |
| `listId` | `null` | `null` = `newsletter.{site host}` |
| `webhookKey` | `null` | reserved for bounce/complaint webhooks |

## Security notes

- Confirmation tokens are random (32 bytes), stored hashed (SHA-256), single-use and expiring.
- Unsubscribe links use HMAC-SHA256 with `HERALD_SECRET` (or Craft’s security key) and are compared
  in constant time.
- Signup and confirmation are rate-limited per IP; signup also has a honeypot field and minimum
  time-to-submit check.
- Campaign bodies are rendered as Twig, so only grant `herald:manageCampaigns` to trusted editors.

## License

MIT
