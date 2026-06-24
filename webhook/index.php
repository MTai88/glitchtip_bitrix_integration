<?php
/**
 * Webhook-приёмник: GlitchTip → Telegram
 * -------------------------------------------------------------------
 * Простой встроенный PHP-роутер. Запускается из Docker CMD:
 *   php -S 0.0.0.0:8080 -t /app /app/index.php
 * -------------------------------------------------------------------
 * Маршруты:
 *   GET  /health  — healthcheck для Docker
 *   GET  /test    — отправить тестовое сообщение в Telegram
 *   POST /notify  — основной приёмник алертов от GlitchTip
 */

// В production через встроенный сервер .php-файлы обрабатываются
// автоматически, но мы перехватываем все запросы здесь для логирования
// и роутинга /test, /health, /notify.

declare(strict_types=1);

require_once __DIR__ . '/notify.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path   = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

switch (true) {
    case $method === 'GET' && $path === '/health':
        respondJson(200, ['status' => 'ok', 'time' => gmdate('c')]);
        return;

    case $method === 'GET' && $path === '/test':
        $result = sendTelegramTest();
        respondJson($result['ok'] ? 200 : 500, $result);
        return;

    case $method === 'POST' && $path === '/notify':
        $payload = readJsonBody();
        $result  = handleGlitchTipAlert($payload, $path);
        respondJson($result['ok'] ? 200 : 500, $result);
        return;

    default:
        respondJson(404, ['error' => 'Not found', 'method' => $method, 'path' => $path]);
        return;
}

/**
 * Читает тело запроса как JSON. Возвращает массив.
 */
function readJsonBody(): array
{
    $raw = file_get_contents('php://input') ?: '';
    if ($raw === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        logWebhook('warn', 'Invalid JSON body', [
            'body_preview' => substr($raw, 0, 200),
        ]);
        return [];
    }
    return $decoded;
}

function respondJson(int $status, array $body): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
