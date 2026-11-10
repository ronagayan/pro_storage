<?php
declare(strict_types=1);
// Local development only:  php -S 127.0.0.1:8080 -t public dev-router.php
$path = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with($path, '/api')) {
    require __DIR__ . '/public/api/index.php';
    return true;
}
if ($path !== '/' && is_file(__DIR__ . '/public' . $path)) {
    return false;
}
header('Content-Type: text/html; charset=utf-8');
readfile(__DIR__ . '/public/index.html');
return true;
