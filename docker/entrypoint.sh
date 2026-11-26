#!/bin/sh
set -eu

php /app/bin/migrate.php
php /app/bin/ensure-admin.php
unset INITIAL_ADMIN_PASSWORD INITIAL_ADMIN_USERNAME
exec "$@"
