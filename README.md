# TeamPM

TeamPM is a project manager for an agency that works between clients and subcontractors. Projects hold task lists, and task lists hold tasks.

Every task has two sides:
- **Client side:** its own description, comment feed and files.
- **Subcontractor side:** the same, kept separate.

Admins see both sides, plus a combined feed. Clients and subcontractors only ever see their own side. People get email notifications and can reply to them directly; the reply is posted as a comment on the right side of the task.

**Features:**
- Projects, task lists and tasks with due dates, status, priority, tags and estimates
- A list view and a board view
- A task flyout with its own URL
- Comment transfer between sides
- File attachments
- Time tracking with a timer or manual entries, plus monthly time reports with CSV export
- A role-aware dashboard, a My Work page and a Cmd/Ctrl+K search
- Public task requests per project, through a shareable form or an API, without signing in

**Stack:** Laravel 13, Livewire 4 (single-file components), Flux UI Pro 2, Fortify (passkeys and 2FA), Tailwind 4, MySQL 8, Postmark (outbound and inbound mail), and Cloudflare R2 for files. PHP 8.4 or newer is required; the locked Symfony 8 packages need it.

`CLAUDE.md` holds the full product spec and the visibility rules that every change must follow.

---

## Local development

Local development runs on [DDEV](https://ddev.com) with MySQL 8.4.

1. Make the Flux Pro license available to Composer. Either put an `auth.json` in the project root (it's gitignored), or run:
   ```bash
   composer config http-basic.composer.fluxui.dev "you@example.com" "your-flux-license-key"
   ```
2. Start DDEV and install:
   ```bash
   ddev start
   ddev composer install
   cp .env.example .env
   ```
3. In `.env`, set these values:
   - `APP_URL=https://teampm.ddev.site`
   - `DB_CONNECTION=mysql`, `DB_HOST=db`, `DB_PORT=3306`, `DB_DATABASE=db`, `DB_USERNAME=db`, `DB_PASSWORD=db`
   - `MAIL_MAILER=smtp`, `MAIL_HOST=127.0.0.1`, `MAIL_PORT=1025`
   - `DEV_LOGIN_ENABLED=true`
4. Generate a key, then migrate and seed:
   ```bash
   ddev artisan key:generate
   ddev artisan migrate:fresh --seed
   ddev npm ci
   ddev npm run build
   ```

What you get:
- The app at https://teampm.ddev.site.
- Mailpit at https://teampm.ddev.site:8026, which catches all outgoing mail.
- A queue worker, which runs automatically as a DDEV daemon.

**Demo logins** (password `password`):
- `admin@teampm.test`
- `client@teampm.test`
- `sub@teampm.test`

With `DEV_LOGIN_ENABLED=true` and `APP_ENV=local`, you can switch roles instantly at `/dev/login/admin`, `/dev/login/client` or `/dev/login/sub`.

**Checks** (tests run on the host against in-memory SQLite):

```bash
php artisan test --compact
vendor/bin/pint --dirty
vendor/bin/phpstan analyse --memory-limit=1G
```

`composer test` runs all three, the same way CI does.

---

## Configuration reference

Only the TeamPM-specific settings are listed here. Everything else is standard Laravel.

### App

| Variable | Notes |
|---|---|
| `APP_NAME` | `TeamPM` (used in mail subjects and the UI). |
| `APP_ENV` / `APP_DEBUG` | `production` / `false` in production. |
| `APP_URL` | The full `https://` URL. It's used in email links. |
| `DEV_LOGIN_ENABLED` | Leave unset or `false` everywhere except local development. |
| `SESSION_SECURE_COOKIE` | `true` in production. |
| `BLAZE_DEBUG` | `false`. Set it to `true` locally to show the Blaze profiler panel. |

### Mail (Postmark)

| Variable | Notes |
|---|---|
| `MAIL_MAILER` | `postmark` |
| `MAIL_FROM_ADDRESS` / `MAIL_FROM_NAME` | The address must be on a domain verified in Postmark. |
| `POSTMARK_API_KEY` | The Postmark *Server API token*. |
| `POSTMARK_MESSAGE_STREAM_ID` | `outbound` (the default transactional stream). |
| `POSTMARK_INBOUND_USERNAME` / `POSTMARK_INBOUND_PASSWORD` | Basic-auth credentials for the inbound webhook. **The webhook rejects every request until both are set.** Use long alphanumeric values, since they go into a URL. |
| `POSTMARK_INBOUND_REQUIRE_SENDER_AUTH` | `false` to start with; see [Inbound email](#2-inbound-email-replies-become-comments). |
| `POSTMARK_INBOUND_MAX_ATTACHMENT_BYTES` | Optional per-file limit for files attached to email replies. Defaults to 20 MB. |

### Reply addresses

Every notification email has its own signed Reply-To address, in the form `{project}_{task}_{c|s}_{user}_{version}{signature}@REPLY_DOMAIN`.

| Variable | Notes |
|---|---|
| `REPLY_DOMAIN` | The subdomain that receives replies, e.g. `reply.example.com`. Its MX record points to Postmark. |
| `REPLY_KEY_V1` | A random secret used to sign reply addresses. **Set it explicitly.** If it's empty it falls back to `APP_KEY`, and then rotating `APP_KEY` would break every reply address already sent. |
| `REPLY_KEY_VERSION` | Which key signs new mail (`1`). See [Rotating the reply key](#rotating-the-reply-key). |
| `REPLY_KEY_V2` | Only needed while rotating. |

Generate a secret with:

```bash
openssl rand -hex 32
```

### Files (Cloudflare R2)

| Variable | Notes |
|---|---|
| `ATTACHMENTS_DISK` | `r2` in production (`local` in development and tests). |
| `R2_ACCESS_KEY_ID` / `R2_SECRET_ACCESS_KEY` | From an R2 API token scoped to the bucket. |
| `R2_BUCKET` | The bucket name. |
| `R2_ENDPOINT` | `https://<ACCOUNT_ID>.r2.cloudflarestorage.com` |

### Queue, cache and sessions

The defaults use the database for all three (`QUEUE_CONNECTION`, `CACHE_STORE`, `SESSION_DRIVER`). That's fine for a single Forge server. If you add Redis, switch them to `redis`.

**A queue worker must be running.** All notification emails and inbound-reply processing go through the queue.

---

## Deploying on Laravel Forge

### 1. Server

- Create a server with **PHP 8.4** (or newer) and **MySQL 8**.
- Node 22 or newer is needed for the asset build. Node 24 is what CI and DDEV use.
- In **Server → PHP**, set **Max File Upload Size to 50 MB**. This raises `upload_max_filesize`, `post_max_size` and nginx's `client_max_body_size`. Uploads go up to 25 MB, and Postmark inbound payloads with attachments can reach about 35 MB.
- If you expect large emailed attachments, raise PHP's `memory_limit` to 512 MB.

### 2. Flux Pro credentials on the server

Composer needs the Flux Pro license to install `livewire/flux-pro`. SSH in as the `forge` user once and run:

```bash
composer config --global http-basic.composer.fluxui.dev "you@example.com" "your-flux-license-key"
```

### 3. Site

1. Create a site for your domain (Laravel project, web directory `/public`). Create a MySQL database and user for it.
2. Connect the Git repository and choose the deploy branch (`main`).
3. Turn on **Let's Encrypt** SSL, unless Cloudflare terminates SSL for you (see [Cloudflare](#cloudflare-in-front-of-the-site)).

### 4. Environment

In **Site → Environment**, start from `.env.example` and set at least the following:

```dotenv
APP_NAME=TeamPM
APP_ENV=production
APP_DEBUG=false
APP_KEY=                      # php artisan key:generate --show
APP_URL=https://pm.example.com

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=teampm
DB_USERNAME=teampm
DB_PASSWORD=...

SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true
QUEUE_CONNECTION=database
CACHE_STORE=database

MAIL_MAILER=postmark
MAIL_FROM_ADDRESS="pm@example.com"
MAIL_FROM_NAME="${APP_NAME}"
POSTMARK_API_KEY=...
POSTMARK_MESSAGE_STREAM_ID=outbound
POSTMARK_INBOUND_USERNAME=...           # long random alphanumeric
POSTMARK_INBOUND_PASSWORD=...           # long random alphanumeric
POSTMARK_INBOUND_REQUIRE_SENDER_AUTH=false

REPLY_DOMAIN=reply.example.com
REPLY_KEY_VERSION=1
REPLY_KEY_V1=...                        # openssl rand -hex 32

ATTACHMENTS_DISK=r2
R2_ACCESS_KEY_ID=...
R2_SECRET_ACCESS_KEY=...
R2_BUCKET=teampm-attachments
R2_ENDPOINT=https://<ACCOUNT_ID>.r2.cloudflarestorage.com

DEV_LOGIN_ENABLED=false
BLAZE_DEBUG=false
LOG_LEVEL=error
```

### 5. Deploy script

Replace the site's deploy script with:

```bash
cd $FORGE_SITE_PATH
git pull origin $FORGE_SITE_BRANCH

$FORGE_COMPOSER install --no-dev --no-interaction --prefer-dist --optimize-autoloader

npm ci
npm run build

( flock -w 10 9 || exit 1
    echo 'Restarting FPM...'; sudo -S service $FORGE_PHP_FPM reload ) 9>/tmp/fpmlock

$FORGE_PHP artisan migrate --force
$FORGE_PHP artisan optimize
$FORGE_PHP artisan queue:restart
```

If you use Forge's zero-downtime deployments, keep Forge's release macros and run the same steps inside the new release directory:
1. `composer install`
2. `npm ci` and `npm run build`
3. `migrate --force`
4. `optimize`
5. `queue:restart` after the release is activated

> **Don't seed production.** The demo seeder creates accounts with the password `password`, so it refuses to run when `APP_ENV=production` and stops with an error. Create real accounts with `users:create-admin` and invitations instead.

### 6. Queue worker

In **Site → Queues**, add a worker:
- **Connection:** `database`
- **Queue:** `default`
- **Processes:** 1
- **Sleep:** 3
- **Tries:** 3
- **Timeout:** 120
- **Max time:** 3600

Without a worker, no emails are sent and email replies are never processed.

### 7. Scheduler

Turn on the Laravel scheduler for the site (Forge runs `php artisan schedule:run` every minute as `forge`). It handles:
- `time:stop-stale-timers` (hourly): stops timers that have run for more than 12 hours and records 12 hours.
- `model:prune` (daily): deletes inbound emails and their stored webhook payloads after 90 days, and public task submissions after 90 days (unconfirmed ones a week after their link expires, with their held files).

### 8. First deploy and first admin

Run the first deployment. Registration is turned off: people join through invitations, which only an admin can send. So create the first admin from the site directory over SSH.

**Recommended (needs Postmark working):**

```bash
php artisan users:create-admin --name="Your Name" --email=you@example.com --send-reset-link
```

The account gets a random password and you receive a "Reset your password" email. Choosing your password through that link also confirms Postmark is sending.

**Interactive alternative:** run `php artisan users:create-admin` with no flags. It asks for any missing name or email, then for a password twice at a hidden prompt. The password never ends up in shell history.

Either way, the account is an active admin with a verified email. The command refuses an email that already has an account. If the reset email doesn't arrive, fix the mail settings and use "Forgot your password?" on the login page.

Then use **People → Invite** to add clients and subcontractors, and **Companies** to set up client companies.

### Cloudflare in front of the site

If the site's DNS record is proxied through Cloudflare, Laravel only sees Cloudflare's IP addresses. Login throttling and the webhook rate limit then lump every visitor together.

Fix this by trusting the proxy in `bootstrap/app.php`, inside `withMiddleware`:

```php
$middleware->trustProxies(at: [
    // Cloudflare's published ranges: https://www.cloudflare.com/ips/
    '173.245.48.0/20', '103.21.244.0/22', /* ... */
]);
```

If your firewall only accepts traffic from Cloudflare anyway, `at: '*'` is acceptable. Set Cloudflare SSL to **Full (strict)**.

---

## Postmark

### 1. Outbound mail

1. Create a Postmark **Server** for TeamPM, and copy its **Server API token** into `POSTMARK_API_KEY`.
2. Under **Sender Signatures → Domains**, add your sending domain. Then add the DKIM and Return-Path DNS records Postmark gives you. `MAIL_FROM_ADDRESS` must be on this domain.
3. Notifications go out on the default transactional stream, `outbound`.

### 2. Inbound email (replies become comments)

1. **DNS:** add an MX record on the reply subdomain:

   | Type | Name | Value | Priority |
   |---|---|---|---|
   | MX | `reply` (i.e. `reply.example.com`) | `inbound.postmarkapp.com` | 10 |

2. **Postmark → your server → Default Inbound Stream → Settings:**
   - **Inbound domain:** `reply.example.com` (must match `REPLY_DOMAIN`).
   - **Webhook URL:** `https://USERNAME:PASSWORD@pm.example.com/webhooks/postmark/inbound`, using the `POSTMARK_INBOUND_USERNAME` and `POSTMARK_INBOUND_PASSWORD` values.
3. Use Postmark's **Check** button, or send a test, and confirm the webhook returns 200. A 401 means the credentials don't match.

How replies are handled:
- Each reply is checked against its signed address.
- The sender must be the recipient that address was issued to, with a verified email.
- That person must still be allowed on that side of the task.
- Anything else is rejected without posting. Unknown senders are dropped silently.
- People who reply from the wrong address get a short notice, at most once an hour.

**Sender authentication.** Replies that fail SPF, DKIM or DMARC are always rejected. Setting `POSTMARK_INBOUND_REQUIRE_SENDER_AUTH=true` goes further: it also requires a DMARC pass, or a DKIM pass aligned with the From domain. Before turning it on:
1. Reply to a real notification from a mailbox you use.
2. Open the processed message in Postmark's inbound activity.
3. Confirm the `Authentication-Results` header shows `dmarc=pass` or an aligned `dkim=pass`.

---

## Public task requests

Each project can take tasks from people who don't sign in. An admin turns this on under **Project settings → Public requests**, picks the list new tasks go into, and approves email domains such as `examplecompany.com`.

Who may send requests:
- The project's existing client members, from any address.
- Anyone with an address on an approved domain. Subdomains don't count, and public providers such as gmail.com can't be approved.

Everyone else gets the same refusal, so the form can't be used to find out who has an account.

**The first request from a new address** waits until the person clicks the link in a confirmation email. They then get a client account in the project's company, with no password, and join the project. After that their requests go straight through. Each request sends them an acknowledgment they can reply to. Admin replies reach them by email, and their email answers become comments. To view tasks online, they set a password with **Forgot password**.

**The form** lives at `/submit/{slug}`. It is never linked from a public page, and every response carries `X-Robots-Tag: noindex` plus a robots meta tag. A switched-off form returns the same 404 as an unknown address.

**The API** is for the client's own server. Send it a project key, which you create in the same settings section:

```bash
curl https://pm.example.com/api/v1/submissions \
  -H "Authorization: Bearer tpm_…" \
  -H "Accept: application/json" \
  -F "email=jane@examplecompany.com" \
  -F "name=Jane Doe" \
  -F "title=Update the pricing page" \
  -F "description=Plain text details" \
  -F "attachments[]=@screenshot.png"
```

| Response | Meaning |
|---|---|
| `201 {"status":"submitted"}` | The task was created. |
| `202 {"status":"confirmation_sent"}` | A new address was emailed a confirmation link first. |
| `401` | The key is missing, wrong or revoked. |
| `403` | The project isn't taking requests. |
| `422` | The address can't send requests, or the input is invalid. |
| `429` | Rate limit: 60 requests a minute per key, 10 an hour per address. |

The body can be JSON (no files) or multipart with up to 10 files of 25 MB each. `description` is plain text. Keep the key off the browser: anyone holding it can send requests as any verified client member of the project.

---

## Cloudflare R2

1. **R2 Object Storage → Create bucket** (for example `teampm-attachments`). Keep it **private**: don't enable public access or an `r2.dev` URL.
2. **Manage R2 API Tokens → Create API token** with **Object Read & Write**, limited to that bucket.
3. Copy the **Access Key ID**, **Secret Access Key** and the account's **S3 endpoint** (`https://<ACCOUNT_ID>.r2.cloudflarestorage.com`) into the `R2_*` variables. Leave the bucket name off the endpoint, even though the dashboard shows it there. Buckets in a jurisdiction have their own endpoint, such as `https://<ACCOUNT_ID>.eu.r2.cloudflarestorage.com`.
4. Test the bucket: `php artisan attachments:copy-to-r2 --check`. It stores a test file, opens it through a signed link, confirms it won't open without one, and deletes it.
5. If the site already has files, copy them (and profile photos) across with `php artisan attachments:copy-to-r2`. It skips what is already there and leaves the local files alone.
6. Set `ATTACHMENTS_DISK=r2`, then run step 5 once more to catch anything uploaded in between.

Give each environment its own bucket and token. Deleting a file in TeamPM deletes it from the bucket, so a development copy must never share production's.

No CORS rules are needed:
- Uploads go through the app server.
- Downloads go through `/attachments/{id}`, which checks permissions and then redirects to a presigned link that expires after 5 minutes and forces a download.

---

## After deploying: smoke test

1. `https://pm.example.com/up` returns 200.
2. `/forgot-password` sends an email, and you can sign in as the first admin.
3. Invite a test client and a test subcontractor (use addresses you control), and add them to a project.
4. Create a task, assign both, and confirm each gets an email showing **only their side's** description.
5. Reply to one of those emails. Within a minute the reply should appear as a comment on that side of the task.
6. Upload a file to a task and download it. The download should redirect to `…r2.cloudflarestorage.com` and expire after 5 minutes.
7. Start and stop a timer as the subcontractor, then check **Reports → Time** as the admin.
8. Log in as the client and confirm nothing from the subcontractor side is visible.

---

## Operations

**Updating.** Push to the deploy branch and deploy, either with Forge's quick deploy or the Deploy button. The deploy script runs migrations, rebuilds caches and restarts the queue.

**Deactivating people.** Use **People → Deactivate**. This:
- ends their sessions;
- invalidates their reply addresses;
- records any running timer.

Users are never deleted.

### Rotating the reply key

1. Add `REPLY_KEY_V2=<new secret>` and set `REPLY_KEY_VERSION=2`, then deploy. New mail is now signed with v2, and replies to older v1 mail still work.
2. Once old notification emails no longer need to accept replies (for example after a few months), remove `REPLY_KEY_V1`.
3. To rotate again, add a `3 => env('REPLY_KEY_V3')` entry under `services.postmark.reply.keys` in `config/services.php`.

### Troubleshooting

| Symptom | Likely cause |
|---|---|
| Composer fails on `livewire/flux-pro` | Flux credentials are missing for the `forge` user (step 2). |
| Emails never arrive | No queue worker, or `MAIL_FROM_ADDRESS` isn't on a verified Postmark domain. Check `failed_jobs`. |
| Inbound webhook returns 401 | The username/password in the Postmark webhook URL don't match `POSTMARK_INBOUND_*`, or those aren't set. |
| Inbound returns 413, or the payload is cut off | The upload limit is too low (step 1). |
| Replies are accepted but no comment appears | The queue worker isn't running. The reason is stored in the `inbound_emails` table (`status` and `rejection_reason`). |
| R2 uploads fail with checksum errors | Keep the `attachments` disk settings in `config/filesystems.php` (`request_checksum_calculation` / `response_checksum_validation` = `when_required`). |
| Users appear to share one IP (throttling hits everyone) | You're behind Cloudflare without trusted proxies. |

---

## CI

`.github/workflows/tests.yml` runs Pint, PHPStan and the test suite on PHP 8.4 for `main`, `build/**` branches and pull requests. Add two repository secrets so it can install Flux Pro:
- `FLUX_USERNAME`
- `FLUX_LICENSE_KEY`
