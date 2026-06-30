<?php
/**
 * Логика: парсинг payload от GlitchTip и отправка в Telegram.
 *
 * Поддерживаемые форматы payload:
 *
 * 1) Slack-compatible (default в GlitchTip: Settings → Project Alerts →
 *    Recipient Type: "General Webhook"). Шлёт в формате:
 *    {
 *      "text": "...",
 *      "attachments": [
 *        {
 *          "title": "ExceptionType: message",
 *          "title_link": "https://glitchtip.example.com/.../issues/123/",
 *          "text": "traceback...",
 *          "color": "danger" | "warning" | "good" | "#hex",
 *          "fields": [
 *            {"title": "Project", "value": "...", "short": true},
 *            {"title": "Environment", "value": "...", "short": true},
 *            {"title": "Level", "value": "error", "short": true}
 *          ],
 *          "footer": "GlitchTip"
 *        }
 *      ]
 *    }
 *
 * 2) Sentry-native webhook (если в alert использовался Sentry-формат).
 *    {
 *      "action": "triggered" | "resolved",
 *      "data": {
 *        "event": { "title": ..., "url": ..., "level": ..., "exception": {...} },
 *        "triggered_rule": { "label": ..., "id": ... }
 *      }
 *    }
 *
 *    Спецификация: https://develop.sentry.dev/workflow/notifications/webhook/
 */

declare(strict_types=1);

const TELEGRAM_API_BASE = 'https://api.telegram.org';
const TELEGRAM_TIMEOUT  = 10; // секунд

/**
 * Главная точка: принимает payload, верифицирует (если задан секрет), шлёт в TG.
 */
function handleGlitchTipAlert(array $payload, string $path): array
{
    // 1. Верификация секрета
    $secretCheck = verifyWebhookSecret($payload);
    if ($secretCheck !== null) {
        logWebhook('warn', 'Webhook secret mismatch', ['path' => $path]);
        return ['ok' => false, 'error' => 'invalid_secret'];
    }

    if (empty($payload)) {
        return ['ok' => false, 'error' => 'empty_payload'];
    }

    // 2. Авто-определение формата
    $ctx = isSlackFormat($payload)
        ? parseSlackFormat($payload)
        : parseSentryFormat($payload);

    // 3. Дедупликация
    if ($ctx['eventId'] !== '' && !shouldDeliver($ctx['eventId'], $ctx['action'])) {
        logWebhook('info', 'Skipping duplicate notification', ['event_id' => $ctx['eventId']]);
        return ['ok' => true, 'delivered' => false, 'reason' => 'duplicate'];
    }

    // 4. Форматирование и отправка
    $text = formatTelegramMessage($ctx);

    $tgResult = sendTelegramMessage($text);
    if (!$tgResult['ok']) {
        logWebhook('error', 'Telegram send failed', $tgResult);
        return ['ok' => false, 'error' => 'telegram_failed', 'detail' => $tgResult];
    }

    logWebhook('info', 'Notification delivered', [
        'event_id' => $ctx['eventId'],
        'action'   => $ctx['action'],
        'project'  => $ctx['project'],
        'format'   => $ctx['format'],
    ]);

    return [
        'ok'        => true,
        'delivered' => true,
        'telegram'  => $tgResult,
        'format'    => $ctx['format'],
    ];
}

/**
 * Определяет, в каком формате пришёл payload.
 */
function isSlackFormat(array $payload): bool
{
    // Slack-format имеет ключи text+attachments на верхнем уровне
    // и НЕ имеет Sentry-специфичных ключей action/data.event
    if (isset($payload['attachments']) && is_array($payload['attachments'])) {
        return true;
    }
    // Если есть data.event или action — это Sentry-format
    if (isset($payload['data']['event']) || isset($payload['event'])) {
        return false;
    }
    // Эвристика: есть 'text' и нет Sentry action — скорее всего Slack
    return isset($payload['text']);
}

/**
 * Парсит Slack-compatible payload.
 */
