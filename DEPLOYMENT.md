# Railway deployment

Backend is PHP 8.4 + Apache + MySQL. The Railway service builds from `Dockerfile`; `.railway/railway.ts` manages service configuration through the Railway CLI. Set the service root directory to `backend`.

Run `npm install` before `railway config plan` or `railway config apply`; `package.json` provides the Railway IaC SDK. The IaC file leaves service variables unmanaged, so keep runtime variables and secrets in Railway.

## Railway services

1. Create a MySQL service in the same Railway project and environment as the API.
2. Create the API service from this repository. Set its root directory to `backend`.
3. Add a Railway Volume to the API service with mount path `/data`.
4. Set the variables below on the API service. Use Railway reference variables for the MySQL values, such as `${{MySQL.MYSQLHOST}}` (replace `MySQL` with the exact database service name).

| Variable | Value |
| --- | --- |
| `DB_HOST` | `${{MySQL.MYSQLHOST}}` |
| `DB_PORT` | `${{MySQL.MYSQLPORT}}` |
| `DB_NAME` | `${{MySQL.MYSQLDATABASE}}` |
| `DB_USER` | `${{MySQL.MYSQLUSER}}` |
| `DB_PASSWORD` | `${{MySQL.MYSQLPASSWORD}}` |
| `PAYMENT_PROOF_DIR` | `/data/payment-proofs` |
| `APP_ALLOWED_ORIGINS` | Exact HTTPS origin(s) for Flutter Web, comma-separated; omit if only native clients |
| `APP_PUBLIC_URL` | Optional custom public URL override; otherwise backend uses Railway's `RAILWAY_PUBLIC_DOMAIN` |
| `MIDTRANS_SERVER_KEY` | Midtrans Sandbox server key until production activation |
| `MIDTRANS_IS_PRODUCTION` | `false` until production activation |
| `RAJAONGKIR_API_KEY` | Server-side RajaOngkir/Komerce key |
| `FIREBASE_WEB_API_KEY` | Firebase web API key used for server-side ID-token lookup |

Do not expose MySQL with a public TCP proxy for normal app traffic. Keep database credentials and payment keys in Railway variables, never Flutter build defines or source control. Review active Railway variables before sharing access to the project.

## Database initialization

Import `rupa_rempah.sql` once into the Railway MySQL database before the API health check can pass. Use a trusted MySQL client or admin tool and Railway's MySQL connection values. If importing from outside Railway requires public TCP access, enable it only for the import window, then disable it. The SQL includes initial product rows; do not import it again into a database with real sales because it can duplicate seed products.

Create the first admin account from a Railway shell in the API service, where private MySQL networking is available. Set `ADMIN_FULL_NAME`, `ADMIN_USERNAME`, and `ADMIN_PASSWORD` only for that shell session, run `php /opt/backend/scripts/create_admin.php`, then clear the variables. The script is outside the web document root and refuses duplicate usernames.

## Payment setup

The public API health route is `/api/health.php`. Set Midtrans Dashboard's Payment Notification URL to `https://<api-public-domain>/api/midtrans.php?action=notification`. The endpoint verifies Midtrans `signature_key`, checks amount against the stored sale, and applies repeated notifications idempotently. Configure a separate notification URL for Sandbox and Production credentials.

Keep `MIDTRANS_IS_PRODUCTION=false` while validating Sandbox. For live payments, first obtain Midtrans production activation and production Server Key, then set the production key and `MIDTRANS_IS_PRODUCTION=true` together. The RajaOngkir/Komerce key must also be valid for the intended account and service plan. ShopeePay's finish callback uses `APP_PUBLIC_URL` when set, otherwise it builds the URL from Railway's `RAILWAY_PUBLIC_DOMAIN`.

## Flutter client

Build clients with the deployed API base URL, ending in `/api`:

```powershell
flutter build apk --dart-define=API_BASE_URL=https://<api-public-domain>/api
```

For Flutter Web, put the exact frontend origin in `APP_ALLOWED_ORIGINS`, including scheme and port when present. Android and desktop native requests do not use browser CORS.

## Operations and release checks

- Railway health check uses `/api/health.php`, which checks database connectivity.
- Uploaded proof files live on `/data`; enable Railway volume backups and periodically verify restore procedures. Database backups are separate and must also be enabled.
- Keep the API on HTTPS. Restrict admin access, use unique passwords, and rotate any credential that was ever committed or shared.
- Review deployment logs for PHP/Apache startup errors. Never enable `display_errors` in production; container PHP config sends errors to stderr.
- Before live traffic, validate registration/login, admin authorization, products, sales, proof upload/download, Firebase sign-in, shipping lookup, sandbox payments, and signed payment notifications.
- This repository has no automated database migration system. Apply future schema changes through a reviewed migration process with a verified backup; do not use the seed SQL as a recurring deploy command.
