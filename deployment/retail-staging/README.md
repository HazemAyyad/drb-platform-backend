# Retail staging: isolated new deployment

User authorization, 24 November 2026: upload this platform and create three new
empty test databases. Existing hosted applications, database credentials and data
are excluded. A GitHub push is unnecessary for this direct SSH/SFTP release.

Assigned domain: `https://retail-platform.dr-bike.shop`.

Phase9 incremental updates use `deploy_runtime.py --release <private-manifest>`
as a read-only preview and `--apply` for the reviewed28-file update. It checks
the active release, gate checksum and each file against the base commit plus
recorded runtime patches. Files and metadata are backed up privately before
classes, routes and providers are promoted. It never reads or changes env,
uploads, dependencies or databases. Replaying the same update changes no files.

`runtime_operator.py` uploads a content-addressed PHP operator outside public_html.
Actions are `preflight`, `migrate`, `health`, `configure-fcm`, `devices` and
`push-test`. It validates the dedicated staging env, exact central schema/user,
claim identity and the two synthetic Store UUIDs before database work. Migration
adds only the Phase9 central migration after a full consistent central snapshot,
gzip/readback verification and checksum. Partial prior DDL stops for review.
Health runs require an empty runtime queue and check both shops with one bounded
worker, one execution each and cleared context. No scheduler or cron is changed.
FCM configuration accepts only the new doctor-bike-platform project over encrypted
stdin, enables the two scoped connections and three matching apps, and backs up
the env before enabling device registration. Global external delivery remains off;
`push-test --device-id <exact-id>` enables it only inside that one process and
executes only its exact new test run. Reports exclude credentials and FCM tokens.
Assigned document root:
`/home/u227071417/domains/dr-bike.shop/public_html/retail-platform`.
Private application root: `/home/u227071417/retail-platform-staging`.

`deploy_files.py` accepts SSH credentials through stdin and verifies the existing
known host. It permits only these two fixed new paths and preserves the existing
Hostinger `default.php`. Any other preexisting public content stops deployment.
Private scope marker, archive checksum, safe archive members, exclusive new file
creation and unique releases prevent accidental reuse of another application.

Only committed source is bundled. No env, SQL dump, database file, private key,
existing uploads, cache or source credentials are included. Composer runs inside
the unique release, with a private cache, `--no-dev --no-scripts --no-plugins`.
The application is not bootstrapped and no migrations, seeds, SQL or database
connections occur during this file deployment. The public front controller stays
closed (503), with a code-only `/deployment-health` endpoint and private-path 404s.

Activation is a separate step, after explicit validation of three newly created,
empty schemas with dedicated users. Never reuse Doctor Bike's env or user. The
shared Hostinger plan requires hPanel-created databases; the privileged automatic
`TenantDatabaseAllocator` is not an instruction to use an existing database admin
account. Manual preallocated credentials need a scoped bootstrap workflow before
activation; do not run the normal tenant allocation command against this host.

No local DB-backed test is used for deployment guards:

`seed_device_engagement.py` prepares the next Android campaign/inbox check. It
defaults to a database-read-only preview; `--apply` adds one clearly labelled
once-per-session campaign and three in-app notifications per synthetic customer,
in each of the two claimed preview tenants only. Targets are listing 1, Home and
a deliberately unavailable listing. No products, prices, stock, orders or existing
notifications are updated. It uses direct inserts without sending FCM, mail or jobs.
Release/scope/activation/central and tenant claims, seed markers and exact synthetic
customer emails are checked first. Each tenant has a store lock, a private validated
before-snapshot and a transaction. Replays preserve read state; changed/duplicate
fixtures stop the operator instead of being overwritten. A disabled QA campaign
is never silently reactivated. Five guarded RAM tests cover scope, rollback,
preview, changed data and replay in `DeviceEngagementFixturesTest`; no local saved DB.

Observed 24 November: preview found ten missing fixture rows per shop; apply added
campaign 1 and notifications 1..9 in each tenant. A second apply created zero rows.
`verify_device_engagement_https.py --access <private-file> --output <report>` passed
20 HTTPS checks for eligible campaigns, once-per-session display, UUID replay,
click, three correctly scoped inbox destinations, foreign-token rejection and
logout. It preserves notification read state and uses random QA visitors/sessions
for analytics events. No FCM/mail/jobs are sent. Android UI checks remain separate.

```powershell
$env:RETAIL_PHP_BINARY='C:/laragon/bin/php/php-8.3.33-Win32-vs16-x64/php.exe'
& C:/laragon/bin/python/python-3.13/python.exe -m unittest discover -s deployment/retail-staging -p test_deploy_files.py
Remove-Item Env:RETAIL_PHP_BINARY
```

These checks inspect archive boundaries and execute a standalone PHP gate with
throwing fake autoloaders, ensuring no application/database boot occurs while
configuration is pending. They do not prove migrations or live storefront flows.

