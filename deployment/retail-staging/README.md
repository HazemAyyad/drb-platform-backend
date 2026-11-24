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
