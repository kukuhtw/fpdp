<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Core\Http\Request;

// [REMOTE_ADDR, X-Forwarded-For, expected, why]
$cases = [
    ['8.8.8.8', '', '8.8.8.8', 'direct visitor'],
    ['8.8.8.8', '1.1.1.1', '8.8.8.8', 'a direct visitor cannot forge the header'],
    ['10.0.1.5', '8.8.8.8', '8.8.8.8', 'visitor behind the Dokploy proxy'],
    ['10.0.1.5', '1.1.1.1, 8.8.8.8', '8.8.8.8', 'forged entry in front of the one the proxy added'],
    ['127.0.0.1', '8.8.8.8, 172.18.0.2', '8.8.8.8', 'two private proxies in a row'],
    ['10.0.1.5', '2606:4700:4700::1111', '2606:4700:4700::1111', 'IPv6 visitor'],
    ['10.0.1.5', '', '10.0.1.5', 'proxy without the header'],
    ['10.0.1.5', '8.8.8.8, <script>', '10.0.1.5', 'invalid entry'],
];
foreach ($cases as [$remote, $forwarded, $expected, $why]) {
    $actual = Request::clientIp($remote, $forwarded);
    if ($actual !== $expected) {
        fwrite(STDERR, "{$why}: expected {$expected}, got {$actual}\n");
        exit(1);
    }
}

// The real request uses it.
$_SERVER['REMOTE_ADDR'] = '10.0.1.5';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '8.8.8.8';
if (Request::fromGlobals()->ipAddress !== '8.8.8.8') {
    fwrite(STDERR, "fromGlobals() does not resolve the visitor behind a proxy\n");
    exit(1);
}

fwrite(STDOUT, "Client IP test passed\n");
