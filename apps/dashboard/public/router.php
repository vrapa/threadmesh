<?php

declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$assets = [
    '/dashboard/js/trash.js' => ['application/javascript', 'js/trash.js'],
    '/dashboard/js/mail-selection.js' => ['application/javascript', 'js/mail-selection.js'],
    '/dashboard/css/mail.css' => ['text/css', 'css/mail.css'],
];
if (is_string($path) && isset($assets[$path])) {
    [$type, $file] = $assets[$path];
    header('Content-Type: ' . $type . '; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    readfile(__DIR__ . '/' . $file);
    return true;
}
$file = __DIR__ . (is_string($path) ? $path : '');
if (is_file($file)) {
    return false;
}

require __DIR__ . '/index.php';
