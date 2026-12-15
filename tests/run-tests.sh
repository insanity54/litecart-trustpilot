#!/usr/bin/env bash
# Smoke-test runner: PHP lint + XML validation + harness against MariaDB
# with a local TLS stub standing in for api.trustpilot.com.
#
# Requires: php (curl + pdo_mysql), openssl, a reachable MariaDB, and root
# (to bind port 443, append to /etc/hosts and the CA bundle) — i.e. run it
# inside a container. Local Docker example:
#
#   docker network create lc-test
#   docker run -d --name lc-mariadb --network lc-test \
#     -e MARIADB_ROOT_PASSWORD=root -e MARIADB_DATABASE=litecart_test mariadb:11
#   docker run --rm --network lc-test --add-host api.trustpilot.com:127.0.0.1 \
#     -v "$PWD:/work" -e TP_DB_HOST=lc-mariadb php:8.2-cli bash /work/tests/run-tests.sh
#
# Env: TP_DB_HOST (default lc-mariadb), TP_DB_NAME, TP_DB_USER, TP_DB_PASS,
#      TP_TEST_DIR (default <repo>/tests/.tmp)

set -u
cd "$(dirname "$0")/.." || exit 1

TMP="${TP_TEST_DIR:-$PWD/tests/.tmp}"
mkdir -p "$TMP"
export TP_TEST_DIR="$TMP"
export TP_DB_HOST="${TP_DB_HOST:-lc-mariadb}"
export TP_DB_NAME="${TP_DB_NAME:-litecart_test}"
export TP_DB_USER="${TP_DB_USER:-root}"
export TP_DB_PASS="${TP_DB_PASS:-root}"

fail=0
for f in \
  public_html/includes/modules/jobs/job_trustpilot.inc.php \
  public_html/includes/boxes/box_trustpilot_reviews.inc.php \
  public_html/includes/templates/default.catalog/views/box_trustpilot_reviews.inc.php \
  tests/harness.php \
  tests/stub_server.php
do
  php -l "$f" || fail=1
done

php -r 'exit(simplexml_load_file("public_html/vmods/trustpilot_reviews_box.xml") ? 0 : 1);' \
  && echo "XML OK" || { echo "XML INVALID"; fail=1; }

[ "$fail" -eq 0 ] || exit 1

# Point api.trustpilot.com at the local stub (no-op if --add-host already did)
grep -q 'api\.trustpilot\.com' /etc/hosts 2>/dev/null \
  || echo '127.0.0.1 api.trustpilot.com' >> /etc/hosts 2>/dev/null || true

openssl req -x509 -newkey rsa:2048 -keyout "$TMP/key.pem" -out "$TMP/cert.pem" -days 2 -nodes \
  -subj "/CN=api.trustpilot.com" \
  -addext "subjectAltName=DNS:api.trustpilot.com" \
  -addext "basicConstraints=critical,CA:TRUE" >/dev/null 2>&1
cat "$TMP/cert.pem" >> /etc/ssl/certs/ca-certificates.crt

rm -f "$TMP/stub.ready" "$TMP/stub.log"
php tests/stub_server.php &
STUB_PID=$!
for _ in $(seq 1 50); do [ -f "$TMP/stub.ready" ] && break; sleep 0.2; done

php tests/harness.php
RC=$?
kill $STUB_PID 2>/dev/null
exit $RC
