# EUnify Backend — Dependencies & Framework Version

## Summary

| | Value |
|---|---|
| **Previous framework** | Laravel **11.x** (`^11.0`) |
| **Current framework** | Laravel **12.x** (`^12.0`) |
| **PHP required** | `^8.2` (Laravel 12 supports PHP 8.2 – 8.5; your 8.4.24 is fine) |
| **Application code changed** | One line — see below |
| **Database / API / behaviour changed** | **No** |

---

## Why the upgrade was necessary

Laravel 11 reached **end of security support on 12 March 2026**. Every 11.x
release is therefore covered by a security advisory, and Composer 2.10 blocks
advisory-affected packages by default. That is what produced:

```
Root composer.json requires laravel/framework ^11.0, found laravel/framework
v11.0.0 ... v11.56.0 but these were not loaded, because they are affected by
security advisories.
```

Composer was correct to refuse. The fix is to move to a supported release, not
to silence the check.

**Why Laravel 12 rather than 13:** it is the *minimum* upgrade that reaches a
supported release. Laravel 12 receives security fixes until **24 February
2027**, which covers this project's entire lifetime, and the 11 → 12 upgrade was
explicitly designed by Laravel to minimise breaking changes. Laravel 13 exists
and is also supported; moving to it later is a one-line change
(`"laravel/framework": "^13.0"`), but it is not needed now and would add upgrade
risk for no benefit inside your timeline.

---

## Exact dependency changes

### Changed

| Package | Before | After | Reason |
|---|---|---|---|
| `laravel/framework` | `^11.0` | `^12.0` | 11.x is end-of-life; 12.x is supported |
| `laravel/tinker` | `^2.9` | `^2.10` | Version paired with the Laravel 12 skeleton |
| `phpunit/phpunit` | `^11.0` | `^11.5.3` | Minimum PHPUnit that Laravel 12 supports |

### Removed — these were never used by any line of EUnify code

| Package | Why it was removed |
|---|---|
| `maatwebsite/excel` | The CSV bulk import uses PHP's native `str_getcsv()` (see `UserController::import`). This package was declared but never imported, and its 3.1 line lags behind Laravel majors — it would have blocked the upgrade for no benefit. |
| `simplesoftwareio/simple-qrcode` | The QR **image** is rendered client-side by `qrcode.react` on the organizer's display screen. The backend only ever returns `token_value` and `short_code` as JSON; it never renders an image. |

Removing them is a pure reduction in attack surface and upgrade friction. No
feature depends on either.

### Added

| Package | Why |
|---|---|
| `nunomaduro/collision` `^8.6` | Standard Laravel 12 dev dependency; gives readable console error output |

### Unchanged

`laravel/sanctum ^4.0` — Sanctum 4 supports Laravel 11 **and** 12, so the
authentication layer needed no change at all.

---

## Application code changes required by the upgrade

**Exactly one line**, in `app/Http/Controllers/Api/AttendanceController.php`:

```php
// Before (Carbon 2 returned an int)
'seconds_remaining' => max(0, now()->diffInSeconds($token->expires_at, false)),

// After (Carbon 3 returns a float)
'seconds_remaining' => (int) max(0, now()->diffInSeconds($token->expires_at, false)),
```

Laravel 12 bundles **Carbon 3**, in which the `diffIn*` methods return a float
rather than an integer. Without the cast, the countdown on the organizer's
rotating-QR screen would display as `47.382` instead of `47`. The QR validity
logic itself is unaffected — it compares timestamps, not differences.

Nothing else changed. The service layer, policies, middleware, models,
migrations, routes and tests are byte-identical to the Laravel 11 version.

---

## What did NOT change

- **Database schema** — 39 physical tables, 38 project tables, 6 triggers, 69 FKs
- **API** — every endpoint, path, verb, request field and response shape
- **Authentication concept** — Sanctum access tokens + custom rotating refresh tokens with reuse detection
- **RBAC** — role gate + resource policies
- **Event modules, attendance, rotating QR, geofence, survey anonymity, external participants**
- **UI flows** — web and mobile untouched by this repair

