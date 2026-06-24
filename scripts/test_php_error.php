<?php
/**
 * test_php_error.php
 * -----------------------------------------------------------------------------
 * Тестовый скрипт для проверки связки Bitrix → GlitchTip.
 * Положить в корень Bitrix (или в любое доступное место), открыть в браузере
 * один раз, потом удалить.
 *
 *   https://<your-bitrix>/test_php_error.php
 *
 * Ожидаемое поведение:
 *   - В GlitchTip → Issues появится новое событие с заголовком
 *     "GlitchTip test from Bitrix PHP".
 *   - В Telegram придёт уведомление (если alert настроен).
 *
 * ВАЖНО: SENTRY_DSN должен быть задан в env до запуска скрипта.
 */

declare(strict_types=1);

// Загружаем Sentry SDK, как это делает наш init.php
$autoload = realpath(__DIR__ . '/../local/vendor/autoload.php');
if (!$autoload || !is_file($autoload)) {
    http_response_code(500);
    die("Sentry SDK not installed. Run: cd local && composer install\n");
}
require_once $autoload;

$dsn = (string)($_ENV['SENTRY_DSN'] ?? getenv('SENTRY_DSN') ?: '');
if ($dsn === '') {
    http_response_code(500);
    die("SENTRY_DSN env variable is not set\n");
}

\Sentry\init([
    'dsn'         => $dsn,
    'environment' => (string)($_ENV['SENTRY_ENVIRONMENT'] ?? 'test'),
    'release'     => 'php-test@1.0.0',
    'tags'        => [
        'source' => 'test-script',
    ],
]);

try {
    throw new \RuntimeException('GlitchTip test from Bitrix PHP — это тестовое исключение. Если ты его видишь в GlitchTip — связка работает.');
} catch (\Throwable $e) {
    \Sentry\captureException($e);
    echo "OK. Исключение отправлено в GlitchTip. Проверяй Issues.\n";
}

// Дополнительно — простое сообщение
\Sentry\captureMessage('GlitchTip test message from Bitrix PHP', \Sentry\Severity::info());

// flush, чтобы не ждать конца запроса
\Sentry\getClient()->flush();
