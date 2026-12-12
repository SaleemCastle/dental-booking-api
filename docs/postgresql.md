# PostgreSQL deployment

Migrations and database integrity guards support PostgreSQL, MySQL and SQLite. The GitHub Actions release workflow runs the suite against PostgreSQL 16.

For Render, use the existing Dockerfile (it installs `pdo_pgsql`) and set `DB_CONNECTION=pgsql` and `DATABASE_URL` to the Render PostgreSQL connection URL. Keep the URL in Render's environment settings. Set `APP_KEY` to a persistent Laravel application key and `APP_DEBUG=false`.

Set the Render web service's **Pre-Deploy Command** to `/usr/local/bin/release-laravel` ([Render pre-deploy commands](https://render.com/docs/deploys)). This runs migrations and any explicitly enabled one-time release seeders/provisioning before the new API starts. The API start command no longer runs migrations, so scaling or restarting API instances cannot race to migrate the same database. For multi-service releases, deploy the web service's pre-deploy step before deploying the scheduler worker; do not configure a second migration command on the worker.

Run one Render background worker from the same Dockerfile with Docker Command `php artisan schedule:work` ([Render Docker services](https://render.com/docs/docker)). Share the API's database and application environment variables with it. The worker runs the registered communications, conversation archive, and inventory expiry schedules. Do not run both a separate cron and `schedule:work` for the same application.

For local Docker Compose, `docker compose up --build` runs the one-shot `release` service before the API and scheduler services. The `scheduler` service runs `php artisan schedule:work` separately from the HTTP API. The release service is also where opt-in `RUN_STAGING_SEEDER`, `RUN_ISOLATION_SEEDER`, `RUN_PERMISSION_SEEDER`, or `HANDYPAY_PROVISION_ENABLED` tasks execute.

Existing invoices require `BILLING_LEGACY_CURRENCY` to contain their verified three-letter currency before the billing migration runs. Migrations refuse inconsistent tenant links and financial history; reconcile the affected records before retrying.

To run PostgreSQL tests, point `DB_CONNECTION=pgsql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD` at a dedicated, disposable test database, then run `vendor/bin/phpunit`. The tests rebuild its schema. With no database environment overrides, PHPUnit uses SQLite in memory.

The default suite requires `pdo_sqlite`. On Windows, if the SQLite DLL is installed but disabled in the CLI configuration, run `php -d extension=pdo_sqlite vendor/bin/phpunit`.
