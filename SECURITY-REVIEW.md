# Security Review

Date: 2026-12-17
Client dashboard follow-up: 2026-12-21

This review identified high-confidence authorization and sensitive-data exposure issues. The findings are reported for remediation and do not include code fixes.
The client dashboard follow-up added browser-side evidence to findings 6 and 7, and identified finding 10.

| # | Severity | File | Lines | Vulnerability | Confidence |
|---|----------|------|-------|---------------|------------|
| 1 | CRITICAL | ihc-system/php/post-payment.php | 20-29 | Payment posting has no authentication or authorization; the endpoint accepts a contract ID, amount, date, and caller-controlled posted-by identity. | 10/10 |
| 2 | HIGH | ihc-system/php/api_portal_account.php | 31-43, 65-74 | A caller can replace a buyer portal password using only a known email address, with no current password, reset token, session, or staff authorization. | 10/10 |
| 3 | HIGH | ihc-system/php/api_admin.php | 239-242, 250-282 | Staff administration trusts caller-supplied actor identity and role, enabling staff account impersonation and unauthorized account changes. | 9/10 |
| 4 | HIGH | ihc-system/php/api_import.php | 162-169, 1012-1016 | Excel import authorization relies on caller-supplied officer identity and role, allowing identity impersonation and unauthorized import operations. | 9/10 |
| 5 | MEDIUM | ihc-system/php/api_bank_rates.php | 91-140 | Any unauthenticated caller can update financing-bank rates through the public update action. | 10/10 |
| 6 | HIGH | ihc-system/php/api_client.php; ihc-system/html/client-dashboard.html | api_client.php 119-127; client-dashboard.html 469-480, 531-532 | The client ledger exposes financial and property details after only caller-supplied email and contract-ID checks, without server authentication or ownership validation. The dashboard reads those identity values from editable localStorage. | 10/10 |
| 7 | HIGH | ihc-system/php/api_soa.php; ihc-system/html/client-dashboard.html; ihc-system/js/soa.js | api_soa.php 148-156; client-dashboard.html 969-972; soa.js 414-422 | SOA documents and summaries are returned using a contract reference and caller-supplied actor fields without server-side session or ownership validation. | 9/10 |
| 8 | MEDIUM | ihc-system/backend/server.js; ihc-system/backend/reminders-route.js | server.js 34-38; reminders-route.js 5-13 | Node reminder and receipt endpoints allow unrestricted CORS and unauthenticated arbitrary email/SMS dispatch. | 9/10 |
| 9 | MEDIUM | ihc-system/php/api_holding_reservation.php | 278-297, 859-942 | Holding and reservation mutations trust caller-supplied actor identity and lack server-session role enforcement. | 9/10 |
| 10 | MEDIUM | ihc-system/html/client-dashboard.html | 10 | Loads Lucide from a mutable `@latest` CDN URL without a pinned version or Subresource Integrity, allowing a compromised or changed upstream script to execute in the application origin. | 9/10 |

## Recommended first remediation

1. Implement server-side PHP sessions or signed service credentials and derive user identity and role from the server.
2. Protect all staff, import, payment, bank-rate, holding/reservation, and SOA mutations with authorization checks.
3. Require client authentication before exposing ledger or SOA data.
4. Authenticate Node service-to-service calls and restrict CORS to trusted IHC origins.
5. Replace public password-reset/password-change endpoints with short-lived, single-use reset tokens and audited approval workflows.
6. Pin or locally vendor third-party scripts, add Subresource Integrity where applicable, and deploy a restrictive Content Security Policy.
