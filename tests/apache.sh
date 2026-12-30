#!/usr/bin/env bash
# Run from the repository root with an Apache 2.4 binary and its module directory.
set -eu
server=${APACHE_BIN:-apache2}
modules=${APACHE_MODULES:-/usr/lib/apache2/modules}
dir=$(mktemp -d)
pid=
cleanup() {
  if [[ -n "$pid" ]]; then kill "$pid" 2>/dev/null || true; wait "$pid" || true; fi
  rm -rf "$dir"
}
trap cleanup EXIT
mkdir -p "$dir"/{data/backups,sessions,src,tests/nested,httpdocs}
cp .htaccess "$dir/"
cp httpdocs/.htaccess "$dir/httpdocs/"
for path in .env data/state data/backups/state sessions/data src/data tests/regression.php tests/nested/data httpdocs/index.php httpdocs/ops.css; do
  echo fixture > "$dir/$path"
done
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=localhost -addext subjectAltName=IP:127.0.0.1 \
  -keyout "$dir/key.pem" -out "$dir/cert.pem" 2>"$dir/openssl.log"
cat > "$dir/server.conf" <<CONF
ServerRoot "$dir"
ServerName localhost
PidFile "$dir/apache.pid"
ErrorLog /dev/stderr
LoadModule mpm_event_module "$modules/mod_mpm_event.so"
LoadModule authz_core_module "$modules/mod_authz_core.so"
LoadModule ssl_module "$modules/mod_ssl.so"
LoadModule headers_module "$modules/mod_headers.so"
LoadModule rewrite_module "$modules/mod_rewrite.so"
<Directory "$dir">
  Options FollowSymLinks
  AllowOverride FileInfo
  Require all granted
</Directory>
Listen 127.0.0.1:18481
Listen 127.0.0.1:18482
Listen 127.0.0.1:18483 https
<VirtualHost 127.0.0.1:18483>
  DocumentRoot "$dir/httpdocs"
  SSLEngine on
  SSLCertificateFile "$dir/cert.pem"
  SSLCertificateKeyFile "$dir/key.pem"
</VirtualHost>
<VirtualHost 127.0.0.1:18481>
  DocumentRoot "$dir"
</VirtualHost>
<VirtualHost 127.0.0.1:18482>
  DocumentRoot "$dir/httpdocs"
</VirtualHost>
CONF
"$server" -X -f "$dir/server.conf" &
pid=$!
sleep 0.3
kill -0 "$pid"
check() {
  status=$(curl -D "$dir/headers" --noproxy '*' -sS --retry 3 --retry-connrefused -o /dev/null -w '%{http_code}' "http://127.0.0.1:$1")
  if grep -qi "^Strict-Transport-Security:" "$dir/headers"; then exit 1; fi
  [[ "$status" == "$2" ]] || { echo "$1 got $status, expected $2"; exit 1; }
}
for path in .env data/state data/backups/state sessions/data src/data tests/regression.php tests/nested/data; do check "18481/$path" 403; done
check "18481/tests/" 403
for path in flights acars pireps settings vamsys VAMSYS ops.css index.php; do check "18482/$path" 200; done
curl --noproxy '*' -fsS --cacert "$dir/cert.pem" -D "$dir/headers" -o /dev/null https://127.0.0.1:18483/ops.css
grep -qx 'Strict-Transport-Security: max-age=31536000' <(tr -d '\r' <"$dir/headers")
