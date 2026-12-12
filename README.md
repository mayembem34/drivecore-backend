# DriveCore backend

Laravel 13 / PHP 8.4 modular backend for the web ERP and Expo mobile app.
PostgreSQL is authoritative; Redis provides cache, queues, heartbeat and Horizon metrics.

## Implemented operational API

The machine-readable contract is [`public/openapi.json`](public/openapi.json).
All operational routes use `/api/v1`, JSON errors and permission checks. Lists use
Laravel resource pagination (25 records, ordered by ID). A user has one branch
restriction per company membership; `null` grants all branches in that company.
Only the interactive bootstrap command can create a platform administrator.

- Mobile: `POST /api/v1/auth/tokens`, then Bearer token. Tokens expire after seven days.
- Web: `GET /sanctum/csrf-cookie`, then `POST /api/v1/auth/login` with cookies and
  `X-XSRF-TOKEN`. Set explicit CORS origins and Sanctum stateful domains for the frontend.
- Profile/logout: `GET /api/v1/auth/me`, `POST /api/v1/auth/logout`.
- Companies, branches and new company users; customer and vehicle records.
- UTC reservations with half-open periods and per-vehicle transaction locks.
- Draft rental creation, controlled handover and return, odometer and inspection notes.
- Private PDF/JPEG/PNG uploads (10 MiB) and authorization-protected downloads.
- Append-only application audit events for writes and workflow transitions.

The role catalog includes the ten exact SRS roles (CEO, General Manager, Business
Accounts Manager, Operations Manager, Maintenance Manager, Finance Manager, Credit
Control Manager, HR/Admin Manager, Mechanic/Technician and System Administrator),
plus `driver` and the `company-admin`, `operations`, `finance`, `viewer` compatibility
aliases. Company and branch scope is independent of role. Drivers have assigned
rental/inspection/fuel access and driver/dispatch chat; mechanics have scoped workshop
access; HR cannot administer privileged accounts. There is no public registration.

The defined backend requirements through M16.5 include quotations/private PDFs,
SQL-sorted customer/vehicle statistics, messaging and per-user notifications,
invitation-only onboarding and password recovery, TOTP for web/mobile sign-in,
rate cards and digital inspections, preventive maintenance/fuel/components,
credit control and independent approvals, AR/AP, credit notes, bank reconciliation,
fixed assets/depreciation and financial statements, CRM leads, incident management,
contract amendments/deposits and purchase requisitions. See OpenAPI 0.8.0 for request
and response contracts, permission gates and canonical units.

Web and mobile logins for enrolled users return a five-minute `challenge_token`;
complete `POST /api/v1/auth/two-factor/challenge` before using a session or bearer token.
Direct-created users must rotate their initial password. Company policy may require
privileged users to enroll in TOTP before accessing business routes. Invitation tokens
are stored hashed and queued invitation notifications are encrypted. Set `FRONTEND_URL`
to the actual web frontend for invitation/reset links, configure `MAIL_*`, and keep the
queue worker running. Global role changes for existing multi-company accounts require
platform administration; accepting an invitation preserves compatible global roles.

Approvals reject self-decisions. Threshold-gated mutations require an independently
approved exact value and consume that decision once. Quotation discounts and purchase
orders also use the shared approval engine. A returned rental creates a draft invoice;
it is not financial closure. Financial values use integer minor units; stored distances,
fuel and weights use km, L and kg, with efficiency in L/100km.

The December 2026 consolidated requirements supersede the earlier milestone placeholders.
M17 is enterprise governance; M18–M20 cover CMMS, lease execution, settlement, commissions,
reporting, disposal, telematics and scanning, and are implemented separately. Offline synchronization and external-provider activation are separate work.
There is no destructive business-record delete API (personal/shared saved views can be deleted).

## Tests and CI

```sh
composer install
cp .env.example .env
php artisan key:generate
php artisan test --compact
vendor/bin/pint --dirty --format agent
```