function parseSlackFormat(array $payload): array
{
    $ctx = [
        'format'    => 'slack',
        'action'    => 'triggered', // Slack-format не различает triggered/resolved
        'title'     => '',
        'level'     => '',
        'env'       => '',
        'project'   => '',
        'rule'      => '',
        'exType'    => '',
        'exValue'   => '',
        'url'       => '',
        'eventId'   => '',
        'isResolved'=> false,
        'emoji'     => '❗',
    ];

    $ctx['title'] = (string)($payload['text'] ?? 'GlitchTip alert');
    if ($ctx['title'] === '') {
        $ctx['title'] = 'GlitchTip alert';
    }

    $att = $payload['attachments'][0] ?? [];
    if (!is_array($att)) {
        $att = [];
    }

    // title в attachment — обычно "ExceptionType: message"
    if (!empty($att['title'])) {
        $ctx['title'] = (string)$att['title'];
    }
    if (!empty($att['title_link'])) {
        $ctx['url'] = (string)$att['title_link'];
    }
    if (!empty($att['text'])) {
        $ctx['exValue'] = (string)$att['text'];
    }
    // Пытаемся вытащить тип исключения из заголовка вида "ZeroDivisionError: ..."
    if (preg_match('/^([\w\\\\]+):\s*(.*)$/u', $ctx['title'], $m)) {
        $ctx['exType']  = $m[1];
        $ctx['exValue'] = $m[2] . ($ctx['exValue'] !== '' ? "\n\n" . $ctx['exValue'] : '');
        $ctx['title']   = $ctx['exType'] . ': ' . $m[2];
    }

    // color: danger -> error, warning -> warning, good -> resolved/info
    $color = (string)($att['color'] ?? '');
    $ctx['level'] = match (strtolower($color)) {
        'danger', 'error', '#d00000', '#d12c1f' => 'error',
        'warning', 'warn', '#ffa000'            => 'warning',
        'good', 'success', 'info', '#00a86b'    => 'info',
        default                                 => '',
    };
    $ctx['isResolved'] = in_array(strtolower($color), ['good', 'success', 'info'], true)
        && str_contains(strtolower((string)$att['title']), 'resolved');

    // fields
    foreach (($att['fields'] ?? []) as $field) {
        if (!is_array($field)) continue;
        $name  = strtolower((string)($field['title'] ?? ''));
        $value = (string)($field['value'] ?? '');
        if ($value === '') continue;
        match (true) {
            $name === 'project'                                              => $ctx['project'] = $value,
            $name === 'environment', $name === 'env'                        => $ctx['env']     = $value,
            $name === 'level', $name === 'severity'                         => $ctx['level']   = $value,
            $name === 'rule', $name === 'alert'                             => $ctx['rule']    = $value,
            str_contains($name, 'event') && str_contains($name, 'id')       => $ctx['eventId'] = $value,
            default                                                         => null,
        };
    }

    $ctx['emoji'] = levelToEmoji($ctx['level'] !== '' ? $ctx['level'] : ($ctx['isResolved'] ? 'info' : 'error'));

    return $ctx;
}

/**
 * Парсит Sentry-native payload.
 */
function parseSentryFormat(array $payload): array
{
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
    $ruleLbl  = (string)($rule['label']     ?? 'alert');
    $eventId  = (string)($event['event_id'] ?? '');

    $isResolved = ($action === 'resolved');

    return [
        'format'    => 'sentry',
        'action'    => $action,
        'title'     => $title,
        'level'     => $level,
        'env'       => $env,
        'project'   => $project,
        'rule'      => $ruleLbl,
        'exType'    => $exType,
        'exValue'   => $exValue,
        'url'       => $url,
        'eventId'   => $eventId,
        'isResolved'=> $isResolved,
        'emoji'     => $isResolved ? '✅' : levelToEmoji($level),
    ];
}

/**
 * Проверка секрета. Возвращает null, если всё ок.
 */
