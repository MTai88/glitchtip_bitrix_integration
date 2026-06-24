<?php
/**
 * Основная логика: парсинг payload от GlitchTip и отправка в Telegram.
 *
 * GlitchTip (как и Sentry) при срабатывании alert'а шлёт webhook с payload
 * вроде:
 * {
 *   "action": "triggered" | "resolved",
 *   "actor":  {"type": "user", ...},
 *   "data": {
 *     "event": {
 *       "event_id": "...",
 *       "title": "ZeroDivisionError: division by zero",
 *       "message": "...",
 *       "url": "https://glitchtip.example.com/.../issues/123/",
 *       "level": "error",
 *       "environment": "production",
 *       "exception": { "values": [ { "type": "ZeroDivisionError", "value": "..." } ] },
 *       "tags": [...]
 *     },
 *     "triggered_rule": { "id": "...", "label": "..." }
 *   }
 * }
 *
 * Подробнее о формате: https://develop.sentry.dev/workflow/notifications/webhook/
 */

declare(strict_types=1);

const TELEGRAM_API_BASE = 'https://api.telegram.org';
const TELEGRAM_TIMEOUT  = 10; // секунд

/**
 * Главная точка: принимает payload, верифицирует (если задан секрет), шлёт в TG.
 */
function handleGlitchTipAlert(array $payload, string $path): array
{
    // 1. Верификация секрета (если задан WEBHOOK_SECRET)
    $secretCheck = verifyWebhookSecret($payload);
    if ($secretCheck !== null) {
        logWebhook('warn', 'Webhook secret mismatch', ['path' => $path]);
        return ['ok' => false, 'error' => 'invalid_secret'];
    }

    if (empty($payload)) {
        return ['ok' => false, 'error' => 'empty_payload'];
    }

    // 2. Парсинг GlitchTip payload
    $action   = (string)($payload['action'] ?? 'triggered');
    $event    = $payload['data']['event']     ?? $payload['event']     ?? [];
    $rule     = $payload['data']['triggered_rule'] ?? $payload['triggered_rule'] ?? [];

    $title    = (string)($event['title']    ?? $event['message'] ?? 'Untitled error');
    $url      = (string)($event['url']      ?? '');
    $level    = (string)($event['level']    ?? 'error');
    $env      = (string)($event['environment'] ?? '');
    $exType   = (string)($event['exception']['values'][0]['type']  ?? '');
    $exValue  = (string)($event['exception']['values'][0]['value'] ?? '');
    $project  = (string)($event['project']  ?? $payload['data']['issue']['project']['slug'] ?? 'unknown');
    $culprit  = (string)($event['culprit']  ?? '');
    $ruleLbl  = (string)($rule['label']     ?? 'alert');
    $eventId  = (string)($event['event_id'] ?? '');

    $isResolved = ($action === 'resolved');
    $emoji      = $isResolved ? '✅' : levelToEmoji($level);

    $text = formatTelegramMessage([
        'emoji'      => $emoji,
        'isResolved' => $isResolved,
        'title'      => $title,
        'level'      => $level,
        'env'        => $env,
        'project'    => $project,
        'rule'       => $ruleLbl,
        'exType'     => $exType,
        'exValue'    => $exValue,
        'culprit'    => $culprit,
        'url'        => $url,
        'eventId'    => $eventId,
    ]);

    // 3. Дедупликация по event_id (опционально через файл)
    if ($eventId !== '' && !shouldDeliver($eventId, $action)) {
        logWebhook('info', 'Skipping duplicate notification', ['event_id' => $eventId]);
        return ['ok' => true, 'delivered' => false, 'reason' => 'duplicate'];
    }

    // 4. Отправка
    $tgResult = sendTelegramMessage($text);
    if (!$tgResult['ok']) {
        logWebhook('error', 'Telegram send failed', $tgResult);
        return ['ok' => false, 'error' => 'telegram_failed', 'detail' => $tgResult];
    }

    logWebhook('info', 'Notification delivered', [
        'event_id' => $eventId,
        'action'   => $action,
        'project'  => $project,
    ]);

    return [
        'ok'        => true,
        'delivered' => true,
        'telegram'  => $tgResult,
    ];
}

