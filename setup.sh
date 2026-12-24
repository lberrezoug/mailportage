#!/usr/bin/env bash
# Creates .env and the master key. Never overwrites an existing file.
set -euo pipefail
cd "$(dirname "$0")"
umask 077
if [ -e .env ] || [ -e secrets/master_key ]; then
  echo "Already set up: .env or secrets/master_key exists." >&2
  exit 1
fi
random() { od -An -tx1 -N"$1" /dev/urandom | tr -d ' \n'; }
docker build -q -f docker/Dockerfile --target runner -t mp-runner:local . >/dev/null
keys="$(docker run --rm --network none mp-runner:local keygen)"
mkdir -p secrets
echo "$keys" | awk '/^private/ {print $NF}' > secrets/master_key
cat > .env <<EOF
APP_NAME=MailPortage
APP_KEY=base64:$(head -c 32 /dev/urandom | base64)
APP_URL=http://127.0.0.1:8083
WEB_PORT=8083
# Used to display dates, for example Europe/Paris
APP_TIMEZONE=UTC
# true as soon as the service is behind HTTPS
SESSION_SECURE_COOKIE=false
# Exact address of the HTTPS reverse proxy as the web container sees it.
# "gateway" suits a proxy that runs on this machine.
MP_TRUSTED_PROXIES=gateway

MAIL_HOST=mail
MAIL_PORT=1025
MAIL_USERNAME=
MAIL_PASSWORD=
MAIL_FROM_ADDRESS=noreply@example.com

MP_MASTER_PUBLIC_KEY=$(echo "$keys" | awk '/^public/ {print $NF}')
MP_DB_SUPERUSER_PASSWORD=$(random 24)
MP_DB_OWNER_PASSWORD=$(random 24)
MP_DB_APP_PASSWORD=$(random 24)
MP_DB_ADMIN_PASSWORD=$(random 24)
MP_DB_RUNNER_PASSWORD=$(random 24)
EOF
echo "Created .env and secrets/master_key."
echo "Keep a copy of secrets/master_key apart from the database backups: without it, stored passwords are lost."