PR and main CI runs the suite against SQLite and PostgreSQL 17, checks dependency
advisories and formatting, and verifies PostgreSQL/Redis connectivity. Manual deployment
runs that same CI first. This project has no branch-protection rules installed by this change.

## Existing Oracle server

The running stack is in `/opt/drivecore/infrastructure`; the source checkout is
`/opt/drivecore/backend`. Repository `deploy/` templates are synchronized there by
`.github/workflows/deploy-oracle.yml`. Server `.env` files are never copied from Git.
PostgreSQL/Redis have no published ports. Keep the public IP reserved before relying
on it long term. Environment `staging` uses one Horizon process.

The workflow is manual, main-only, serial, and deploys an exact selected commit. It
requires `DEPLOY_SSH_KEY` and verified `DEPLOY_KNOWN_HOSTS` repository secrets. It stops
workers, takes a mode-600 PostgreSQL dump, fast-forwards a clean checkout, builds PHP,
installs locked dependencies, migrates, seeds roles, checks dependencies, and recreates
services. Data volumes, credentials and document data persist. A deployment failure
may leave maintenance mode enabled; inspect the failed step and forward-fix it rather
than blindly rolling back database migrations. The dump's path is logged, not its contents.

After deploying, create the first administrator interactively on the VM:

```sh
cd /opt/drivecore/infrastructure
sudo docker compose exec app php artisan drivecore:bootstrap-admin YOUR_EMAIL --name="YOUR_NAME"
```

The password is prompted privately and must not be entered into Actions logs or chat.
The command refuses to run if a platform administrator exists. No example password is seeded.

## Trusted HTTPS on the temporary public IP

Allow OCI ingress TCP 443 (keep TCP 80 for ACME HTTP-01). Select **enable_https** when
manually running deployment. `deploy/enable-tls.sh` uses official Certbot 5.4 webroot
support for Let's Encrypt short-lived IP certificates, mounts certificates privately,
configures Nginx HTTPS, updates APP_URL and secure cookies, and installs a twice-daily
renewal timer. Its first issuance registers an ACME account and accepts Let's Encrypt's
subscriber agreement. References: https://letsencrypt.org/2026/03/11/shorter-certs-certbot.html

Authentication requires HTTPS by default. Only local test configuration disables it.
The HTTP health endpoint remains available. Do not send credentials over HTTP.

```sh
systemctl status drivecore-tls.timer
journalctl -u drivecore-tls.service
```

## Private object storage

The S3 adapter is installed. Until a provider is configured, documents use private local
storage and are served only through authorized controllers. For a private S3-compatible
bucket, set FILESYSTEM_DISK=s3, AWS_ACCESS_KEY_ID, AWS_SECRET_ACCESS_KEY,
AWS_DEFAULT_REGION, AWS_BUCKET, and optional AWS_ENDPOINT/AWS_USE_PATH_STYLE_ENDPOINT
in the server's private backend .env. Use a bucket-scoped principal and block public access.
Re-cache configuration and run `php artisan drivecore:check-storage`. The probe is
created and removed; existing local documents retain their recorded storage disk.
Bucket versioning/replication and backup of S3 object contents must be configured with
the provider. They are not covered by the local-document restic backup below.

## Off-server encrypted backups (prepared, not activated)

Copy `deploy/backup.env.example` to `/opt/drivecore/infrastructure/backup.env`, fill in
an off-server Restic repository and restricted provider credentials, and chmod 600.
Keep the Restic password separately recoverable; it is required to restore backups.
Run `bash /opt/drivecore/backend/deploy/backup.sh init` once for a new repository, then
`backup`, `snapshots` and `check`. These use an official pinned Restic image and encrypt
PostgreSQL dumps, private local documents and application configuration before upload.
Local predeployment dumps remain plaintext with restrictive permissions. No retention
pruning or automated backup schedule is enabled. Configure cadence after a successful
backup and restore drill. Backup consistency across DB/document writes requires a quiet
window or maintenance mode. Off-server backup success is recorded locally only after upload.