---

## About `composer.lock`

`composer.lock` is **not shipped in this ZIP**, and that is deliberate.

A lock file pins every transitive package to an exact version **and records a
cryptographic hash of each one**. Those hashes can only be produced by actually
resolving against packagist.org. A hand-written lock file would either fail
verification or, worse, pass while pinning versions nobody verified. Shipping a
fabricated lock would be less safe than shipping none.

**Generate it once, on your machine, with one command:**

```
cd C:\eunify\EUnify_Sprints_1-3\backend
composer update
```

This resolves the dependency graph, writes a real `composer.lock`, and installs
`vendor/`. It is the correct command when no lock exists — which is also why
Composer told you *"No composer.lock file present. Updating dependencies to
latest instead of installing from lock file."* That message was informational,
not the error; the error was the Laravel 11 advisory.

Or just run the bundled helper, which does this plus the `.env`, key and
database checks:

```
setup-backend.bat
```

**After that first run, commit `composer.lock` to your repository.** From then
on every teammate runs:

```
composer install
```

which installs the exact verified set from the lock instead of re-resolving.
That is what makes your three machines identical — and it is what your adviser
will expect to see in the repository.

---

## Sanctum configuration — token mode only

EUnify authenticates with `Authorization: Bearer <access token>` on both the web
and mobile clients. Sanctum's **`EnsureFrontendRequestsAreStateful` middleware is
deliberately NOT registered** in `bootstrap/app.php`.

That middleware enables cookie/session SPA authentication. When it was
registered, Sanctum treated browser requests from a listed domain as
session-based, which pulled in `StartSession` and `ValidateCsrfToken` and caused
**CSRF token mismatch (419)** on browser login. Removing it fixed browser login
and weakened nothing: every protected route is still guarded by `auth:sanctum`.

`config/sanctum.php` therefore ships with `'stateful' => []`, and
`SANCTUM_STATEFUL_DOMAINS` is intentionally absent from `.env.example`.

## Test database

There is no `database/migrations` folder, by design: `EUnify_Final_Database.sql`
is the single schema definition, and a second definition in migration form could
drift from the approved 38-table design.

The test suite therefore replays that same SQL into a separate database:

```
php artisan eunify:test-db     # builds eunify_test (39 tables, 6 triggers)
php artisan test
```

Each test runs in a transaction that is rolled back afterwards. The command
refuses to run against the production `eunify` database.

Relevant files: `app/Console/Commands/PrepareTestDatabase.php`,
`app/Support/SqlScriptRunner.php`, `tests/Support/UsesEunifySchema.php`.

## Verifying the installation is security-clean

```
composer audit
```

**Expected output:** `No security vulnerability advisories found.`

Run this after every `composer update`. If it ever reports an advisory, run
`composer update` again to pick up the patched release. Do **not** use
`--no-audit`, and do not set `policy.advisories.block=false` — those hide the
problem rather than fixing it, and this project is now configured so you never
need them.

---

## Sprint 4 — reporting, Google Gemini API, WebSockets

### No new required backend package

Reporting uses what is already installed: Laravel's HTTP client for the Google
Gemini API, `barryvdh/laravel-dompdf` (already used for certificates) for the
report PDF, and Laravel's built-in broadcasting classes for live updates.
There is **no database migration**: the existing `event_reports`,
`report_versions` and `report_exports` tables are used as designed.

### Google Gemini API (AI-assisted narrative drafts) — server only

Set in `backend/.env` (never in `web/.env` or the mobile app):

```
GEMINI_API_KEY=your-key
GEMINI_MODEL=gemini-3.5-flash     # any current stable Gemini model ID
GEMINI_TIMEOUT=30
```

