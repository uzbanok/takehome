#!/bin/sh
set -e

# Ensure runtime dirs exist and are owned by the FPM worker user.
mkdir -p var/cache var/log
chown -R www-data:www-data var

# Warm the container cache with the real runtime env (build-time env is dummy).
if [ "${WARM_CACHE:-true}" = "true" ]; then
    su-exec www-data:www-data php bin/console cache:warmup --env="${APP_ENV:-prod}"
fi

# Optional one-shot migrations per deploy: RUN_MIGRATIONS=true
if [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
    su-exec www-data:www-data php bin/console doctrine:migrations:migrate \
        --no-interaction --allow-no-migration
fi

exec "$@"
