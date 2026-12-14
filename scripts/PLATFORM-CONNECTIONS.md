# Platform connection checks

The backend and admin app can roll out independently. An updated client sends
`X-Store-Bootstrap: 1` on switch and profile requests. It uses the existing
bootstrap and settings routes when the server omits the new fields. No schema
change is required. Support sessions retain their separate audited reads.

## Expected request counts

For a fresh, successful single-shop restore without invitations or retries,
compare the following calls before the dashboard loads.

| Request | Previous | Updated |
| --- | ---: | ---: |
| Central profile | 1 | 1 |
| Store list | 1 | 1 |
| Switch | 1 | 1 |
| Branding bootstrap | 1 | 0 |
| Shop profile | 1 | 1 |
| Shop settings | 1 | 0 |

This path typically opens eight MySQL connections before the change and five
after it. A prompt admin dashboard load can also reuse the settings and UI
preferences once per lease for up to 30 seconds. Manual refresh still queries
the server. The standard attendance clock should use one central connection
and one store connection across both transactions. These are estimates for
successful connections, excluding other app activity.

## Measure on the host

Look for `platform.mysql_connections` at info level in the Laravel log.
`PLATFORM_CONNECTION_SAMPLE_PERCENT` defaults to 1 for normal HTTP requests.
For a short controlled comparison set it to 100, refresh configuration using
the normal release procedure, then restore the original value. Failed opens
and requests opening more than two connections are always reported. Only the
Laravel MySQL connector in platform HTTP mode is instrumented.

Group by route template, method and status. Compare opens and failures for
the same user flow and device count. The timestamp is when the request
finished. Compare peak rates separately against the hosting limit log, which
also counts background jobs, direct PDO and other apps on the same account.

Check store switching, fast foreground returns, return after five minutes,
manual settings refresh, signed image loading and a clock heartbeat. Confirm
that a revoked grant stays rejected and a duplicate upload does not add a
second attendance record. Keep the normal grant checks and store locks enabled.
