<?php

declare(strict_types=1);

// Local-only fixture for the recheck CLI regression tests. No remote traffic.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
file_put_contents('requests.txt', "{$method} {$path}\n", FILE_APPEND);

if ($path === '/redirect') {
    header('Location: /get-missing.');
} elseif ($path === '/gone' || (str_starts_with((string) $path, '/get-missing') && $method === 'GET')) {
    http_response_code(404);
} elseif ($path === '/slow-body') {
    header('Content-Length: 1');
    flush();
    if ($method === 'GET') {
        sleep(2);
        echo 'x';
    }
} else {
    http_response_code(200);
}
