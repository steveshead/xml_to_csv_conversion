#!/bin/sh
# Refuses to start a web-facing container that anyone could use, unless the
# deployer chose that on purpose.
set -e

case "$PUBLIC_ACCESS" in
  [Tt][Rr][Uu][Ee]|1|[Yy][Ee][Ss]|[Oo][Nn]) public=1 ;;
  *) public=0 ;;
esac

if [ -z "$APP_PASSWORD" ] && [ "$public" -eq 0 ]; then
  echo "ERROR: set APP_PASSWORD to the password visitors must enter," >&2
  echo "       or set PUBLIC_ACCESS=true to let anyone use the converter." >&2
  exit 1
fi

if [ "$public" -eq 1 ] && [ -z "$APP_PASSWORD" ]; then
  echo "WARNING: PUBLIC_ACCESS=true and no APP_PASSWORD: anyone who finds this address can use it." >&2
fi

# Delete expired converted files every minute, even when nobody visits.
(
  while :; do
    php /var/www/app/bin/cleanup.php || true
    sleep 60
  done
) &

exec "$@"