`GEMINI_MODEL=auto` lets EUnify ask Google which models this key can use and
pick one, so a retired model name cannot take reporting down on its own.

**Request settings (Gemini 3.x).** EUnify sends its own system instruction on
every call and otherwise leaves the model's defaults alone: no `temperature`,
`topP` or `topK` is forced. `GEMINI_THINKING_LEVEL=low` suits factual
summarisation (never combined with a thinking budget), and
`GEMINI_MAX_OUTPUT_TOKENS=8000` is a ceiling that stops a complete narrative
being cut off - not a target length; the instruction asks for four to five
concise paragraphs. A model that does not accept `thinking_level` is retried
once without it.

Without a key, reporting still works end to end; organizers write the
narrative themselves and the "Generate draft" button explains why AI drafting
is unavailable.

### When drafting fails: one command

```
php artisan eunify:gemini-check            # configuration + connectivity
php artisan eunify:gemini-check --draft    # also sends one real request
```

It prints whether a key is set (never the key - only its length and last four
characters), the model, the timeout, whether the config is cached, whether
Google is reachable, which models the key may use, the REAL error, and the
next step. Organizers see the same next step in the browser as a short "Fix:"
line; the full provider/cURL text stays in `storage/logs`.

Common causes on a local install:

| Symptom | Cause | Fix |
|---|---|---|
| `AI_TLS_ERROR` | PHP has no CA bundle (XAMPP/Laragon) | download `cacert.pem`, set `curl.cainfo` + `openssl.cafile` in php.ini, or set `GEMINI_CA_BUNDLE` |
| `AI_NETWORK_BLOCKED` | firewall/proxy blocks outbound HTTPS | allow `generativelanguage.googleapis.com` |
| `AI_NOT_AUTHORIZED` | key wrong, quoted, or API not enabled | fix `GEMINI_API_KEY`, then `php artisan config:clear` |
| `AI_MODEL_UNAVAILABLE` | model retired | set `GEMINI_MODEL` to a listed model, or `auto` |
| `AI_NOT_CONFIGURED` after editing .env | config cache | `php artisan config:clear` |

Certificate verification is never switched off.

### Where reporting lives

Report generation is **inside the event**: open the event and use its
**Narrative Report** tab (analytics, the Gemini draft, editing, approval, PDF).
The global **Reports** tab is only the library of what has been produced.
A report can be started only once the event is over.

### Live updates (optional) — Laravel Reverb

Off by default (`BROADCAST_CONNECTION=null`); everything then runs on HTTP
polling exactly as in Sprint 3. To turn live updates on:

```
composer require laravel/reverb
php artisan reverb:install          # writes REVERB_* keys to .env
# set BROADCAST_CONNECTION=reverb in backend/.env   <-- REQUIRED, see below
php artisan config:clear            # .env changes are invisible until this runs
php artisan eunify:realtime-check   # says whether the chain is complete
php artisan reverb:start --debug
```

**`BROADCAST_CONNECTION=reverb` is not optional, and starting the server is not
enough.** Private channels are authorized over HTTP, at
`POST /api/broadcasting/auth`, which must answer a permitted subscription with a
signature:

```
{"auth":"<app key>:<hmac sha256 of socket_id:channel>"}
```

Laravel Echo puts that string into the `pusher:subscribe` frame and Reverb
recomputes the HMAC with `REVERB_APP_SECRET` before admitting anyone. Only a
real broadcast driver can produce it. With the null driver Laravel's
`NullBroadcaster::auth()` is an empty method, so the endpoint returns **200 with
an empty body**, the browser subscribes with no signature, and the server
answers exactly:

```
Message Received: {"event":"pusher:subscribe","data":{"channel":"private-session.2"}}
Connection is unauthorized
Connection Closed
```

That is authorization working, not a networking fault. `BroadcastAuthGuard` now
refuses that state with `503 REALTIME_DISABLED` and a hint naming the setting,
instead of returning an unusable 200.

