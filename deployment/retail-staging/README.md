# Retail staging: isolated new deployment

User authorization, 24 November 2026: upload this platform and create three new
empty test databases. Existing hosted applications, database credentials and data
are excluded. A GitHub push is unnecessary for this direct SSH/SFTP release.

Assigned domain: `https://retail-platform.dr-bike.shop`.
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
