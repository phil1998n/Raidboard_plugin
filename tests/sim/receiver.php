<?php // Records what the plugin sends.
$own = '/tmp/push/status-' . basename($_SERVER['REQUEST_URI']);
$status = (int)file_get_contents(is_file($own) ? $own : '/tmp/push/status');
file_put_contents('/tmp/push/' . sprintf('%d-%s.json', (int)(microtime(true) * 1e6), bin2hex(random_bytes(2))) , json_encode([
    'path' => $_SERVER['REQUEST_URI'], 'status' => $status, 'auth' => $_SERVER['HTTP_AUTHORIZATION'] ?? '',
    'encoding' => $_SERVER['HTTP_CONTENT_ENCODING'] ?? '', 'ttl' => $_SERVER['HTTP_TTL'] ?? '', 'urgency' => $_SERVER['HTTP_URGENCY'] ?? '',
    'body' => base64_encode(file_get_contents('php://input')),
]));
if (is_file("$own-delay")) sleep((int)file_get_contents("$own-delay"));
if ($status === 302) header('Location: http://127.0.0.1/stolen');
if ($status === 0) { sleep(15); }
http_response_code($status ?: 200);
if ($status === 201 && file_exists('/tmp/push/flood')) echo str_repeat('x', 5000000);
