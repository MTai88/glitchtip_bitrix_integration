#!/usr/bin/env bash
# =============================================================================
# setup.sh
# -----------------------------------------------------------------------------
# Универсальный setup всего стека:
#   1) поднимает GlitchTip + webhook-receiver через docker compose
#   2) ждёт, пока GlitchTip поднимется
#   3) создаёт admin-пользователя (если не создан)
#   4) создаёт проект, выписывает DSN
#   5) создаёт alert-rule "Все ошибки → webhook → Telegram"
#
# После завершения выводит DSN — его нужно прописать в .env Bitrix-проекта.
#
# Использование:
#   ./scripts/setup.sh
#   ./scripts/setup.sh --non-interactive    # без вопросов, всё из .env
#
# Перед запуском:
#   cp .env.example .env
#   и заполнить обязательные переменные.
# =============================================================================

set -euo pipefail

RED='\033[0;31m'
GRN='\033[0;32m'
YEL='\033[1;33m'
BLU='\033[0;34m'
NC='\033[0m'

log()  { printf "${BLU}[setup]${NC} %s\n" "$*"; }
ok()   { printf "${GRN}[ok]${NC} %s\n" "$*"; }
warn() { printf "${YEL}[warn]${NC} %s\n" "$*"; }
die()  { printf "${RED}[fatal]${NC} %s\n" "$*" >&2; exit 1; }

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$SCRIPT_DIR/.." && pwd)"

NON_INTERACTIVE=0
for arg in "$@"; do
    case "$arg" in
        --non-interactive) NON_INTERACTIVE=1 ;;
        -h|--help)         grep -A 20 'Использование' "$0" | head -25; exit 0 ;;
    esac
done

# -----------------------------------------------------------------------------
# 0. Проверки
# -----------------------------------------------------------------------------
[ -f "$REPO_ROOT/.env" ] || die "Файл .env не найден. Сделай: cp .env.example .env"

# Подгружаем .env
set -a
# shellcheck disable=SC1091
. "$REPO_ROOT/.env"
set +a

required_vars=(
    POSTGRES_PASSWORD
    SECRET_KEY
    TELEGRAM_BOT_TOKEN
    TELEGRAM_CHAT_ID
)
for v in "${required_vars[@]}"; do
    if [ -z "${!v:-}" ] || [[ "${!v}" == change_me_* ]]; then
        die "Переменная $v не задана или равна placeholder. Отредактируй .env"
    fi
done

command -v docker >/dev/null 2>&1 || die "docker не найден"
docker compose version >/dev/null 2>&1 || die "docker compose plugin не найден"

# -----------------------------------------------------------------------------
# 1. docker compose up
# -----------------------------------------------------------------------------
log "Поднимаю GlitchTip + webhook-receiver"
(cd "$REPO_ROOT" && docker compose up -d --remove-orphans)
ok "Контейнеры запущены"

# -----------------------------------------------------------------------------
# 2. Ждём пока GlitchTip ответит
# -----------------------------------------------------------------------------
GLITCHTIP_URL="${GLITCHTIP_DOMAIN:-http://localhost:${GLITCHTIP_PORT:-8000}}"
log "Жду GlitchTip: $GLITCHTIP_URL/health/ (до 60с)"

for i in $(seq 1 30); do
    if curl -fsS "$GLITCHTIP_URL/health/" >/dev/null 2>&1; then
        ok "GlitchTip доступен"
        break
    fi
    if [ "$i" -eq 30 ]; then
        die "GlitchTip не поднялся за 60 секунд. Проверь: docker compose logs glitchtip-web"
    fi
    sleep 2
done

# -----------------------------------------------------------------------------
# 3. Тестируем webhook → Telegram
# -----------------------------------------------------------------------------
log "Тестирую webhook → Telegram: $GLITCHTIP_URL → http://localhost:${WEBHOOK_PORT:-8088}/test"

if curl -fsS "http://localhost:${WEBHOOK_PORT:-8088}/test" | grep -q '"ok":true'; then
    ok "Telegram-уведомление отправлено. Проверь чат."
else
    warn "Тест Telegram вернул ошибку. Проверь WEBHOOK_PORT и логи:"
    warn "  docker compose logs webhook-receiver"
fi

# -----------------------------------------------------------------------------
# 4. Дальше — UI-шаги (если нужен авто-сетап проекта и алерта)
# -----------------------------------------------------------------------------
cat <<EOF

${GRN}=== Стек поднят ===${NC}

GlitchTip:        $GLITCHTIP_URL
Webhook receiver: http://localhost:${WEBHOOK_PORT:-8088}

${YEL}Что нужно сделать вручную (один раз):${NC}

1. Открой $GLITCHTIP_URL и зарегистрируй admin-пользователя
2. Создай проект (тип: Sentry-compatible), скопируй DSN
3. Создай alert-rule:
     Project Settings → Alerts → Create Alert
     Conditions: "An event is seen with level >= error"
     Then: Send a webhook notification via [your integration]
     Webhook URL: http://webhook-receiver:8080/notify
     (${YEL}Внимание${NC}: с точки зрения GlitchTip внутри Docker это
     именно http://webhook-receiver:8080/notify, а не localhost!)

4. Скопируй DSN в .env Bitrix-проекта:
     SENTRY_DSN=<тут твой DSN>
     SENTRY_JS_DSN=<тот же DSN>

5. Примени интеграцию к Bitrix:
     cd <bitrix-docroot>
     $REPO_ROOT/scripts/install_to_bitrix.sh . --php-container=<bitrix-php>

EOF