| Symptom | Cause | Fix |
|---|---|---|
| `Connection is unauthorized` right after `pusher:subscribe` | the auth endpoint returned no signature | `BROADCAST_CONNECTION=reverb`, then `php artisan config:clear` |
| `REALTIME_DISABLED` in the browser | same, now reported instead of silent | as above |
| `REALTIME_MISCONFIGURED` | a driver is set but signed nothing | check `REVERB_APP_ID/KEY/SECRET`, then `config:clear` |
| 403 on `/api/broadcasting/auth` | the channel callback said no | expected — that user may not manage this event |
| 401 on `/api/broadcasting/auth` | no Sanctum bearer token reached it | sign in again; the API client attaches the token |
| socket connects, no channel ever subscribes | `VITE_REVERB_APP_KEY` set but backend driver null | `php artisan eunify:realtime-check` |
| channel subscribes, but no `attendance.updated` ever appears in `reverb:start --debug` | nothing is announcing attendance changes | `php artisan eunify:realtime-check` — it reports whether the record observer is attached |

**Why nothing was ever broadcast, once.** `AttendanceRecordObserver` was
registered in `AppServiceProvider::boot()`, and `bootstrap/providers.php` was
missing. Laravel's `RegisterProviders` treats a missing file as "no providers"
without any error, so that provider never loaded and the observer was never
attached: no check-in dispatched `attendance.updated` at all. The policies in
the same `boot()` kept working, because Laravel discovers
`App\Policies\EventPolicy` for `App\Models\Event` by naming convention — which
is why channel authorization produced a valid signature while the broadcast
behind it silently never happened.

**One registration, in the provider — and why not `#[ObservedBy]`.** The
observer is attached by exactly one line:

```php
// AppServiceProvider::boot()
AttendanceRecord::observe(AttendanceRecordObserver::class);
```

A model attribute was tried and removed. `HasEvents::bootHasEvents()` reads it
through `whenBooted()`, and that only runs from `Model::bootIfNotBooted()`,
which `Model` calls from its **constructor**. So with the attribute nothing is
registered until something first instantiates or queries the model, and a direct
check answers `false` until then:

```php
php artisan tinker
>>> $d = \App\Models\AttendanceRecord::getEventDispatcher();
>>> $d->hasListeners('eloquent.saved: App\Models\AttendanceRecord');   // false
```

`getEventDispatcher()` is a plain static accessor and boots nothing. The
attribute would still have fired on a real check-in — `create()` constructs the
model first — but it could not be observed, and a registration you cannot
verify is not one to rely on. `observe()` does `$instance = new static`, so
calling it in the provider boots the model during application boot and the
listener exists before the first request and before the first tinker line.
`true` on that first line, with no query beforehand, is the proof.

Never add the attribute back alongside the `observe()` call: the observer would
be attached twice and one save would broadcast twice.

To prove delivery without arranging a participant check-in:

```
php artisan eunify:realtime-check --broadcast=<session id>
```

It sends one real `attendance.updated` for that session. It creates, reads and
changes no attendance record.

**Writes that bypass model events must announce explicitly.** Two do, both
deliberately: `checkOut()` claims the departure with an atomic
`whereNull('check_out_time')->update(...)`, and approving a dispute rewrites
`attendance_status` the same way. Query-builder updates never reach an
observer, so both call `AttendanceRecordObserver::announce($record)` after the
write succeeds — the same single event, not a second broadcast system.

and in `web/.env` copy the public values:

```
VITE_REVERB_APP_KEY=<REVERB_APP_KEY>
VITE_REVERB_HOST=localhost
VITE_REVERB_PORT=8080
VITE_REVERB_SCHEME=http
```

`laravel/reverb` is not added to `composer.json` here because its version
could not be resolved in the environment this was written in; `composer
require` picks the version compatible with your Laravel 12 install. If the
Reverb server is down, check-ins and report saves still succeed — broadcasting
failures are logged and ignored, and the screens keep polling.

