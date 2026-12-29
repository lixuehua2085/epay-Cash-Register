<?php
declare(strict_types=1);
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (in_array($path, ['/checkout.css', '/submit.js', '/admin.css', '/admin.js', '/qrcode.js', '/payment-qr.js',
    '/qrcode-LICENSE.txt', '/inter-variable.woff2', '/inter-OFL.txt'], true)) {
    return false;
}
require __DIR__ . '/index.php';
