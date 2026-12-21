# Daily payment-reminder automation

Payment reminders are currently sent manually from the Admin/Clerk dashboard.
The dashboard calls `POST /api/contracts/<id>/send-reminder`; actual email/SMS
attempts are written to `notifications_logs`. Importing or creating a contract
does not send a reminder.

`backend/cronJobs.js` retains `runDailyReminders()` and its canonical SOA queue
for compatibility, but this function is not scheduled automatically and
`run-reminders.js` does not invoke it. It now exits immediately unless
`AUTOMATIC_REMINDERS=true` is set, so an old scheduler entry, an import, or any
other accidental caller cannot create notification rows for every contract.
Do not enable it unless automatic reminders are intentionally re-enabled.

The retained queue uses the same `ihc_schedule()` allocator as the Clerk,
Admin, and Client dashboards, so an installment reminder uses the installment
amount and due date rather than the contract's original
`start_date`/`downpayment` fields. If re-enabled, each result is stored in
`ihc.notifications_logs`; each contract receives only one successful
`due_soon` email and one successful `due_soon` SMS per due date (so a
downpayment notice cannot suppress a later installment), while overdue
notices are limited to once per day (email only for now).

SMS goes through Semaphore (`backend/smsService.js`), a Philippine SMS
gateway (semaphore.co) delivering to Globe/Smart/Sun/DITO at about
PHP 0.56 per text — sign up free, grab your API key, and note that a
message costs one credit per 160 characters (the reminder text is ASCII
and bills as two segments). Phone numbers come from
`contracts.cellphone_number` (validated to E.164, sent in the local
`09XXXXXXXXX` form Semaphore documents). Set the `SEMAPHORE_*` values below
to enable it — while they are blank the SMS channel is skipped and email
continues alone. Dedup is per channel, so a failed email never suppresses
the SMS (and the other way around).

For a newly created contract, a clerk must now explicitly click the dashboard
reminder action; contract creation does not send an immediate reminder.

Set these values in `backend/.env` before running it:

```env
DB_HOST=127.0.0.1
DB_USER=root
DB_PASS=
DB_NAME=ihc
SMTP_HOST=smtp.example.com
SMTP_PORT=587
SMTP_USER=your-smtp-user
SMTP_PASS=your-smtp-password
EMAIL_FROM="Imperial Homes <billing@example.com>"
ACKNOWLEDGEMENT_SECRET=replace-with-a-long-random-secret
IHC_NODE_AUTH_SECRET=replace-with-the-same-random-secret-configured-for-PHP
REMINDER_TIMEZONE=Asia/Manila
# Comma-separated browser origins allowed to call this service
CORS_ALLOWED_ORIGINS=http://localhost,http://127.0.0.1
# Optional when the PHP API is not at the default XAMPP URL
PHP_API_BASE=http://localhost/ihc-system
# Semaphore SMS reminders (semaphore.co) — leave blank to disable SMS
SEMAPHORE_API_KEY=
SEMAPHORE_SENDER_NAME=
```

`IHC_NODE_AUTH_SECRET` must be a randomly generated secret of at least 32
characters and must match the value exposed to PHP as an Apache environment
variable. Do not put it in browser code or commit it. The PHP session endpoint
issues a five-minute signed token for Admin/Clerk sessions; the Node reminder,
receipt, and acknowledgement-polling routes reject requests without it.
`CORS_ALLOWED_ORIGINS` should list only the actual IHC browser origins; do not
use `*`.

Apply the schema updates once, then install packages from `backend/`:

```powershell
Get-Content .\migrations\002_reminder_automation_ihc.sql | C:\xampp\mysql\bin\mysql.exe -u root ihc
Get-Content .\migrations\005_holding_reservation_fees_ihc.sql | C:\xampp\mysql\bin\mysql.exe -u root ihc
Get-Content .\migrations\006_holding_fees_upgrade_legacy.sql | C:\xampp\mysql\bin\mysql.exe -u root ihc
npm install
```

Holding fee expiration remains scheduled independently of notifications.
`backend/cronJobs.js` runs `runHoldingFeeExpiration()` daily at 12:05 AM
`Asia/Manila` (and lazily on every `GET` to
`php/api_holding_reservation.php` / `php/api_admin.php` via
`expireStaleHolds()`). Rows with `status IN ('PENDING','PAID') AND
expiration_date < CURDATE()` become `EXPIRED`; with
`business_rules.holding_fee.expire_makes_available=1` the `property_units`
row flips `ON HOLD → AVAILABLE` (audited, never deleted). Automatic
holding-expiring email/SMS notices are disabled.

Admin holds dashboard (`php/api_admin.php?action=overview` →
`holdingSummary`/`expiringHolds`) and clerk holding fees pane
(`GET /php/api_holding_reservation.php?action=dashboard_summary`) both show
`Active Holds` / `Expiring Holds (7d)` / `Reserved Units` / `Pending Payments`
and the `Expiring Holds` list sorted nearest-first. Business rules
(`holding_fee.default_days=30`, `expire_makes_available`,
`convert_on_reservation`, `refundable`, `allow_direct_reservation`) are
editable via `POST /php/api_holding_reservation.php`
`action=business_rules_update` (admin UI).

## Windows Task Scheduler (holding-fee expiration only)

Create a task with a daily 12:05 AM trigger. Its action must be:

- **Program/script:** the full path to `node.exe` (find it with `(Get-Command node).Source`).
- **Add arguments:** `run-reminders.js`
- **Start in:** `C:\xampp\htdocs\IHC\ihc-system\backend`

The task runs the holding-fee expiration sweep then exits; it does not send
payment or holding-expiration reminders.

## Alternative: keep the Node service running

The Node service only handles HTTP requests by default. To make its built-in
scheduler run the holding-fee expiration sweep, set
`ENABLE_IN_PROCESS_CRON=true` in `backend/.env` and keep `npm start` running
continuously through a service manager. Do not combine this setting with the
Task Scheduler option.
