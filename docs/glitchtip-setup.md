# GlitchTip: развёртывание и администрирование

## Что это

GlitchTip — open-source альтернатива Sentry, приёмник ошибок от приложений (PHP, JS, Python, ...). Совместим с Sentry SDK, поэтому в Bitrix используется обычный `sentry/sentry`.

## Запуск

```bash
cp .env.example .env
# Заполни:
#   POSTGRES_PASSWORD — пароль БД
#   SECRET_KEY        — django-секрет (openssl rand -hex 50)
#   TELEGRAM_BOT_TOKEN, TELEGRAM_CHAT_ID — для webhook-receiver
./scripts/setup.sh
```

После старта доступен на `http://localhost:${GLITCHTIP_PORT:-8000}`.

## Создание проекта

1. Зарегистрируй admin-юзера (первый вход).
2. Создай проект: **Projects → New Project**.
3. Скопируй **DSN** (Settings → Client Keys → DSN).
   Формат: `http://<public_key>@<glitchtip-host>/<project_id>`

## Создание alert'а

**Project → Settings → Alerts → Create Alert Rule**

### Вариант A: Webhook → наш приёмник (рекомендуется)

- **Name**: `All errors → Telegram`
- **When**: *An event is seen with these conditions*
  - Level: `error` or higher (или без фильтра — все события)
- **Then**: *Send a webhook via [your integration]*
- **Webhook URL** (внутри docker-сети!): `http://webhook-receiver:8080/notify`
  - ВАЖНО: с точки зрения GlitchTip внутри контейнера это `webhook-receiver`, а не `localhost`.
  - Если у тебя свой внешний URL — тогда `https://your-public-host/notify`.
- **Webhook secret** (опционально): строка, которая должна совпадать с `WEBHOOK_SECRET` в `.env` стека.

### Вариант B: Нативная интеграция (менее стабильно)

В `.env` GlitchTip:
```env
SENTRY_PLUGINS=telegram
```
Плюс настроить плагин через админку. Не рекомендую — нативная поддержка Telegram в Sentry/GlitchTip отстаёт и иногда ломается.

## Сети и резолвинг

- GlitchTip и webhook-receiver находятся в общей сети `glitchtip-net`.
- GlitchTip видит webhook-receiver по имени `webhook-receiver` (через docker DNS).
- Из Bitrix-php (другой docker-compose) GlitchTip доступен по:
  - `host.docker.internal:<port>` (если Bitrix запущен в Docker Desktop)
  - `<внешний-ip>:<port>` (если на другой машине)
  - `glitchtip-web:<port>` (если они в одной external сети)

## Бэкапы

PostgreSQL — единственное, что нужно бэкапить:

```bash
docker exec glitchtip-postgres pg_dump -U glitchtip glitchtip > backup_$(date +%F).sql
```

Восстановление:
```bash
cat backup_2026-06-24.sql | docker exec -i glitchtip-postgres psql -U glitchtip -d glitchtip
```

## Обновление

```bash
# Подтянуть новые образы
docker compose pull

# Перезапустить с rolling-обновлением
docker compose up -d
```

GlitchTip применяет миграции БД автоматически при старте.

## Логи

```bash
docker compose logs -f glitchtip-web         # основной лог
docker compose logs -f glitchtip-worker      # celery
docker compose logs -f webhook-receiver      # наш PHP-прокси
```

## Расширенные настройки

Полный список переменных GlitchTip: <https://glitchtip.readthedocs.io/en/latest/environment/>

Часто полезные:

```env
# Часовой пояс
GLITCHTIP_TIME_ZONE=Europe/Moscow

# Email для invite
EMAIL_URL=smtp://user:pass@smtp.example.com:587

# Запретить самостоятельную регистрацию после бутстрапа
ENABLE_USER_REGISTRATION=false
```
