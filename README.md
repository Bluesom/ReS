# ReS — Hotel Reservation

ReS is a hotel reservation app for guests and administrators. The Laravel 13
application is in `ProjectPW/`; it requires PHP 8.3+, uses MySQL for local
development, and builds frontend assets with Vite.

## Features

- Browse hotel information, room types, and offers.
- Show a loading transition during internal navigation and longer API requests.
- Register, sign in, manage a guest profile, check room availability, and request bookings.
- Edit pending booking requests or cancel eligible future bookings.
- Authenticate API requests with signed JWT bearer tokens (two-hour expiry, with server-side logout and revocation).
- Manage the sample Programs API with JWT-protected CRUD endpoints.
- Administer rooms, room types, guests, bookings, offers, and offline payment status.
- Keep booking price and currency snapshots, a separate payment/refund ledger,
  unique invoice numbers, and idempotent booking/payment requests.
- Paginate admin collection APIs and run desktop/mobile flows with Playwright.
- Import the bundled legacy sample data into the Laravel database.

## Requirements

- PHP 8.3 or newer with `intl`, `pdo_mysql`, `pdo_sqlite`, `mbstring`,
  `openssl`, and `fileinfo`.
- Composer 2.
- MySQL 8 or a compatible MariaDB server.
- Node.js 20 LTS (or newer) and npm.

## Quick start (Windows / PowerShell)

From the repository root:

```powershell
cd .\ProjectPW
composer install
npm ci
if (-not (Test-Path .env)) { Copy-Item .env.example .env }
php artisan key:generate
```

Start MySQL and create the database configured in `.env.example` (`ReS`):

```sql
CREATE DATABASE ReS CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Update `.env` if your MySQL host, database name, username, or password differs
from the example. Then migrate and load the local demo data:

```powershell
php artisan migrate --seed
```

Run the app from `ProjectPW`. Start Vite in one terminal:

```powershell
npm run dev
```

Start the application in another terminal:

```powershell
php artisan serve
```

The example environment uses the database queue. Run a worker in a third
terminal so booking email notifications are processed:

```powershell
php artisan queue:work --tries=3
```

Inspect failed notifications with `php artisan queue:failed` and retry an
individual job with `php artisan queue:retry <id>`. In production, configure
`MAIL_MAILER` and its credentials through the deployment secret store; leave
`BOOKING_MAILER` unset to use that production mailer. Configure a supervised
queue worker and alert on failed jobs before launch.

Open <http://localhost:8000> so the page hostname matches the local API URL.
For a production-style frontend build, use `npm run build` instead of `npm run dev`.

## Tests and CI

Tests use an isolated in-memory SQLite database by default, so running them
does not touch your local MySQL data:

```powershell
php artisan test
```

Check locked dependencies and compile the production assets with:

```powershell
composer validate --strict
composer audit
npm audit
npm run build
```

The browser suite uses a separate SQLite file and refuses to run unless its
database name includes a `test` or `testing` suffix. Build the assets first,
then run from `ProjectPW`:

```powershell
$env:APP_ENV = 'testing'
$env:DB_CONNECTION = 'sqlite'
$env:DB_DATABASE = Join-Path $env:TEMP ("res_browser_test_{0}.sqlite" -f [guid]::NewGuid().ToString('N'))
npx playwright install chromium
npm run test:e2e
```

Remove the temporary SQLite file after the run. The browser preparation script
recreates only that guarded test database; never point it at a development,
staging, or production database.

For JWT API testing, `POST /api/login` with an account email and password to
receive an `access_token`. Send it as `Authorization: Bearer <access_token>` to
the protected `/api/programs` endpoints (`GET`, `POST`, `PUT /{id}`, `DELETE /{id}`).
The local/testing seed includes `Program A` as a sample record.

GitHub Actions also runs the test suite against MySQL 8 and verifies the
frontend production build and Chromium browser suite on pushes and pull requests.

## Staging and production readiness

The repository does not configure or prove cloud backups, restore drills,
monitoring/alerts, TLS, secret storage, or deployment rollback. Follow the
[staging and release runbook](docs/production-staging-runbook.md) using an
isolated staging database before any production rollout.

Billing defaults are configurable, but are not legal/accounting approval:
new bookings default to IDR, 10% tax, a 30% deposit, payment due one day
before check-in, and full-refund eligibility until two days before check-in.
The bundled hotel identity/location is in Italy, and historical bookings are
preserved as USD; prices are not converted automatically. Confirm the legal
hotel identity, currency, tax/fees, rates, and invoice policy before real use.

## Sample data

In `local` and `testing` environments, `php artisan db:seed` imports the bundled
data from `ProjectPW/database/seeders/data/db.json`. The importer can be run
again safely; it does not overwrite existing records with matching source IDs.

The local demo admin is `admin@example.com` / `Admin123!`. Demo credentials are
for local development only and must never be used in production.

Guest booking requests require an available physical room of the chosen type
for the requested dates. Pending requests do not reserve rooms; an administrator
must assign a room and confirm a booking. Guests can edit pending requests and
cancel pending bookings at any time, or confirmed bookings before check-in. Administrators can
record offline payments as cash or bank transfer; the app does not process
card payments. Editing a pending request resets any recorded payment to unpaid
so the hotel can reconcile it. Booking notification emails use Laravel's `log`
mailer locally and are written to the application log rather than delivered.
They are queued for retry; ensure a worker is running for notifications to be
processed.

The bundled sample contains a room marked `occupied`. Add or mark a room
`available` in the admin dashboard before testing guest availability requests.

## Team notes

- Do not commit `.env`, database credentials, or generated secrets.
- `composer.lock` and `package-lock.json` are committed; use `composer install`
  and `npm ci` so every teammate gets the locked dependency versions.
- The Laravel application is under `ProjectPW/`; this root README is the
  canonical setup guide.

## Troubleshooting

- `php artisan test` is not recognized: install all Composer dependencies with
  `composer install` (do not use `--no-dev` for development).
- `vite` is not recognized: run `npm ci` from `ProjectPW/`.
- `No application encryption key`: run `php artisan key:generate`.
- `Unknown database` or `Access denied`: start MySQL and check the `DB_*` values
  in your local `.env`.
- Do not commit `.env`; it contains machine-specific settings and secrets.
