#!/usr/bin/env bash
set -euo pipefail

repo=$(cd -- "$(dirname -- "$0")/.." && pwd)
port=${SMOKE_HTTP_PORT:-18388}
db_port=${SMOKE_DB_PORT:?Set SMOKE_DB_PORT to the TCP port of a disposable MariaDB database}
for value in "$port" "$db_port"; do
    if [[ ! $value =~ ^[1-9][0-9]{0,4}$ ]] || (( value > 65535 )); then
        echo "Invalid TCP port: $value" >&2
        exit 1
    fi
done

apache=${SMOKE_APACHE:-/usr/sbin/apache2}
modules=${SMOKE_APACHE_MODULES:-/usr/lib/apache2/modules}
php_module=${SMOKE_APACHE_PHP_MODULE:-$modules/libphp8.3.so}
mime_types=${SMOKE_APACHE_MIME_TYPES:-/etc/mime.types}
web_user=$(id -un)
web_group=$(id -gn)
if (( EUID == 0 )); then
    web_user=nobody
    web_group=$(id -gn "$web_user")
fi

work=$(mktemp -d)
web_pid=
cleanup() {
    local status=$?
    if [[ -n $web_pid ]]; then
        kill "$web_pid" 2>/dev/null || true
        wait "$web_pid" 2>/dev/null || true
    fi
    if (( status != 0 )); then
        for log in "$work"/apache*.log; do
            if [[ -f $log ]]; then
                tail -n 60 "$log" >&2
            fi
        done
    fi
    rm -rf -- "$work"
}
trap cleanup EXIT

site=$work/site
mkdir -p "$site" "$work/sessions"
cp -a "$repo"/{app,assets,config,kernel,index.php,.htaccess,favicon.ico} "$site/"
mkdir -p "$site/runtime"
if [[ -f $repo/vendor/autoload.php ]]; then
    cp -a "$repo/vendor" "$site/"
else
    cp "$repo"/{composer.json,composer.lock} "$site/"
    composer --working-dir="$site" install --no-dev --no-interaction --prefer-dist
fi
if [[ -e $site/kernel/Install/Lock ]]; then
    echo 'The smoke test requires a fresh checkout without an installation lock.' >&2
    exit 1
fi
chmod 755 "$work"
if (( EUID == 0 )); then
    chown -R "$web_user:$web_group" "$site" "$work/sessions"
fi

cat > "$work/httpd.conf" <<EOF
ServerRoot "$work"
ServerName 127.0.0.1
Listen 127.0.0.1:$port
PidFile "$work/httpd.pid"
ErrorLog "$work/apache-error.log"
LoadModule mpm_prefork_module "$modules/mod_mpm_prefork.so"
<IfModule !unixd_module>
    LoadModule unixd_module "$modules/mod_unixd.so"
</IfModule>
LoadModule authz_core_module "$modules/mod_authz_core.so"
LoadModule dir_module "$modules/mod_dir.so"
LoadModule mime_module "$modules/mod_mime.so"
LoadModule rewrite_module "$modules/mod_rewrite.so"
LoadModule setenvif_module "$modules/mod_setenvif.so"
LoadModule php_module "$php_module"
User $web_user
Group $web_group
TypesConfig "$mime_types"
DirectoryIndex index.php
DocumentRoot "$site"
<Directory "$site">
    Options FollowSymLinks
    AllowOverride FileInfo
    Require all granted
    php_value session.save_path "$work/sessions"
    <Files "index.php">
        SetHandler application/x-httpd-php
    </Files>
</Directory>
EOF

"$apache" -t -f "$work/httpd.conf"
"$apache" -DFOREGROUND -f "$work/httpd.conf" >"$work/apache-start.log" 2>&1 &
web_pid=$!
base=http://127.0.0.1:$port
request() {
    local path=$1 code
    shift
    code=$(curl --noproxy '*' --silent --show-error --fail --max-time 45 \
        --output "$work/response" --write-out '%{http_code}' "$base$path" "$@") || {
        echo "Request failed for $path (HTTP $code)" >&2
        return 1
    }
    if [[ $code != 200 ]]; then
        echo "Expected HTTP 200 for $path, received $code" >&2
        return 1
    fi
}
page() {
    request "$1"
    if ! grep -Fq -- "$2" "$work/response"; then
        echo "Expected page element $2 at $1" >&2
        return 1
    fi
    echo "OK $1"
}
json() {
    php "$repo/tests/smoke-assert.php" "$1" "$work/response"
}

db_args=(
    --data-urlencode 'host=127.0.0.1'
    --data-urlencode "port=$db_port"
    --data-urlencode 'database=acg_smoke'
    --data-urlencode 'username=acg_smoke'
    --data-urlencode 'password=Smoke-Database-1234'
    --data-urlencode 'prefix=acgsmoke_'
)
admin_args=(
    --data-urlencode 'email=smoke@example.test'
    --data-urlencode 'nickname=Smoke Admin'
    --data-urlencode 'login_password=Smoke-Admin-1234'
)

for (( attempt=0; attempt<10; attempt++ )); do
    if curl --noproxy '*' --silent --output /dev/null --connect-timeout 1 --max-time 2 "$base/install/step"; then
        break
    fi
    kill -0 "$web_pid"
    sleep 1
done
page /install/step 'id="boot"'
request /install/env --data ''
json environment
request /install/testDatabase "${db_args[@]}"
json database
request /install/submit "${db_args[@]}" "${admin_args[@]}"
json installed
test -f "$site/kernel/Install/Lock"
php "$repo/tests/smoke-assert.php" storage "$site/config/database.php" "$db_port"
request /install/submit "${db_args[@]}" "${admin_args[@]}"
json locked
page / 'class="row item-list"'
page /user/index/query 'name="keywords"'
page /admin/authentication/login 'id="lk-form"'
