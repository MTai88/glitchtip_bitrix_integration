# Telegram-бот: создание и получение chat_id

## Шаг 1: Создать бота

1. Открой `@BotFather` в Telegram
2. `/newbot`
3. Введи имя бота (например, `GlitchTip Alerts`)
4. Введи username (например, `glitchtip_alerts_bot`)
5. Скопируй **токен** (формат `110201543:AAHdqTcvCH1vGWJxfSeofSAs0K5PALDsaw`)

Токен → в `.env` стека как `TELEGRAM_BOT_TOKEN`.

## Шаг 2: Получить chat_id

### Для личного чата

1. Открой своего бота и нажми **Start**
2. Открой в браузере (подставь свой токен):
   ```
   https://api.telegram.org/bot<ТОКЕН>/getUpdates
   ```
3. Найди в JSON блок `chat.id` — это твой `TELEGRAM_CHAT_ID`.

### Для группы

1. Добавь бота в группу
2. Дай ему право постить сообщения (можно ограничить — он пишет только то, что прислал webhook)
3. Сделай любое сообщение в группе от своего имени
4. Открой:
   ```
   https://api.telegram.org/bot<ТОКЕН>/getUpdates
   ```
5. `chat.id` для группы начинается с `-` (например, `-1001234567890`)

### Альтернатива: бот-помощник

Бот `@userinfobot` показывает `chat.id` для личного чата. Для группы — добавь `@RawDataBot` в группу, отправь любое сообщение, в JSON будет `chat.id`.

## Шаг 3: Проверить

```bash
curl -X POST https://api.telegram.org/bot<ТОКЕН>/sendMessage \
     -H 'Content-Type: application/json' \
     -d '{"chat_id": "<ID>", "text": "GlitchTip says hello"}'
```

Должно прийти сообщение в указанный чат.

## Проверка webhook-приёмника

После запуска стека:

```bash
curl http://localhost:8088/health
# {"status":"ok","time":"2026-06-24T15:00:00+00:00"}

curl http://localhost:8088/test
# {"ok":true,"http":200,"message_id":42}
```

В Telegram должно прийти тестовое сообщение "GlitchTip → Telegram webhook работает".

## Безопасность

- **Токен бота = секрет.** Не коммить его, не логируй.
- Для production рекомендую завести **отдельного бота** и **отдельный закрытый канал/группу** для алертов.
- Закрепи в `.env` право: в docker-compose этот файл монтируется с `:ro`.
- Не забудь про `WEBHOOK_SECRET` в GlitchTip alert — это защитит webhook-эндпоинт от подделки.
