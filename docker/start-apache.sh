#!/bin/sh
set -eu

port="${PORT:-8080}"
case "$port" in
    ''|*[!0-9]*) echo "PORT must be a numeric TCP port" >&2; exit 1 ;;
esac
if [ "$port" -lt 1 ] || [ "$port" -gt 65535 ]; then
    echo "PORT must be between 1 and 65535" >&2
    exit 1
fi

sed -i "s/8080/${port}/g" /etc/apache2/ports.conf /etc/apache2/sites-available/000-default.conf
a2dismod mpm_event mpm_worker >/dev/null 2>&1 || true
a2enmod mpm_prefork >/dev/null
mkdir -p /data/payment-proofs
chown www-data:www-data /data/payment-proofs
exec apache2-foreground