Web packages added: `laravel-echo`, `pusher-js` (loaded only when
`VITE_REVERB_APP_KEY` is set).

### Activity Log — the administrative audit trail

No new package. The Activity Log is kept, but it records **administrative
changes only**, not every user action. At EUnify's real size — roughly 9,000
accounts — one event's attendance could have written thousands of rows, and a
trail that records everything records nothing.

The rule lives in one place, `App\Services\ActivityLogger`:

> If the action represents a significant administrative change, override,
> configuration change, security-sensitive administrative action, or an
> important event/report lifecycle action that may need to be traced later, it
> is recorded. Otherwise it is not.

Two constants hold the decision: `ActivityLogger::AUDITABLE` (recorded) and
`ActivityLogger::ROUTINE` (deliberately not). **Call sites were not changed** —
a service still reports what it did and the logger decides whether it belongs in
the trail, so reclassifying an action means moving one string. Nothing about the
underlying feature is affected: dropping `attendance.checked_in` from the trail
does not alter a single attendance record, and `attendance_records`,
`event_registrations` and `survey_submissions` remain the authoritative account
of that activity.

Not recorded: `auth.login`, `auth.logout`, `attendance.checked_in`,
`event.registered`, `event.registration_cancelled`, `survey.submitted`,
`attachment.downloaded`, `user.avatar_updated`, `user.avatar_removed`.

An action in neither list is **not recorded**. `ActivityAuditLogTest` and
`verify/audit_log_rule.php` both fail if any action string used in the
application is missing from both lists, so a new action cannot be forgotten
silently.

**Reading it.** `GET /api/v1/activity-logs` stays inside the
`role:Administrator` route group. It returns one page — 25 by default, 100 at
most — and filters in SQL: `module_name`, `action_type`, `user_id`, `actor`
(name), `from` and `to` (inclusive dates). The response's `meta.filters`
carries the module and action options, so the filter controls cost no extra
query. `meta` also carries `current_page`, `last_page`, `per_page` and `total`.
Still append-only: there is no write route.

**Index change.** `activity_logs` gains two keys in
`database/EUnify_Final_Database.sql`:

```sql
KEY `ix_log_time` (`created_at`),
KEY `ix_log_module_time` (`module_name`,`created_at`),
```

The trail is always read newest-first, usually for a date range or one module;
without these the default page meant a full scan and a sort of the whole table.
A database created from the schema file already has them. **An existing database
needs this once:**

```sql
ALTER TABLE activity_logs
  ADD KEY ix_log_time (created_at),
  ADD KEY ix_log_module_time (module_name, created_at);
```

### Email delivery for one-time codes

No new package — Laravel 12 ships `symfony/mailer`. What was missing was
`config/mail.php`: without it `config('mail.default')` was null, nothing could
be sent, and every flow that issues a one-time code handed it back to the
caller instead.

| Flow | Used to return | Now |
|---|---|---|
| Create account | `activation_code` | emailed; response carries `email_sent` only |
| Resend activation | `activation_code` | emailed |
| Administrator reset password | `reset_code` | emailed to the user |
| Forgot password | `dev_reset_code` when `APP_ENV=local` | emailed |
| Guest access / register / resend | `dev_verification_code` when `APP_ENV=local` | emailed |
| Add external participant | `access_code` | emailed when an address was given |

The last two mattered most: anyone who could post an email address received
that address's code, which is the whole of the authentication for a guest
session and for a password reset.

`App\Services\Mail\CodeDeliveryService` is the only way a code leaves the
application. It never logs the code, returns a boolean rather than throwing so
each flow decides what a failed send means for itself, and **refuses the `log`
transport** — that transport writes the whole rendered email into
`storage/logs/laravel.log`. For the same reason `config/mail.php` defaults to
`smtp` rather than Laravel's shipped `log`, and `log` is removed from the
`failover` chain where it would have caught every SMTP outage and written the
code to disk anyway.

