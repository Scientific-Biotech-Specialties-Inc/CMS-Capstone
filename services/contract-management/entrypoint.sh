#!/bin/sh
set -e

mkdir -p bootstrap/cache \
    storage/app/public \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs
ln -sf ../storage/app/public public/storage 2>/dev/null || true
chmod -R 775 bootstrap/cache storage

if [ "$DB_CONNECTION" = "mysql" ] && [ -n "$DB_DATABASE" ]; then
    php -r '
    $host = getenv("DB_HOST") ?: "127.0.0.1";
    $port = getenv("DB_PORT") ?: "3306";
    $user = getenv("DB_USERNAME") ?: "root";
    $pass = getenv("DB_PASSWORD") ?: "";
    $db = getenv("DB_DATABASE");
    $max = 12;
    while ($max-- > 0) {
        try {
            $pdo = new PDO("mysql:host=$host;port=$port", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pdo->exec("CREATE DATABASE IF NOT EXISTS `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            echo "Database `$db` ready.\n";
            break;
        } catch (\Exception $e) {
            echo "Waiting for MySQL at $host:$port...\n";
            sleep(2);
        }
    }
    ' 2>/dev/null || true
fi

if [ "$APP_ENV" = "production" ]; then
    php artisan config:clear 2>/dev/null || true
    php artisan migrate --force --no-interaction 2>/dev/null || true
    if php -r '
        $dir = getcwd() . "/storage/app/private";
        @mkdir($dir, 0775, true);
        $f = $dir . "/.storage-sentinel";
        $v = (string) microtime(true);
        if (@file_put_contents($f, $v) === false || @file_get_contents($f) !== $v) {
            fwrite(STDERR, "ERROR: storage/app/private is not writable or readable!\n");
            exit(1);
        }
    '; then
        echo "STORAGE_CHECK=OK"
    else
        echo "STORAGE_CHECK=FAILED" >&2
    fi

    if [ "$1" = "php" ] && [ "$2" = "artisan" ] && [ "$3" = "serve" ]; then
        php artisan schedule:work >/proc/1/fd/1 2>/proc/1/fd/2 &
        php artisan queue:work --queue=contract_queue,default --sleep=3 --tries=3 --timeout=60 >/proc/1/fd/1 2>/proc/1/fd/2 &
    fi
fi

exec "$@"