Restore into a separate disposable stack first: use Restic `restore SNAPSHOT --target PATH`,
inspect the PostgreSQL dump with `pg_restore --list`, restore it into a clean test database,
and restore document files and the original APP_KEY. Never restore over a live database
without a reviewed recovery plan. A full restore drill is not yet performed.

## Monitoring

- `/up`: framework liveness; `/api/v1/health`: API liveness.
- `/api/v1/readiness`: authorized DB/cache readiness (`companies.manage`).
- `php artisan drivecore:check --workers`: DB/cache plus scheduler/queue freshness.
- Scheduler records heartbeat and dispatches queue heartbeat every minute; stale workers
  generate warnings. Horizon snapshots every five minutes; dashboard is restricted to
  active platform administrators and HTTPS.
- Docker logs rotate at 10 MiB x 3 per container.

```sh
cd /opt/drivecore/infrastructure
sudo docker compose logs --tail=100 app worker scheduler
sudo docker compose exec app php artisan drivecore:check --workers
```

External uptime alerts, off-host log aggregation and backup-failure notifications still
need an external destination. Next.js deployment also needs the frontend repository/image;
this backend does not invent a frontend implementation or install Expo on the server.


### Company controls and native meetings (M16.5.6)

The API now supports company-scoped role permission overrides, safe company member
removal, company SMTP setup/testing and internal meeting records with native WebRTC
signaling. Run the normal migrations and `RolePermissionSeeder`; the seeder adds
`quotations.manage` to finance-manager defaults and leaves company overrides intact.
Roles remain global names, but effective permissions can differ by company. Send
`company_id` on company-specific requests; `auth/me` returns effective permissions
for each company. Requests spanning companies use their permission intersection.
Role resets restore the current canonical defaults. SMTP and role administration
require whole-company access. Deleted memberships revoke all account sessions,
but users with another company membership remain active. Historical user rows are
soft-deleted after the final membership removal and historical names are retained.

Meetings default to `webrtc_native`; clients create meetings, join signaling, poll
with their own peer ID and `after_id`, exchange offer/answer/ICE and leave. Heartbeat
at least every 15 seconds (2–5 seconds recommended); rejoin and renegotiate after
an expired peer. SDP/ICE queues expire after 60 seconds and polls return at most
500 signals. The recommended mesh size is six; this backend supplies signaling,
not media hosting, recording or an SFU. The frontend still implements WebRTC media
and screen-sharing controls. Drivers must be invited. External provider meetings
require an HTTPS join URL. Ended/cancelled rooms reject signaling.

Set `DRIVECORE_TURN_URLS` (comma-separated `turn:` / `turns:` URLs), username and
credential for an existing relay, or use `DRIVECORE_TURN_SECRET` for coturn REST
credentials valid for one hour. Restart workers/rebuild config after environment
changes. Without a relay, only public STUN is supplied; restrictive NAT/firewalls
may need TURN. No relay service is installed by this change.

Company email settings encrypt the SMTP password using APP_KEY and never return
it. Keep APP_KEY stable and backed up securely. Provider selections identify SMTP
configuration, not OAuth integrations; use a provider-approved app password or SMTP
credential. TLS requires STARTTLS, SSL uses implicit TLS, and none is explicit
plaintext mode. Public SMTP destinations are resolved and pinned for each transport
with certificate verification against the hostname; private/reserved IPs are rejected.
A fresh on-demand mailer prevents one company's configuration leaking to another.
Invitations and resends use their company settings; password resets accept optional
`company_id`, otherwise select the only company or fall back to global mail for
multi-company accounts. Disabled settings fall back to global mail. Queue workers
must run for invitations/resets. Testing sends synchronously to `to_email`, records
its result and confirms SMTP acceptance only; actual provider delivery must be
verified with the organisation's real credentials. Never commit those credentials.

