# IHC Collection System

Web-based collection and account management system for **Imperial Homes Corporation**: contract and
installment tracking, payment posting with automatic OR numbers, statements of account (SOA), holding
and reservation fees, prospect clients, Excel imports, dues/aging reports, and manual email/SMS
reminders.

The system runs on plain **XAMPP** (Apache + PHP + MySQL) with a small **Node.js** service for email
and SMS.

## Stack

| Part | Technology |
| --- | --- |
| Frontend | Static HTML, CSS and vanilla JavaScript (no bundler, no build step) |
| API | PHP 8.2 on Apache, MySQL/MariaDB |
| Reminders | Node.js 18+ / Express, Nodemailer (SMTP), Semaphore (SMS) |
| Data | MySQL database `ihc`, shared by the PHP and Node halves |

## Requirements

- XAMPP with Apache and MySQL/MariaDB running
- PHP 8.2+ with PDO MySQL
- Node.js 18+ (only needed for the reminder/receipt service)
- Excel workbooks are read in the browser with SheetJS 0.18.5 (loaded from a CDN)

## Quick start

1. Clone the repository into the XAMPP web root so the paths below resolve:

   ```
   C:\xampp\htdocs\IHC
   ```

2. Create the database and load the schema. Either import a dump from `ihc-system/database/`, or run
   the migrations in order:

   ```
   ihc-system/backend/migrations/001_init_schema.sql
   ihc-system/backend/migrations/002_...sql
   ...
   ihc-system/backend/migrations/017_account_classification_ihc.sql
   ihc-system/backend/migrations/018_payment_lookup_indexes_ihc.sql
   ```

   The PHP endpoints also self-heal the tables they need (bank rates, holding/reservation fees,
   prospect clients, account classification) on first use.

3. Start **Apache** and **MySQL** from the XAMPP control panel.

4. Open the login page:

   ```
   http://localhost/IHC/ihc-system/log%20in.html
   ```

   The file name contains a space (`log in.html`) and must be URL-encoded as `%20`.

5. Optional — start the reminder service:

   ```
   cd ihc-system/backend
   npm install
   npm start        # http://localhost:3000
   ```

   It reads its configuration from `ihc-system/backend/.env` (see [Configuration](#configuration)).
   Copy an existing `.env` and replace the values; never commit that file.

## Entry points

| Page | URL |
| --- | --- |
| Login | `http://localhost/IHC/ihc-system/log%20in.html` |
| Admin dashboard | `http://localhost/IHC/ihc-system/html/admin-dashboard.html` |
| Clerk dashboard | `http://localhost/IHC/ihc-system/html/clerk-dashboard.html` |
| Client portal | `http://localhost/IHC/ihc-system/html/client-dashboard.html` |
| PHP API base | `http://localhost/IHC/ihc-system/php/` |
| Node service | `http://localhost:3000` |

## Demo logins

Seeded by `backend/migrations/003_client_accounts_ihc.sql` and
`backend/migrations/004_staff_accounts_ihc.sql`:

| Role | Email | Password |
| --- | --- | --- |
| Admin | `admin@ihc.com` | `admin123` |
| Inventory admin | see the Staff modal in the admin dashboard | — |
| Clerk | `ana@ihc.com`, `mark@ihc.com`, `jessica@ihc.com` | `clerk123` |
| Client (offline demo seed) | `agajonadianne@gmail.com` | `client123` |
| Client (offline demo seed) | `jeremypaulcantalejo28@gmail.com` | `client123` |

Login is verified against MySQL (`ihc.officers`, `ihc.client_accounts`) and establishes an
HttpOnly PHP session cookie. `IHC_USER` in `localStorage` is display state only; protected PHP APIs
authorize the server session and its role/account access. If the server is unreachable,
`js/portal-store.js` can still render the local demo portal, but it cannot access protected server data.

## Project structure

```
IHC/
├── ihc-system/
│   ├── log in.html          # Login page (note the space in the filename)
│   ├── login.html           # Alias/redirect to the page above
│   ├── html/                # Role dashboards (admin, clerk, client)
│   ├── js/                  # Page logic, shared modules, offline store
│   ├── css/                 # Styles, including the printable SOA stylesheet
│   ├── php/                 # API endpoints (auth, admin, client, SOA, import, ...)
│   ├── backend/             # Node service, dotenv config, SQL migrations
│   ├── database/            # SQL dumps and the CMS schema
│   ├── docs/                # Runbooks and Excel templates
│   ├── img/                 # Logo and assets
│   ├── uploads/             # Runtime uploads (guarded by .htaccess)
│   └── AGENTS.md            # Detailed architecture and change notes
├── backend/                 # Node dependencies mirror (no application code)
└── imperial_homes/          # Placeholder directory
```

Deeper architectural notes live in `ihc-system/AGENTS.md`; read it before changing schedules,
payments or imports.

## Configuration

### PHP endpoints

Connections are created by `php/db-config.php` (`ihc_pdo()`). It defaults to local XAMPP
(`127.0.0.1`, database `ihc`, user `root`, empty password) and can be overridden with environment
variables:

| Variable | Default |
| --- | --- |
| `IHC_DB_DSN` | `mysql:host=127.0.0.1;dbname=ihc;charset=utf8mb4` |
| `IHC_DB_USER` | `root` |
| `IHC_DB_PASS` | *(empty)* |

### Node service (`ihc-system/backend/.env`)

| Key | Purpose |
| --- | --- |
| `DB_HOST`, `DB_USER`, `DB_PASS`, `DB_NAME` | MySQL connection used by the reminder service |
| `SMTP_HOST`, `SMTP_PORT`, `SMTP_USER`, `SMTP_PASS` | Outgoing mail |
| `EMAIL_FROM` | Sender address |
| `CLIENT_LOGIN_URL`, `CLIENT_DASHBOARD_URL` | Links embedded in emails; set to the deployed URLs |
| `ACKNOWLEDGEMENT_URL`, `ACKNOWLEDGEMENT_SECRET` | Signed acknowledgement links (the secret is required) |
| `REMINDER_TIMEZONE` | Defaults to `Asia/Manila` |
| `SEMAPHORE_API_KEY`, `SEMAPHORE_SENDER_NAME` | SMS; leave blank to disable the SMS channel |

## Common commands

```bash
# Reminder service (from ihc-system/backend)
npm install
npm start                 # Express service on port 3000

# One-off holding-fee expiration sweep (sends no notifications)
npm run reminders:run
```

## Behaviour worth knowing

- **No build, no tests, no lint, no CI.** Edit the files and reload the browser.
- Reminders are **manual only** — they are sent from the Admin/Clerk dashboard. Nothing sends payment
  reminders on a schedule; only holding-fee expiration maintenance runs automatically.
- `php/installment-schedule.php` is the single source of truth for installment schedules; every
  dashboard, payment and SOA path consumes it.
- Payments are written only by `php/post-payment.php` (regular payments) and
  `backend/db.php` (new contracts).
- Requirement: keep `backend/.env`, SQL dumps containing client data, and `node_modules/` out of
  version control.

## License

Internal project — Imperial Homes Corporation. Not for public distribution.
