#!/usr/bin/env bash
# Updates the audit shop "main" to another image on the same data. Names and port come from shop.conf.
# Usage: bash swap.sh IMAGE
set -euo pipefail; here=$(cd "$(dirname "$0")" && pwd); . "$here/shop.conf"; run=$here/runtime; n=${AUDIT_PROJECT:-$PROJECT}-main; port=${AUDIT_PORT:-$PORT}
docker rm -f $n-app >/dev/null 2>&1
docker run -d --name $n-app --network $n --cpus 3 --memory 1500m -p 127.0.0.1:$port:80 -v "$run/app.env:/run/ospos/app.env:ro" -v "$run/clock.so:/clock.so:ro" -v "$run/clock-main:/clock:ro" -e LD_PRELOAD=/clock.so -e CI_ENVIRONMENT=production -e FORCE_HTTPS=false -e MYSQL_HOST_NAME=mysql -e MYSQL_DB_NAME=ospos -e MYSQL_USERNAME=admin -e MYSQL_PASSWORD=pointofsale -e PHP_TIMEZONE=UTC "$1" >/dev/null 2>&1
for ((i=0;i<60;i++)); do [[ $(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:$port/login) == 200 ]] && { echo "now on $1"; exit; }; sleep 1; done; echo "The shop does not answer on $1"; exit 1