/**
 * Проверка секрета. Возвращает null, если всё ок (или секрет не задан),
 * строку с описанием ошибки — если не ок.
 *
 * В GlitchTip секрет передаётся в payload.data.triggered_rule.label НЕ
 * приходит — он передаётся либо в URL ?secret=..., либо в HTTP-заголовке
 * X-GlitchTip-Secret / X-Sentry-Auth (зависит от версии). Считываем из
 * всех возможных мест.
 */
function verifyWebhookSecret(array $payload): ?string
{
    $expected = (string)(getenv('WEBHOOK_SECRET') ?: '');
    if ($expected === '') {
        return null; // секрет не задан — пропускаем всё
    }

    // 1) В заголовке запроса
    $hdrSecret = $_SERVER['HTTP_X_GLITCHTIP_SECRET']
        ?? $_SERVER['HTTP_X_WEBHOOK_SECRET']
        ?? $_SERVER['HTTP_X_SENTRY_AUTH']
        ?? '';

    // 2) В query string
    $querySecret = $_GET['secret'] ?? '';

    // 3) В теле payload (поле secret_token)
    $bodySecret = (string)($payload['secret_token']
        ?? $payload['data']['triggered_rule']['secret']
        ?? '');

    $candidates = array_filter([$hdrSecret, $querySecret, $bodySecret], 'strlen');
    foreach ($candidates as $candidate) {
        if (hash_equals($expected, (string)$candidate)) {
            return null;
        }
    }

    return 'secret_mismatch';
}

/**
 * Простая дедупликация по event_id через файловый кеш.
 * (Для прод-нагрузок замени на Redis — у нас всё в docker, можем подключить.)
 */
function shouldDeliver(string $eventId, string $action): bool
{
    $cacheDir = sys_get_temp_dir() . '/glitchtip-webhook-cache';
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0755, true);
    }
    $key   = substr(hash('sha256', $eventId . '|' . $action), 0, 32);
    $file  = $cacheDir . '/' . $key;
    $ttl   = 60; // секунд — повторный алерт в течение минуты игнорируем

    if (is_file($file) && (time() - filemtime($file)) < $ttl) {
        return false;
    }
    @touch($file);
    // Чистим старые файлы, чтобы кеш не разрастался
    cleanCacheDir($cacheDir, $ttl * 10);
    return true;
}

function cleanCacheDir(string $dir, int $maxAge): void
{
    $items = @scandir($dir);
    if (!$items) {
        return;
    }
    $now = time();
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . '/' . $item;
        if (is_file($path) && ($now - filemtime($path)) > $maxAge) {
            @unlink($path);
        }
    }
}

/**
 * Форматирует HTML-сообщение для Telegram.
 */
function formatTelegramMessage(array $ctx): string
{
    $lines   = [];
    $lines[] = sprintf('%s <b>%s</b>', $ctx['emoji'], escapeHtml($ctx['title']));

    $meta = [];
    if ($ctx['isResolved']) {
        $meta[] = 'resolved';
    } else {
        $meta[] = 'level: ' . escapeHtml($ctx['level']);
    }
    if ($ctx['env'] !== '') {
        $meta[] = 'env: ' . escapeHtml($ctx['env']);
    }
    if ($ctx['project'] !== '' && $ctx['project'] !== 'unknown') {
        $meta[] = 'project: ' . escapeHtml($ctx['project']);
    }
    if ($ctx['rule'] !== '') {
        $meta[] = 'rule: ' . escapeHtml($ctx['rule']);
    }
    if ($meta) {
        $lines[] = '<i>' . implode(' · ', $meta) . '</i>';
    }

    if ($ctx['exType'] !== '' || $ctx['exValue'] !== '') {
        $lines[] = '';
        $lines[] = '<pre>' . escapeHtml(trim($ctx['exType'] . ($ctx['exType'] && $ctx['exValue'] ? ': ' : '') . $ctx['exValue'])) . '</pre>';
    }

    if ($ctx['culprit'] !== '') {
        $lines[] = 'at <code>' . escapeHtml($ctx['culprit']) . '</code>';
    }

    if ($ctx['url'] !== '') {
        $lines[] = '';
        $lines[] = '🔗 <a href="' . escapeHtml($ctx['url']) . '">Open in GlitchTip</a>';
    }

    $text = implode("\n", $lines);

    // Telegram лимит 4096 символов на сообщение
    if (mb_strlen($text, 'UTF-8') > 4000) {
        $text = mb_substr($text, 0, 3990, 'UTF-8') . "\n…(truncated)";
    }

    return $text;
}