One mailable, `App\Mail\VerificationCodeMail`, with an HTML and a plain-text
view, parameterised by purpose — activation, password reset, guest access,
event access. The code is in the body, never the subject: subjects appear in
notification previews on a locked phone.

#### Configure SMTP locally

1. **Fill in `backend/.env`** (never commit it; `.env.example` has the
   placeholders and no credentials):

   ```
   MAIL_MAILER=smtp
   MAIL_HOST=smtp.gmail.com
   MAIL_PORT=587
   MAIL_SCHEME=tls
   MAIL_USERNAME=your.address@gmail.com
   MAIL_PASSWORD=your-16-character-app-password
   MAIL_FROM_ADDRESS=no-reply@mseuf.edu.ph
   MAIL_FROM_NAME="EUnify"
   ```

   Gmail needs an **App Password** (Google Account → Security → 2-Step
   Verification → App passwords); it rejects the account password for SMTP. To
   test without mailing real people, use Mailtrap instead:
   `MAIL_HOST=sandbox.smtp.mailtrap.io`, `MAIL_PORT=2525`, and the username and
   password from the inbox's SMTP settings.

2. **Clear the cached configuration.** `.env` edits are invisible until this
   runs, and this is the single most common reason a correct setting appears not
   to work:

   ```
   php artisan config:clear
   ```

3. **Restart the processes that read it** — `php artisan serve` (and
   `php artisan queue:work` or `reverb:start` if running). The Vite dev server
   does not need restarting; no mail setting reaches the browser.

4. **Prove a real send**, before touching the application:

   ```
   php artisan eunify:mail-check                      # configuration only, sends nothing
   php artisan eunify:mail-check you@example.com      # a real email
   ```

   It prints the host, port and username, and the password's length only. On
   failure it names the likely cause.

5. **Test the three flows end to end.**
   - *Account activation*: as an administrator, create a user with an address you
     can read, then open the activation link and enter the code from the email.
   - *Password reset*: sign-in screen → Forgot password → enter that address →
     enter the emailed code and set a new password.
   - *Guest verification*: Guest access → enter a guest email → enter the
     emailed 6-character code.

6. **Check the inbox *and* the spam folder.** A brand-new `MAIL_FROM_ADDRESS` on
   a domain with no SPF record is very often filed as spam. If the mail-check
   command succeeded but nothing arrived, that is where it is.

7. **Troubleshooting, safely.** Failures are recorded in
   `storage/logs/laravel.log` as `Code email failed to send`, with the masked
   address and the transport's reason — **never the code**. Do not switch
   `MAIL_MAILER` to `log` to "see the code": the service refuses it, which is
   the point. Use Mailtrap if you need to inspect the rendered message.

Mocked mail tests prove the right message is built for the right address. They
do not prove SMTP works — only step 4 does.

#### Email is required on every account-creation path

Audited from the code. The paths that exist are the administrator create form,
the CSV import (preview and commit), guest self-registration, and an organizer
adding an external participant. The first three already required a valid
address; the fourth accepted a null one and returned the raw access code to the
organizer when there was none. **That exception is gone** — an access code is a
credential, and the only channel for one is the inbox it belongs to. A walk-in
guest with no address is recorded through Manual attendance entry instead, which
is attributed and asks for a reason.

Nothing is created when the address is missing or malformed, and on that path
nothing partial is left behind: the transport is checked before the row is
written, and a send that still fails removes the row again and audits nothing.

**The database constraints were not changed.** `users.email` and
`guest_participants.email` are already `NOT NULL`;
`event_external_participants.email` is `VARCHAR(255) NULL` and stays that way,
because rows added before this requirement may have no address and tightening
the column would invalidate them. The requirement is enforced where new rows are
created. `php artisan eunify:mail-check` counts any such rows and recommends a
non-destructive remediation; it changes nothing.

