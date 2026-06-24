<?php
/**
 * README: ручная установка интеграции в Bitrix-проект.
 * -----------------------------------------------------------------------------
 * Этот файл — для тех, кто НЕ хочет запускать install_to_bitrix.sh, а предпочитает
 * руками. Скрипт install_to_bitrix.sh делает ровно то же самое, что описано ниже.
 *
 * Куда ставить (Bitrix-окружение):
 *   <docroot>/
 *   ├── local/
 *   │   ├── composer.json                           ← из bitrix-integration/composer.json
 *   │   ├── vendor/                                 ← composer install
 *   │   └── php_interface/
 *   │       ├── sentry_init.php                     ← из bitrix-integration/php_interface/
 *   │       └── Filter.php                          ← из bitrix-integration/php_interface/
 *   └── bitrix/
 *       └── templates/<ваш_шаблон>/
 *           └── header.php                          ← добавить сниппет из
 *                                                    bitrix-integration/templates/header.php.snippet
 *
 * 1) Скопировать файлы
 *    cp bitrix-integration/composer.json             <docroot>/local/composer.json
 *    cp bitrix-integration/php_interface/sentry_init.php <docroot>/local/php_interface/sentry_init.php
 *    cp bitrix-integration/php_interface/Filter.php      <docroot>/local/php_interface/Filter.php
 *
 * 2) Установить зависимости (внутри контейнера Bitrix-php)
 *    cd <docroot>/local
 *    composer install --no-dev --optimize-autoloader
 *
 * 3) Подключить в /bitrix/php_interface/init.php (или local/php_interface/init.php,
 *    если Bitrix настроен на локальный init).
 *    В самом начале файла добавить:
 *
 *      <?php
 *      require_once __DIR__ . '/sentry_init.php';
 *
 *    (Если у вас там уже есть код — просто добавьте строку require_once в начало.)
 *
 * 4) Подключить JS в шаблон сайта
 *    Открыть <docroot>/bitrix/templates/<шаблон>/header.php
 *    Сразу после тега <head> или после $APPLICATION->ShowHead() вставить содержимое
 *    bitrix-integration/templates/header.php.snippet.
 *
 * 5) Переменные окружения
 *    В docker-compose вашего Bitrix-php сервиса или в .env, который Bitrix читает,
 *    задать:
 *
 *      SENTRY_DSN=http://<key>@<glitchtip-host>/<project_id>      # для PHP
 *      SENTRY_JS_DSN=http://<key>@<glitchtip-host>/<project_id>   # для JS (обычно тот же DSN)
 *      SENTRY_ENVIRONMENT=production                             # или staging / dev
 *      SENTRY_RELEASE=my-site@1.4.2                              # опционально
 *      SENTRY_TRACES_SAMPLE_RATE=0.1                             # 0.0 - 1.0
 *      SENTRY_IGNORE_404=true
 *      SENTRY_IGNORE_EVAL=true
 *
 * 6) Проверка
 *    Открыть сайт, на любой странице выполнить в консоли браузера:
 *      Sentry.captureException(new Error('Test from browser'));
 *    И в любом месте PHP (временно, в init.php) добавить:
 *      throw new \Exception('Test from Bitrix PHP');
 *    Открыть GlitchTip → Issues → должны появиться оба события.
 *    В Telegram — прийти уведомления (если alert-rule настроен).
 */
