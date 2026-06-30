<?php
/**
 * Sentry (GlitchTip) bridge для Bitrix.
 * -----------------------------------------------------------------------------
 * Подключается из /bitrix/php_interface/init.php одной строкой:
 *
 *   require_once __DIR__ . '/sentry_init.php';
 *
 * Что делает:
 *   - подключает Sentry SDK (Composer)
 *   - инициализирует SDK с DSN из переменной SENTRY_DSN (или .env)
 *   - регистрирует пользовательский контекст (Bitrix $USER, $APPLICATION->GetCurPage())
 *   - добавляет Bitrix-теги (site_id, language_id, server_name)
 *   - ставит before_send для фильтрации шумных ошибок (404, eval(), deprecated)
 *   - настраивает release из VERSION (если есть) и окружение
 *
 * Переменные окружения (задаются в .env Bitrix-проекта, либо через env_file
 * в docker-compose сервиса php):
 *
 *   SENTRY_DSN                       — обязательно
 *   SENTRY_ENVIRONMENT               — production | staging | dev
 *   SENTRY_RELEASE                   — например, "my-site@1.4.2"
 *   SENTRY_TRACES_SAMPLE_RATE        — 0.0 .. 1.0 (по умолчанию 0.1)
 *   SENTRY_PROFILES_SAMPLE_RATE      — 0.0 .. 1.0 (по умолчанию 0.0)
 *   SENTRY_SEND_DEFAULT_PII          — true | false (по умолчанию false)
 *   SENTRY_BEFORE_SEND_FILTER        — true | false (по умолчанию true)
 *   SENTRY_IGNORE_404                — true | false (по умолчанию true)
 *   SENTRY_IGNORE_EVAL               — true | false (по умолчанию true)
 *   SENTRY_ATTACH_USER               — true | false (по умолчанию true)
 *
 * Если SENTRY_DSN не задан — модуль молча выходит. Это позволяет использовать
 * интеграцию в dev-окружениях, где GlitchTip не поднят.
 */

declare(strict_types=1);

// -----------------------------------------------------------------------------
// 1. Загружаем Sentry SDK через Composer-автозагрузчик.
//    Composer ставит зависимости в <bitrix-docroot>/local/vendor/
//    (см. install_to_bitrix.sh).
// -----------------------------------------------------------------------------
$sentryAutoload = realpath(__DIR__ . '/../vendor/autoload.php');
if ($sentryAutoload === false || !is_file($sentryAutoload)) {
    // SDK не установлен — выходим тихо, не ломаем сайт.
    return;
}
require_once $sentryAutoload;

// -----------------------------------------------------------------------------
// 2. Читаем конфиг из env. Помним, что в Bitrix $_ENV не всегда заполнен.
//    Поддерживаем SENTRY_DSN из env и из getenv() — для запуска в Docker.
// -----------------------------------------------------------------------------
$dsn = (string)($_ENV['SENTRY_DSN'] ?? getenv('SENTRY_DSN') ?: '');
if ($dsn === '') {
    // Нет DSN — модуль выключен.
    return;
}

$envName            = (string)($_ENV['SENTRY_ENVIRONMENT']        ?? getenv('SENTRY_ENVIRONMENT')        ?: 'production');
$release            = (string)($_ENV['SENTRY_RELEASE']            ?? getenv('SENTRY_RELEASE')            ?: '');
$tracesSampleRate   = (float) ($_ENV['SENTRY_TRACES_SAMPLE_RATE'] ?? getenv('SENTRY_TRACES_SAMPLE_RATE')  ?: 0.1);
$profilesSampleRate = (float) ($_ENV['SENTRY_PROFILES_SAMPLE_RATE'] ?? getenv('SENTRY_PROFILES_SAMPLE_RATE') ?: 0.0);
$sendDefaultPii     = filter_var($_ENV['SENTRY_SEND_DEFAULT_PII'] ?? getenv('SENTRY_SEND_DEFAULT_PII') ?: false, FILTER_VALIDATE_BOOLEAN);
$useFilter          = filter_var($_ENV['SENTRY_BEFORE_SEND_FILTER'] ?? getenv('SENTRY_BEFORE_SEND_FILTER') ?: true, FILTER_VALIDATE_BOOLEAN);
$ignore404          = filter_var($_ENV['SENTRY_IGNORE_404']       ?? getenv('SENTRY_IGNORE_404') ?: true, FILTER_VALIDATE_BOOLEAN);
$ignoreEval         = filter_var($_ENV['SENTRY_IGNORE_EVAL']      ?? getenv('SENTRY_IGNORE_EVAL') ?: true, FILTER_VALIDATE_BOOLEAN);
$attachUser         = filter_var($_ENV['SENTRY_ATTACH_USER']      ?? getenv('SENTRY_ATTACH_USER') ?: true, FILTER_VALIDATE_BOOLEAN);

// -----------------------------------------------------------------------------
// 3. Сборка release из VERSION-файла, если не задан явно.
//    Поддерживаем стандартный файл VERSION в корне сайта.
// -----------------------------------------------------------------------------
if ($release === '') {
    $versionFile = realpath(__DIR__ . '/../../../../VERSION');
    if ($versionFile && is_file($versionFile)) {
        $ver = trim((string)@file_get_contents($versionFile));
        if ($ver !== '') {
            $release = $ver;
        }
    }
}