function escapeHtml(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
}

function levelToEmoji(string $level): string
{
    return match (strtolower($level)) {
        'fatal'  => '🔥',
        'error'  => '🛑',
        'warning' => '⚠️',
        'info'   => 'ℹ️',
        'debug'  => '🐞',
        default  => '❗',
    };
}

/**
 * Отправка сообщения в Telegram Bot API.
 */
function sendTelegramMessage(string $text): array
{
    $token  = (string)(getenv('TELEGRAM_BOT_TOKEN') ?: '');
    $chatId = (string)(getenv('TELEGRAM_CHAT_ID')   ?: '');

    if ($token === '' || $chatId === '') {
        return ['ok' => false, 'error' => 'TELEGRAM_BOT_TOKEN/TELEGRAM_CHAT_ID not set'];
    }

    $url     = sprintf('%s/bot%s/sendMessage', TELEGRAM_API_BASE, $token);
    $payload = [
        'chat_id'    => $chatId,
        'text'       => $text,
        'parse_mode' => 'HTML',
        'disable_web_page_preview' => true,
    ];

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => TELEGRAM_TIMEOUT,
        CURLOPT_CONNECTTIMEOUT => 5,
    ]);

    $response = curl_exec($ch);
    $errno    = curl_errno($ch);
    $error    = curl_error($ch);
    $status   = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    if ($errno !== 0) {
        return [
            'ok'    => false,
            'error' => 'curl_error',
            'errno' => $errno,
            'detail'=> $error,
        ];
    }

    $decoded = json_decode((string)$response, true);
    if (!is_array($decoded)) {
        return [
            'ok'    => false,
            'error' => 'invalid_response',
            'http'  => $status,
            'raw'   => substr((string)$response, 0, 200),
        ];
    }

    if (!($decoded['ok'] ?? false)) {
        return [
            'ok'    => false,
            'error' => 'telegram_rejected',
            'http'  => $status,
            'detail'=> $decoded,
        ];
    }

    return [
        'ok'        => true,
        'http'      => $status,
        'message_id'=> $decoded['result']['message_id'] ?? null,
    ];
}

/**
 * Тестовая отправка — для отладки через GET /test.
 */
function sendTelegramTest(): array
{
    $text = "✅ <b>GlitchTip → Telegram webhook работает</b>\n\n"
          . "Если ты это видишь, значит:\n"
          . "• webhook-receiver доступен\n"
          . "• TELEGRAM_BOT_TOKEN валидный\n"
          . "• TELEGRAM_CHAT_ID корректный\n"
          . "• бот добавлен в чат\n\n"
          . "<i>Время сервера: " . gmdate('c') . "</i>";

    return sendTelegramMessage($text);
}

/**
 * Логгер — пишет в stderr (docker logs).
 */
function logWebhook(string $level, string $message, array $context = []): void
{
    $ts    = gmdate('Y-m-d\TH:i:s\Z');
    $entry = json_encode([
        'ts'      => $ts,
        'level'   => $level,
        'msg'     => $message,
        'context' => $context,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    fwrite(STDERR, $entry . "\n");
}
