#!/usr/bin/env sh

set -e

echo "Running one-time Laravel release tasks..."
php artisan config:clear
php artisan migrate --force

if [ "${HANDYPAY_PROVISION_ENABLED:-false}" = "true" ]; then
    echo "Running one-time HandyPay sandbox provisioning..."
    php artisan billing:provision-staging
fi

if [ "${RUN_STAGING_SEEDER:-false}" = "true" ]; then
    php artisan db:seed --class=StagingSeeder --force
fi

if [ "${RUN_ISOLATION_SEEDER:-false}" = "true" ]; then
    php artisan db:seed --class=TenantIsolationSeeder --force
fi

if [ "${RUN_PERMISSION_SEEDER:-false}" = "true" ]; then
    php artisan db:seed --class=PermissionSeeder --force
fi

echo "Laravel release tasks completed."