The separate `check_databases.py` preflight selects only `u227071417_rp_central`,
`u227071417_rp_bike` and `u227071417_rp_tamayoz`, each with its identically named
dedicated user. Passwords come from a private file outside Git, travel through
encrypted stdin, and never enter command arguments or reports. It issues only
`SELECT DATABASE()` and `SHOW FULL TABLES`; all three were empty on 24 November.

`bootstrap_databases.py claim` rechecks all three before the first DDL. It claims
each new schema with a private manifest and matching identity row, creates a new
application key, and writes only the new release's private env. Resumption checks
all identities first; an unclaimed nonempty database stops the operation. The
`central` step runs only `platform:migrate --force` after verifying the selected
central connection. The public gate remains closed during both steps. The default
operational connection has no credentials. No database/user/grant creation,
privileged allocator, original env, generic seeder, drop/reset, worker or scheduler
is involved.

The `tenants` step accepts a separate private local file for NEW random synthetic
admin/owner accounts. It binds the two existing build-profile UUIDs to the exact
preallocated schemas, records the resource and operation centrally, checks the
identity inside `TenantExecution`, and runs `TenantMigrator` plus only
`TenantBaselineSeeder`. No product or business data is imported. Repeated runs
validate existing principals, profiles and membership identities before resuming.
The web gate stays closed; synthetic catalogs and HTTP activation follow later.

The `catalog` step requires the same private account file, with three newly
generated customer accounts per shop (retail, dual role and wholesale). It refuses
an already used tenant, inserts five clearly labelled synthetic products plus
code-generated DEMO image placeholders in tenant-private storage, and enables
only these preview settings. A committed seed-version marker prevents reseeding
or replacing data. Real Doctor Bike data, photos and credentials are never read.

The `activate` step verifies all migrations and preview markers, then exercises
the actual HTTP kernel before writing the activation marker. Checks include
startup, home/catalog, customer sessions, role selection, minimum quantities,
5/6/10/11 quantity pricing, quote/confirm/replay, pre-delivery cancellation/replay,
stock release and rejection of the other shop's token. All order effects are
confined to the synthetic tenants. It logs status/check names, never passwords or
tokens. Real HTTPS checks and phone installation are still separate evidence.

An inactive owned staging gate can be replaced using `deploy_files.py --previous`
with its exact prior release manifest. The public file checksum and htaccess must
match, no activation marker may exist, and only this platform's front controller
is replaced atomically after preserving its previous bytes privately. New source
and dependencies use a unique new release. Existing database claims survive this
code-only replacement; schema identities are revalidated before resumption.

The staging env explicitly enables the audited Phase 8 APIs while the outer gate
remains closed. These flags do not enable legacy APIs, workers, infrastructure
allocation, real shipping, email or Firebase integration. Catalog/settings seeding
and verified activation remain necessary before storefronts can be tested.

Run the six deployment/guard checks with `-B -m unittest discover` and
`-p 'test_*.py'`; they use no local database. The dotenv checks verify that special
characters in a password retain their exact value without booting Laravel.
The MySQL SQL compiler inspects the actual Phase 8 CREATE migrations with a
throwing PDO factory and catches identifiers over MySQL's 64-byte limit. It found
three oversized autogenerated FK names; explicit short names fix them. The
interrupted empty support-request table resumes additively with structure and FK
checks; no rows or tables are dropped. The targeted RAM-only support/review/image
suite passed 27 tests and 9,922 assertions after this fix.

Observed staging result, 24 November: three new empty schemas were claimed,
central migrations (6) and both tenant migration chains (455 each) completed,
and synthetic preview catalogs were created. Activation passed 68 internal HTTP
checks. `verify_https.py` then passed 77 real HTTPS checks; six subsequent link
checks validated bound product pages, private-path denials, and public assetlinks.
The rapid internal loop initially encountered PDO 2002/EPERM; pacing the harness
at 250ms and releasing request scopes completed all checks. Hosting limits and
normal application failure behavior were not changed. This is functional QA,
not load-test evidence.

`update_gate.py` updates only the hash-matched owned gate and release metadata,
preserving private previous copies. Private-path blocking is limited to roots and
hidden paths so the scoped `/api/platform/public/stores/<slug>/bootstrap` API is
not mistaken for the private `/bootstrap` directory. The one hidden-path exception
is the exact Android association endpoint, backed by a validated private document
containing only these two preview packages and their actual APK certificates.
`publish_app_links.py` verifies APK checksum, identity and apksigner certificates
before creating that document; it does not read a signing key. No original Doctor
Bike package or production certificate is associated with the staging domain.

Initial upload metadata fields such as `framework_booted=false` describe the
code-only upload operation. Current activation/HTTPS reports supersede those
historical flags. See `architecture/PHASE8_STAGING_DEPLOYMENT_REPORT_AR.md` for
verified runtime state and APK paths. Phone/Android OS association testing remains
pending; the two Debug build2 APKs are ready for that test.