#### `MAIL_MAILER=array` is for the test suite only

`array` keeps messages in memory and delivers nothing. It is accepted when
`APP_ENV=testing` — which `phpunit.xml` sets — and refused anywhere else, so a
server configured with it behaves like an unconfigured one rather than
accepting activations nobody can complete. `eunify:mail-check` fails on it
explicitly: *"MAIL_MAILER=array keeps every email in memory. NOTHING IS
DELIVERED."*

`CodeDeliveryService` therefore answers two separate questions —
`transportIsSafe()` (does it keep the code out of our files?) and
`canDeliver()` (will a real person receive it?). `array` is safe but cannot
deliver; `log` is neither.

### Administrator password reset — `users.must_change_password`

No new package and no new table. The administrator-initiated reset needs one
flag on an existing table, so `database/EUnify_Final_Database.sql` gains a
single column on `users`, straight after `is_super_admin`:

```sql
`must_change_password` BOOLEAN NOT NULL DEFAULT FALSE,
```

`NOT NULL DEFAULT FALSE` is what makes it non-destructive: every existing
account is unaffected and keeps its password. A database created from the schema
file already has the column. **An existing database needs this once:**

```sql
ALTER TABLE users
  ADD COLUMN must_change_password BOOLEAN NOT NULL DEFAULT FALSE AFTER is_super_admin;
```

(The project has no migrations by design — the approved schema file is the
single definition — so this is the same one-off `ALTER TABLE` pattern used for
the `activity_logs` indexes above.)

**Why a flag and not a password policy table.** The requirement is only "this
account must choose its own password before doing anything else". That is one
boolean per account, set by `UserService::issueTemporaryPassword()` and cleared
by `AuthController::changePassword()`. `App\Http\Middleware\EnsurePasswordChanged`
(alias `password.changed`, registered in `bootstrap/app.php` and applied to the
authenticated route group) refuses every route but `auth/change-password`,
`auth/me`, `auth/logout`, `auth/logout-all` and `auth/refresh` while it is set.

**The two reset paths are separate and stay separate.**

| Path | Who starts it | Credential | Delivery |
|---|---|---|---|
| Forgot Password | the user | one-time code, 1 hour | emailed to the account's own address |
| Administrator reset | an administrator | temporary password, 16 characters | shown to that administrator once, never emailed |

The administrator path exists for the case the emailed one cannot cover — the
user has lost access to their address — which is why the credential is handed
over out of band. `UserService::resetPasswordFor()`, which issued an emailed
code on an administrator's behalf, has been removed: it was unreachable once
`UserController::resetPassword()` moved to `issueTemporaryPassword()`, and a
second administrator reset path in the same service invites being wired back
in. The audit action `user.password_reset_issued` stays registered in
`ActivityLogger` so the Activity Log can still label the rows it wrote in the
past; new resets audit `user.temporary_password_issued`, which records the
acting administrator, the target account and the time, and never the credential.

### Per-route throttle prefixes

No dependency change; a note, because the cause is not obvious from the code.
`Illuminate\Routing\Middleware\ThrottleRequests` builds its cache key as
`$prefix . sha1($route->getDomain().'|'.$request->ip())` for an unauthenticated
request — **the route URI is not in the key.** The third argument to the
`throttle` middleware is that `$prefix`, and it is the only thing that separates
one route's counter from another's. With no prefix, every public throttled route
shared one counter per IP, so a few mistyped sign-ins consumed
forgot-password's 3-per-hour allowance before the user ever opened it.

Every `throttle:` in `routes/api.php` therefore carries a distinct prefix. **No
ceiling was raised and no limit was removed** — login is still 10 per minute,
forgot-password still 3 per hour. `tests/Feature/RateLimitIsolationTest.php`
walks the route table and fails if any throttled route is missing a prefix, or
if two routes share one.