### Enterprise governance (M17)

Run migrations and `php artisan db:seed --class=RolePermissionSeeder --force`. The upgrade
adds missing SOP approval types without replacing existing configured types or discount
bands. Pending legacy requests retain their original single-stage approver; new requests
snapshot their ordered stages. Admins can replace tiers per approval type through the
existing approval-thresholds endpoint. Ordinary discount bands and operational targets
remain configurable through company settings. Custom terms require Legal then GM review.

New companies default to privileged MFA enforcement; existing company choices are preserved.
The role directory exposes 20 active roles. Internal auditors retain read-only access and
external dealer engineers can change only assigned work orders.

The migration prices existing unbilled commitments and creates draft upfront invoices
for existing retail reservations that have not been handed over; active rentals remain active.
Customers require KYC clearance before booking/conversion/handover. Existing customers
start pending at rollout: credit control or Legal must attest the required individual or
corporate checklist and executed guarantor. Registry checks are recorded attestations.
Guarantor ID numbers are encrypted and visible only to credit control/Legal. Credit changes
requiring approval return HTTP 202 and apply only after the final independent stage.

Retail (zero payment terms) reservations hold capacity as `pending_payment` and create a
draft upfront invoice. Finance issues and receives payment using existing invoice APIs.
Create a draft rental to collect its deposit, then call reservation `confirm-payment`.
Confirmation and handover inspect actual invoice payments and held deposit, rather than
client-supplied payment flags. Upfront base charges are excluded from the return invoice.
Corporate booking exposure includes issued AR and existing unbilled reservation commitments.
Uncleared customers, credit holds/excess, expired vehicle compliance and unavailable
physical vehicles return HTTP 409. Compliance dates expiring today remain valid today.

The dashboard exposes five disjoint fleet buckets and physical availability; retired
vehicles are excluded. Compliance expiry output uses `d15`; `d14` remains a query alias.
Uploads with an expiry require an explicit document category. See OpenAPI 0.9.0 for the
request/response contract and failure responses. Frontend integration and production
deployment are separate from this backend change.

### Heavy equipment and enterprise maintenance (M18)

Run migrations and the normal role seeder. Digital asset fields now include engine hours,
primary meter, heavy-equipment categories, dealer responsibility and warranty dates.
Existing assets default to vehicle/km/internal workshop and existing parts default to
brand_new_oem; populate actual asset, warranty and part-condition data during rollout.
Compliance-only renewals accept partial/null values even while rented or reserved and
require vehicles.manage or documents.manage; they never change physical status or values.

Work orders default to the asset maintenance route. An internal repair on an external
dealer asset under warranty requires an authorized manager/system administrator, a reason
of at least ten characters, audit and GM/COO ratification notification. Generated PM and
incident orders use the same guard; start checks warranty again. Existing configured
repair-approval policies remain in force. Starting any order now requires LOTO verification
and tag number; completing any order requires all three RTS tests and planner/manager
names. This applies to existing open/in-progress orders too. Recorder identities/timestamps
are supplied by the server; sign-off names are staff attestations rather than verified
external e-signatures. A safety hold or active rental prevents asset release.

PM supports distance, calendar days and engine hours. Completion records current meters
and recomputes the next hour service. Repeated/concurrent generation for an open service
cycle returns 409. Yard checks apply to idle assets; daily checks require all nine named
items and supervisor sign-off. Critical failures create a tier-2 incident, hold the asset
and notify Maintenance/HSE. Passing a later check does not clear that incident. HSE defaults
include the existing inspection view/manage permissions; auditors/viewers remain read-only.
Company permission overrides are preserved. Assigned engineers/drivers retain asset scope.

