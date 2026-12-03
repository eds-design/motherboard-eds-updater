#!/usr/bin/env bash
set -euo pipefail
# Usage: bash eds-updater/tests/docker-integration.sh /absolute/path/to/motherboard-app
app_source="$(realpath "${1:?Supply the Motherboard checkout path}")"
module_source="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
fixture="$(mktemp -d /tmp/eds-updater-docker.XXXXXX)"
test_image="${EDS_TEST_IMAGE:-eds-updater-test:local}"
created_network=0
created_database=0
created_web=0
cleanup() {
    if (( created_web )); then docker rm -f eds-updater-test-web >/dev/null; fi
    if (( created_database )); then docker rm -f eds-updater-test-db >/dev/null; fi
    if (( created_network )); then docker network rm eds-updater-test-net >/dev/null; fi
    # Container-owned fixture files are removed by a disposable container limited to this mktemp directory.
    docker run --rm --network none --entrypoint sh -v "$fixture:/fixture" "$test_image" -c 'find /fixture -mindepth 1 -delete' >/dev/null
    rmdir "$fixture"
}
trap cleanup EXIT
for container in eds-updater-test-web eds-updater-test-db; do
    if docker inspect "$container" >/dev/null 2>&1; then
        echo "Test container already exists: $container" >&2
        exit 1
    fi
done
mkdir -p "$fixture/source" "$fixture/html" "$fixture/private"
git -C "$app_source" archive HEAD public_html | tar -x -C "$fixture/source"
cp -a "$fixture/source/public_html/." "$fixture/html/"
mkdir -p "$fixture/html/modules/eds-updater"
# Copy code and tracked guards, never developer runtime storage.
tar -C "$module_source" --exclude=./storage -cf - . | tar -C "$fixture/html/modules/eds-updater" -xf -
mkdir "$fixture/html/modules/eds-updater/storage"
for guard in .htaccess .gitignore index.php; do
    cp "$module_source/storage/$guard" "$fixture/html/modules/eds-updater/storage/$guard"
done
cp -a "$app_source/public_html/modules/eds-warranty-cards" "$fixture/html/modules/"
cp "$fixture/html/config.sample.php" "$fixture/html/config.php"
# A second virtual host deliberately ignores .htaccess to test failure before data writes.
cat > "$fixture/unprotected.conf" <<'APACHE'
Listen 18089
<VirtualHost *:18089>
    DocumentRoot /var/www/html
    <Directory /var/www/html>
        AllowOverride None
        Require all granted
    </Directory>
</VirtualHost>
APACHE
docker network create --internal eds-updater-test-net >/dev/null
created_network=1
docker run -d --name eds-updater-test-db --network eds-updater-test-net \
    --tmpfs /var/lib/mysql -e MYSQL_ROOT_PASSWORD=eds-isolated-test-only \
    -e MYSQL_DATABASE=eds_update_test mysql:8.4 >/dev/null
created_database=1
ready=0
for (( attempt=0; attempt<60; attempt++ )); do
    if docker exec eds-updater-test-db mysqladmin ping --protocol=tcp -h127.0.0.1 -uroot -peds-isolated-test-only --silent >/dev/null 2>&1; then
        ready=1; break
    fi
    sleep 1
done
if (( ! ready )); then echo 'Test database did not start.' >&2; exit 1; fi
docker run -d --name eds-updater-test-web --network eds-updater-test-net \
    -e DB_HOST=eds-updater-test-db -e DB_NAME=eds_update_test -e DB_USER=root \
    -e DB_PASS=eds-isolated-test-only -e BASE_URL=http://127.0.0.1:18088 \
    -e APP_ENCRYPTION_KEY=eds-updater-isolated-test-key-at-least-32-characters \
    -e APP_TIMEZONE=Europe/Sofia -e EDS_UPDATE_TEST=1 \
    -v "$fixture/html:/var/www/html" -v "$fixture/private:/var/www/private" \
    -v "$fixture/unprotected.conf:/etc/apache2/conf-enabled/unprotected-test.conf:ro" \
    -v "$module_source:/module:ro" "$test_image" sh -c '
        mkdir -p /var/lib/php/sessions /var/www/.eds-updater-69dd2b02e1f3
        chown -R www-data:www-data /var/www/html /var/www/private /var/lib/php/sessions /var/www/.eds-updater-69dd2b02e1f3
        sed -i "s/Listen 80/Listen 18088/" /etc/apache2/ports.conf
        sed -i "s/\*:80/*:18088/" /etc/apache2/sites-available/000-default.conf
        apache2-foreground' >/dev/null
created_web=1
for (( attempt=0; attempt<30; attempt++ )); do
    if docker exec eds-updater-test-web curl -s -o /dev/null http://127.0.0.1:18088/install; then break; fi
    sleep 1
done
docker exec --user www-data eds-updater-test-web php /module/tests/integration.php
