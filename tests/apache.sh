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
mkdir -p "$dir"/{db/backups,sessions,src,httpdocs}
cp .htaccess "$dir/"
cp httpdocs/.htaccess "$dir/httpdocs/"
for path in .env db/data db/backups/data sessions/data src/data httpdocs/index.php httpdocs/ops.css; do
  echo fixture > "$dir/$path"
done
cat > "$dir/server.conf" <<CONF
ServerRoot "$dir"
ServerName localhost
PidFile "$dir/apache.pid"
ErrorLog /dev/stderr
LoadModule mpm_event_module "$modules/mod_mpm_event.so"
LoadModule authz_core_module "$modules/mod_authz_core.so"
LoadModule rewrite_module "$modules/mod_rewrite.so"
<Directory "$dir">
  Options FollowSymLinks
  AllowOverride FileInfo
  Require all granted
</Directory>
Listen 127.0.0.1:18481
Listen 127.0.0.1:18482
<VirtualHost 127.0.0.1:18481>
  DocumentRoot "$dir"
</VirtualHost>
<VirtualHost 127.0.0.1:18482>
  DocumentRoot "$dir/httpdocs"
</VirtualHost>
CONF
"$server" -X -f "$dir/server.conf" &
pid=$!
check() {
  status=$(curl --noproxy '*' -sS --retry 3 --retry-connrefused -o /dev/null -w '%{http_code}' "http://127.0.0.1:$1")
  [[ "$status" == "$2" ]] || { echo "$1 got $status, expected $2"; exit 1; }
}
for path in .env db/data db/backups/data sessions/data src/data; do check "18481/$path" 403; done
for path in flights acars settings ops.css index.php; do check "18482/$path" 200; done