Incidents expose four SLA tiers and operational timestamps. Deadlines use configured
tier-specific admin targets; unset targets remain unset. Breach escalation is evaluated
on incident writes, with computed breach status on reads. Critical RCA defaults to 48 hours
from occurrence, using the configured root_cause_analysis_hours value when supplied.
Critical incidents cannot close or downgrade until all five whys and corrective/preventive
actions are recorded. An omitted root-cause summary uses the fifth why. Completing a repair
while critical RCA is pending keeps the asset held; closing the RCA-complete incident can
release an otherwise safe asset with a completed RTS-certified repair. No recurring report
or SLA scan has been scheduled by this milestone.

Used/refurbished parts are rejected on writes and consumption, including legacy stock
explicitly marked that way. Current API contracts are in OpenAPI 0.11.0. Lease execution
and return settlement are covered below; M20 commissions, executive reporting and
telematics remain separate work.

### Lease execution, dispatch and return settlement (M19)

M19 uses the consolidated requirements, including the M20B clarifications: dispatch
accepts either customer + guarantor PNG e-signatures (`POST rentals/{id}/sign-contract`)
or a rental-linked `contract` document. Customer acknowledgement signatures on the
handover/return inspection are optional; supplied signatures need valid PNG bytes
and a signatory name. UTC contract/acknowledgement times and recorder IDs are captured
by the server. These are staff-recorded attestations, not a third-party identity or
cryptographic signature service.

Every new handover and return needs all eleven inspection booleans and a fuel reading.
All six critical checks must pass before dispatch. Assigned drivers must have valid
licence, medical and HSE dates, editable through the scoped user update endpoint by
existing user administrators or HR/HSE managers. HSE-only access cannot change user
roles, membership or activation. Shared multi-company driver credentials require a
platform administrator. Self-drive licence expiry is checked when recorded. Engine
hours cannot decrease; readings are required for hours assets and when handover
already recorded hours. Existing KYC, credit, payment and fleet safety gates still apply.

If inspection photos are required by company settings, all six distinct photo slots
must include capture time and latitude/longitude. Inline photos validate actual
JPEG/PNG/WebP bytes (2 MB each) and MIME consistency; document references must be
images linked to this exact rental/company/branch. Signatures are limited to 150 KB.
The authenticated rental PDF now contains contract, handover/return certificate,
photo metadata and settlement sections; it never fetches remote images.

Returns atomically create one draft settlement alongside the existing base-rental
draft invoice. Variances use booked days (ceiling, minimum one), meter differences,
fuel shortage and late hours (ceiling). Rate-card fields `daily_hours_limit`,
`excess_hours_rate_minor` and `fuel_shortage_pct_rate_minor` complement existing km
and late-hour prices. Administrators can set `return_settlement_defaults` through
company settings. New rentals freeze defaults plus agreed rate-card values in
`settlement_rate_snapshot`. Existing rentals without that snapshot use their agreed
rate-card snapshot plus current company defaults. Unset allowances are unlimited;
unset rates are zero. Prepaid fuel incurs no refill deduction. No demo fee amounts
are imposed. Populate agreed tariffs before using this settlement workflow.

Maintenance/Operations can PATCH damage estimates and a scoped work-order reference
while draft/rejected. Submission uses the existing four-role sequential approval
engine: Operations → Maintenance → Credit Control → General Manager; requester and
each stage approver must be independent. Final approval notifies Finance. Finance
finalization requires full approval and posts the specified balanced deposit/AR/
revenue/refund journal once. An excess balance creates an issued, zero-VAT, balance-only
invoice whose revenue is already in that journal. Corrections use approved credit
notes; direct void/repricing is blocked. This follows the specification's GL treatment;
base rental billing remains separate. Finalization records the approved refund as a
cash posting; it does not initiate a bank transfer. Legacy deposit changes are blocked
once a settlement exists.

Rollout requires migrations and verified driver/contract evidence before dispatch.
Existing inspection history is preserved without invented safety checks/photo metadata;
new safety columns are null on legacy rows. Previously returned rentals are not
backfilled with settlements. API contract: OpenAPI 0.11.0. M20 remains separate;
no periodic reports or jobs are activated by M19.