function verifyWebhookSecret(array $payload): ?string
{
    $expected = (string)(getenv('WEBHOOK_SECRET') ?: '');
    if ($expected === '') {
        return null;
    }

    $hdrSecret    = $_SERVER['HTTP_X_GLITCHTIP_SECRET']
        ?? $_SERVER['HTTP_X_WEBHOOK_SECRET']
        ?? $_SERVER['HTTP_X_SENTRY_AUTH']
        ?? '';
    $querySecret  = $_GET['secret'] ?? '';
    $bodySecret   = (string)($payload['secret_token']
        ?? $payload['data']['triggered_rule']['secret']
        ?? '');

    foreach (array_filter([$hdrSecret, $querySecret, $bodySecret], 'strlen') as $candidate) {
        if (hash_equals($expected, (string)$candidate)) {
            return null;
        }
    }

    return 'secret_mismatch';
}

/**
 * Простая дедупликация по event_id (TTL 60 сек).
 */
function shouldDeliver(string $eventId, string $action): bool
{
    $cacheDir = sys_get_temp_dir() . '/glitchtip-webhook-cache';
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0755, true);
    }
    $key   = substr(hash('sha256', $eventId . '|' . $action), 0, 32);
    $file  = $cacheDir . '/' . $key;
    $ttl   = 60;

    if (is_file($file) && (time() - filemtime($file)) < $ttl) {
        return false;
    }
    @touch($file);
    cleanCacheDir($cacheDir, $ttl * 10);
    return true;
}

function cleanCacheDir(string $dir, int $maxAge): void
{
    $items = @scandir($dir);
    if (!$items) return;
    $now = time();
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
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
    } elseif ($ctx['level'] !== '') {
        $meta[] = 'level: ' . escapeHtml($ctx['level']);
    }
    if ($ctx['env']     !== '') $meta[] = 'env: '    . escapeHtml($ctx['env']);
    if ($ctx['project'] !== '' && $ctx['project'] !== 'unknown') $meta[] = 'project: ' . escapeHtml($ctx['project']);
    if ($ctx['rule']    !== '') $meta[] = 'rule: '   . escapeHtml($ctx['rule']);
    if ($meta) {
        $lines[] = '<i>' . implode(' · ', $meta) . '</i>';
    }

    if ($ctx['exType'] !== '' || $ctx['exValue'] !== '') {
        $lines[] = '';
        $lines[] = '<pre>' . escapeHtml(trim(
            ($ctx['exType'] !== '' ? $ctx['exType'] : '')
            . ($ctx['exType'] !== '' && $ctx['exValue'] !== '' ? ': ' : '')
            . $ctx['exValue']
        )) . '</pre>';
    }

    if ($ctx['url'] !== '') {
        $lines[] = '';
        $lines[] = '🔗 <a href="' . escapeHtml($ctx['url']) . '">Open in GlitchTip</a>';
    }

    $text = implode("\n", $lines);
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
        'fatal'    => '🔥',
        'error'    => '🛑',
        'warning'  => '⚠️',
        'info'     => 'ℹ️',
        'debug'    => '🐞',
        default    => '❗',
    };
}

/**
 * Отправка в Telegram Bot API.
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
        'chat_id'                  => $chatId,
        'text'                     => $text,
        'parse_mode'               => 'HTML',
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
        return ['ok' => false, 'error' => 'curl_error', 'errno' => $errno, 'detail' => $error];
    }

    $decoded = json_decode((string)$response, true);
    if (!is_array($decoded)) {
        return ['ok' => false, 'error' => 'invalid_response', 'http' => $status, 'raw' => substr((string)$response, 0, 200)];
    }

    if (!($decoded['ok'] ?? false)) {
        return ['ok' => false, 'error' => 'telegram_rejected', 'http' => $status, 'detail' => $decoded];
    }

    return ['ok' => true, 'http' => $status, 'message_id' => $decoded['result']['message_id'] ?? null];
}

/**
 * Тестовая отправка.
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
 * Используем php://stderr чтобы работало и в CLI, и в PHP built-in dev-server
 * (где константа STDERR не определена).
 */
function logWebhook(string $level, string $message, array $context = []): void
{
    $entry = json_encode([
        'ts'      => gmdate('Y-m-d\TH:i:s\Z'),
        'level'   => $level,
        'msg'     => $message,
        'context' => $context,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $stderr = fopen('php://stderr', 'w');
    if ($stderr !== false) {
        fwrite($stderr, $entry . "\n");
        fclose($stderr);
    }
}