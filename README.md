# GlitchTip → Telegram мост для Bitrix24

Переиспользуемый репозиторий, который поднимает [GlitchTip](https://glitchtip.com) (self-hosted Sentry-совместимый сборщик ошибок) и проксирует алерты в Telegram.

Подходит для **коробочного Bitrix24** (нужен доступ к `/bitrix/php_interface/` и шаблонам сайта).

## Что внутри

```
glitchtip-bitrix-integration/
├── docker-compose.yml          # GlitchTip + Postgres + Redis + webhook-receiver
├── .env.example                # все переменные (секреты — в .env, в git не уходит)
├── webhook/                    # PHP-приёмник: GlitchTip alert → Telegram Bot API
│   ├── Dockerfile
│   ├── index.php               # роутер
│   └── notify.php              # парсинг payload + отправка в Telegram
├── bitrix-integration/         # файлы, которые копируются в проект Bitrix
│   ├── composer.json           # sentry/sentry + autoload
│   ├── php_interface/
│   │   ├── sentry_init.php     # инициализация SDK + user-контекст + фильтры
│   │   └── Filter.php          # beforeSend для Bitrix-шума
│   ├── templates/
│   │   └── header.php.snippet  # вставка Sentry JS-агента в header.php шаблона
│   └── README.md               # ручная установка (если не хочешь setup-скрипт)
├── scripts/
│   ├── setup.sh                # поднять GlitchTip + webhook одной командой
│   ├── install_to_bitrix.sh    # применить интеграцию к Bitrix-проекту
│   ├── test_php_error.php      # тест: кинуть PHP-ошибку в GlitchTip
│   └── test_js_error.html      # тест: кинуть JS-ошибку в GlitchTip
├── docs/
│   ├── glitchtip-setup.md
│   └── telegram-bot.md
└── README.md                   # ← ты здесь
```

## Схема

```
┌──────────┐  Sentry SDK  ┌──────────┐   alert webhook   ┌──────────┐  Bot API  ┌──────────┐
│ Bitrix24 ├──────────────►│ GlitchTip├─────────────────►│  webhook ├──────────►│ Telegram │
│ (PHP+JS) │               │ (Docker) │   (POST /notify)  │ receiver │           │          │
└──────────┘               └──────────┘                   └──────────┘           └──────────┘
```

## Быстрый старт

### 1. Поднять GlitchTip + webhook

```bash
cd glitchtip-bitrix-integration

cp .env.example .env
# Отредактируй .env: задай POSTGRES_PASSWORD, SECRET_KEY, TELEGRAM_BOT_TOKEN, TELEGRAM_CHAT_ID

./scripts/setup.sh
```

Скрипт поднимет контейнеры, дождётся старта GlitchTip, проверит webhook → Telegram.

Затем открой `http://localhost:8000` (или что указал в `GLITCHTIP_DOMAIN`):
- зарегистрируй admin-юзера
- создай проект (тип Sentry-compatible)
- скопируй DSN вида `http://<key>@<host>/<project_id>`
- в Projects -> Settings на вашем проекте → Блок Project Alerts → Create New Alert:
  - Нажать на  Add An Alert Recipient 
  - Condition: *An event is seen with level >= error*
  - Recipient Type: *General (slack-compatible) Webhook*
  - Webhook URL: `http://webhook-receiver:8080/notify` ⚠️ **это docker-имя контейнера, не localhost!**

### 2. Подключить Bitrix-проект

В `.env` Bitrix-проекта (или в docker-compose его php-сервиса) добавь:

```env
SENTRY_DSN=http://<key>@<host>/<project_id>      # тот же DSN
SENTRY_JS_DSN=http://<key>@<host>/<project_id>   # тот же DSN
SENTRY_ENVIRONMENT=production
SENTRY_TRACES_SAMPLE_RATE=0.1
SENTRY_IGNORE_404=true
SENTRY_IGNORE_EVAL=true
```

Запусти установщик (он сам скопирует файлы, поставит Composer-зависимости, модифицирует `init.php`):

```bash
cd <bitrix-docroot>                 # путь к корню Bitrix (где /bitrix/ и /local/)
<путь к репо>/scripts/install_to_bitrix.sh . --php-container=<имя контейнера php>
```

После установки в `<bitrix-docroot>/bitrix/templates/<шаблон>/header.php` добавь сниппет из `bitrix-integration/templates/header.php.snippet` (установщик подскажет).

### 3. Тест

Положи `scripts/test_php_error.php` в корень Bitrix и открой в браузере:
`https://<твой-битрикс>/test_php_error.php`

В GlitchTip → Issues должно появиться событие. В Telegram — уведомление.

Аналогично для JS: `scripts/test_js_error.html` → открыть в браузере → передать `?dsn=...` в URL.

## Где какие DSN и почему

- **PHP-агент (Bitrix-server)**: DSN вида `http://<key>@host.docker.internal:8000/<project_id>`.
  Если Bitrix-php в Docker, а GlitchTip поднят на хосте — `host.docker.internal` корректно резолвится в Docker Desktop (Windows/Mac).
- **JS-агент (браузер)**: DSN вида `http://<key>@localhost:8000/<project_id>`.
  Браузер ходит на публичный URL GlitchTip.

Удобнее всего держать **один и тот же DSN в обоих местах** — публичный ключ всё равно предназначен для клиента, и webhook-секрет идёт отдельным каналом (если используешь).

## Переменные окружения Bitrix

| Переменная | Дефолт | Описание |
|---|---|---|
| `SENTRY_DSN` | — | обязательно. DSN проекта из GlitchTip |
| `SENTRY_JS_DSN` | — | DSN для JS-агента. Обычно = SENTRY_DSN |
| `SENTRY_ENVIRONMENT` | `production` | `production` \| `staging` \| `dev` |
| `SENTRY_RELEASE` | (из `VERSION`) | например `site@1.4.2` |
| `SENTRY_TRACES_SAMPLE_RATE` | `0.1` | доля трейсов для performance |
| `SENTRY_PROFILES_SAMPLE_RATE` | `0.0` | профилирование (тяжёлое) |
| `SENTRY_SEND_DEFAULT_PII` | `false` | true — добавлять IP и user-agent в события |
| `SENTRY_BEFORE_SEND_FILTER` | `true` | включить фильтр шума (`Filter.php`) |
| `SENTRY_IGNORE_404` | `true` | не слать 404-ошибки |
| `SENTRY_IGNORE_EVAL` | `true` | не слать ошибки из `eval()` |
| `SENTRY_ATTACH_USER` | `true` | добавлять user-контекст (ID, login) |

## Безопасность

- **`.env` в git не уходит** (см. `.gitignore`).
- **WEBHOOK_SECRET** (опционально) — если задашь в `.env` и в alert-rule, webhook-receiver будет отклонять запросы без подписи.
- **Sentry SDK** рассчитан на то, что при недоступности GlitchTip он **молча деградирует** — сайт не падает. Проверь это на тестовом хите без сети.
- **Telegram bot**: рекомендую завести отдельного бота, который пишет в закрытый чат/канал, куда есть доступ только у команды.

## Что умеет фильтр (`Filter.php`)

Игнорирует:
- 404-ошибки (URL содержит `/404.php`)
- ошибки из `eval()` (eval'd code)
- `Bitrix\Main\ObjectNotFoundException`, `Bitrix\Main\ArgumentException` (типичный шум)
- CSRF / invalid session

Всё остальное — отправляется. Поправить под себя — в `bitrix-integration/php_interface/Filter.php`.

## Применение в нескольких проектах

Сам репозиторий — переиспользуемый. На другом Bitrix-проекте:

```bash
git clone <этот-репо> /opt/glitchtip-bridge
cd /opt/glitchtip-bridge
# .env уже настроен с DSN этого проекта
docker compose up -d

cd <bitrix-docroot>
/opt/glitchtip-bridge/scripts/install_to_bitrix.sh . --php-container=<php>
```

DSN у каждого Bitrix-проекта свой (создаёшь проект в GlitchTip), но стек один.

## Частые вопросы

**GlitchTip упал, битрикс не ломается?**
Да, Sentry SDK спроектирован с graceful degradation. При сетевой ошибке он не выбрасывает исключение, а просто молча теряет событие.

**Где смотреть события, которые не дошли?**
Локальный лог: `docker compose logs glitchtip-web`. Если событие ушло в webhook, но не пришло в Telegram — `docker compose logs webhook-receiver`.

**Как включить нативную интеграцию GlitchTip ↔ Telegram (без webhook-прокси)?**
В `.env` GlitchTip задай `SENTRY_PLUGINS=telegram` и перезапусти. Но это менее стабильно, чем наш прокси, поэтому оставлено выключенным.

**Можно ли слать в Slack/Discord/PagerDuty вместо Telegram?**
Да. Поменяй `webhook/notify.php` на нужный канал. Или поставь параллельно несколько webhook-ов через GlitchTip Alerts.

## Документация

- [docs/glitchtip-setup.md](docs/glitchtip-setup.md) — подробно про GlitchTip
- [docs/telegram-bot.md](docs/telegram-bot.md) — как создать бота и получить chat_id
