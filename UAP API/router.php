<?php
declare(strict_types=1);

$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$path = rawurldecode(is_string($requestPath) ? $requestPath : '/');
$publicRoot = realpath(__DIR__ . '/public');
$candidate = $publicRoot !== false ? realpath($publicRoot . '/' . ltrim($path, '/')) : false;

$staticTypes = [
    'css' => 'text/css; charset=utf-8',
    'js' => 'application/javascript; charset=utf-8',
    'mjs' => 'application/javascript; charset=utf-8',
    'html' => 'text/html; charset=utf-8',
    'png' => 'image/png',
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'gif' => 'image/gif',
    'svg' => 'image/svg+xml',
    'webp' => 'image/webp',
    'ico' => 'image/x-icon',
    'woff' => 'font/woff',
    'woff2' => 'font/woff2',
    'ttf' => 'font/ttf',
];

if ($publicRoot !== false && $candidate !== false && str_starts_with($candidate, $publicRoot) && is_file($candidate)) {
    $extension = strtolower(pathinfo($candidate, PATHINFO_EXTENSION));
    if (isset($staticTypes[$extension])) {
        header('Content-Type: ' . $staticTypes[$extension]);
        readfile($candidate);
        exit;
    }
}

if ($path === '/' || $path === '') {
    $indexHtml = __DIR__ . '/public/index.html';
    if (is_file($indexHtml)) {
        header('Content-Type: text/html; charset=utf-8');
        readfile($indexHtml);
        exit;
    }
}

require_once __DIR__ . '/api/index.php';