// -----------------------------------------------------------------------------
// 4. Сборка контекста по умолчанию: site_id, language_id, server_name.
//    Эти данные попадут в каждое событие как tags.
// -----------------------------------------------------------------------------
$defaultTags = [];
if (defined('SITE_ID')) {
    $defaultTags['site_id'] = (string)SITE_ID;
}
if (defined('LANGUAGE_ID')) {
    $defaultTags['language_id'] = (string)LANGUAGE_ID;
}
if (!empty($_SERVER['SERVER_NAME'])) {
    $defaultTags['server_name'] = (string)$_SERVER['SERVER_NAME'];
}
$defaultTags['php_version']    = PHP_VERSION;
$defaultTags['bitrix_version'] = defined('SM_VERSION') ? (string)SM_VERSION : 'unknown';

// -----------------------------------------------------------------------------
// 5. Инициализация Sentry.
// -----------------------------------------------------------------------------
$initOptions = [
    'dsn'                  => $dsn,
    'environment'          => $envName,
    'traces_sample_rate'   => max(0.0, min(1.0, $tracesSampleRate)),
    'profiles_sample_rate' => max(0.0, min(1.0, $profilesSampleRate)),
    'send_default_pii'     => $sendDefaultPii,
    'error_types'          => E_ALL,
    'release'              => $release !== '' ? $release : null,
    'tags'                 => $defaultTags,
    'in_app_exclude'       => [
        // Эти пути — системные шумы Bitrix и PHP, не наш код
        '/bitrix/modules/',
        '/bitrix/components/',
        '/bitrix/js/',
        '/bitrix/cache/',
        '/upload/',
    ],
];

if ($useFilter) {
    $initOptions['before_send'] = static function (\Sentry\Event $event, ?\Sentry\EventHint $hint = null) use ($ignore404, $ignoreEval): ?\Sentry\Event {
        return \Local\GlitchTipBridge\Filter::apply($event, $hint, [
            'ignore_404'  => $ignore404,
            'ignore_eval' => $ignoreEval,
        ]);
    };
}

\Sentry\init($initOptions);

// -----------------------------------------------------------------------------
// 5a. Регистрация обработчиков ошибок PHP.
//
// По умолчанию \Sentry\init() только создаёт клиент — handlers
// не ставятся. Чтобы Sentry ловил PHP-ошибки И фаталы, нужно явно
// вызвать:
//
//   - registerOnceErrorHandler()       E_NOTICE/WARNING/DEPRECATED через set_error_handler
//   - registerOnceFatalErrorHandler()  E_ERROR/PARSE/CORE/COMPILE через register_shutdown_function
//   - registerOnceExceptionHandler()  необработанные Throwable через set_exception_handler
//
// Все три "Once"-метода идемпотентны — повторные вызовы no-op.
// -----------------------------------------------------------------------------
if (\class_exists(\Sentry\ErrorHandler::class, false) === false
    && \interface_exists(\Sentry\ExceptionMechanism::class, false)
) {
    // сверяемся, что класс SDK подгружен через composer autoload
}
if (\class_exists(\Sentry\ErrorHandler::class)) {
    \Sentry\ErrorHandler::registerOnceErrorHandler();
    \Sentry\ErrorHandler::registerOnceFatalErrorHandler();
    \Sentry\ErrorHandler::registerOnceExceptionHandler();
}

// -----------------------------------------------------------------------------
// 6. Контекст пользователя Bitrix (после авторизации на любом хите).
//    Делается лениво, чтобы не ломать хит, если $USER ещё не инициализирован.
// -----------------------------------------------------------------------------
if ($attachUser) {
    staticLocalUserAttach();
}

/**
 * Подвешивает обработчик на хук ядра, чтобы проставить user-контекст
 * после того, как Bitrix загрузит $USER.
 */
function staticLocalUserAttach(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    // Bitrix даёт возможность повесить обработчик на "OnPageStart" —
    // он вызывается после инициализации $USER и $APPLICATION.
    if (function_exists('AddEventHandler')) {
        AddEventHandler('main', 'OnPageStart', static function (): void {
            try {
                global $USER;
                if (!is_object($USER)) {
                    return;
                }
                if (!method_exists($USER, 'IsAuthorized') || !$USER->IsAuthorized()) {
                    return;
                }
                $userId   = (int)$USER->GetID();
                $login    = (string)$USER->GetLogin();
                $email    = (string)($USER->GetEmail() ?: '');
                $fullName = trim(implode(' ', [
                    (string)($USER->GetFirstName() ?: ''),
                    (string)($USER->GetLastName()  ?: ''),
                ]));
                $isAdmin  = (bool)($USER->IsAdmin() ?? false);

                \Sentry\configureScope(static function (\Sentry\State\Scope $scope) use (
                    $userId, $login, $email, $fullName, $isAdmin
                ): void {
                    $scope->setUser([
                        'id'       => (string)$userId,
                        'username' => $login,
                        'email'    => $email,
                    ]);
                    if ($fullName !== '') {
                        $scope->setExtra('user.full_name', $fullName);
                    }
                    $scope->setTag('user.is_admin', $isAdmin ? 'yes' : 'no');
                });
            } catch (\Throwable $e) {
                // Любая ошибка в attach — не должна ломать хит.
            }
        });
    }
}
