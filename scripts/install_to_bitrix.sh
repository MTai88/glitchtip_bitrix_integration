#!/usr/bin/env bash
# =============================================================================
# install_to_bitrix.sh
# -----------------------------------------------------------------------------
# Применяет GlitchTip/Sentry интеграцию к Bitrix-проекту.
#
# Использование:
#   ./scripts/install_to_bitrix.sh /path/to/bitrix-docroot
#   ./scripts/install_to_bitrix.sh /path/to/bitrix-docroot --php-container=bitrix-php
#
# Что делает:
#   1. Копирует local/php_interface/sentry_init.php и Filter.php
#   2. Копирует local/composer.json
#   3. Запускает composer install (внутри Bitrix-php контейнера или локально)
#   4. Модифицирует bitrix/php_interface/init.php:
#      - вставляет require_once './sentry_init.php'; в начало (если ещё нет)
#   5. Показывает инструкцию по header.php и env-переменным
#
# Запускать с хоста, на котором есть docker (если php в контейнере) или с composer.
# =============================================================================

set -euo pipefail

# -----------------------------------------------------------------------------
# Цвета и логирование
# -----------------------------------------------------------------------------
RED='\033[0;31m'
GRN='\033[0;32m'
YEL='\033[1;33m'
BLU='\033[0;34m'
NC='\033[0m'

log()  { printf "${BLU}[setup]${NC} %s\n" "$*"; }
ok()   { printf "${GRN}[ok]${NC} %s\n" "$*"; }
warn() { printf "${YEL}[warn]${NC} %s\n" "$*"; }
die()  { printf "${RED}[fatal]${NC} %s\n" "$*" >&2; exit 1; }

# -----------------------------------------------------------------------------
# Аргументы
# -----------------------------------------------------------------------------
BITRIX_ROOT=""
PHP_CONTAINER=""
RUN_AS_USER="www-data"

usage() {
    cat <<'USAGE'
Usage: install_to_bitrix.sh <bitrix-docroot> [options]

Options:
  --php-container=NAME   Run composer install inside this docker container.
                         (use when PHP runs in a container)
  --user=USERNAME        Run composer as this user inside container (default: www-data)
  --skip-composer        Skip composer install (only copy files)
  --no-color             Disable colored output

Example:
  install_to_bitrix.sh /home/dev/projects/bitrix24_test/www
  install_to_bitrix.sh /home/dev/projects/bitrix24_test/www --php-container=bitrix-php
USAGE
    exit 1
}

while [ $# -gt 0 ]; do
    case "$1" in
        --php-container=*) PHP_CONTAINER="${1#*=}" ;;
        --user=*)          RUN_AS_USER="${1#*=}" ;;
        --skip-composer)   SKIP_COMPOSER=1 ;;
        --no-color)        RED=''; GRN=''; YEL=''; BLU=''; NC='' ;;
        -h|--help)         usage ;;
        -*)                die "Unknown option: $1" ;;
        *)
            if [ -z "$BITRIX_ROOT" ]; then
                BITRIX_ROOT="$1"
            else
                die "Unexpected argument: $1"
            fi
            ;;
    esac
    shift
done

[ -n "$BITRIX_ROOT" ] || usage
[ -d "$BITRIX_ROOT" ] || die "Bitrix docroot not found: $BITRIX_ROOT"
[ -d "$BITRIX_ROOT/bitrix" ] || die "Not a Bitrix install (no /bitrix/ dir): $BITRIX_ROOT"

# Нормализуем путь
BITRIX_ROOT="$(cd "$BITRIX_ROOT" && pwd)"

# Откуда мы запущены — определяем REPO_ROOT
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$SCRIPT_DIR/.." && pwd)"

log "Bitrix docroot:  $BITRIX_ROOT"
log "Repo root:       $REPO_ROOT"

# -----------------------------------------------------------------------------
# 1. Копируем файлы в local/
# -----------------------------------------------------------------------------
LOCAL_DIR="$BITRIX_ROOT/local"
PHP_IF_DIR="$LOCAL_DIR/php_interface"
mkdir -p "$PHP_IF_DIR"

log "Copying PHP integration files → $PHP_IF_DIR"
cp -f "$REPO_ROOT/bitrix-integration/php_interface/sentry_init.php" "$PHP_IF_DIR/sentry_init.php"
cp -f "$REPO_ROOT/bitrix-integration/php_interface/Filter.php"      "$PHP_IF_DIR/Filter.php"
ok "sentry_init.php + Filter.php"

log "Copying composer.json → $LOCAL_DIR"
cp -f "$REPO_ROOT/bitrix-integration/composer.json" "$LOCAL_DIR/composer.json"
ok "composer.json"

# -----------------------------------------------------------------------------
# 2. composer install
# -----------------------------------------------------------------------------
if [ -z "${SKIP_COMPOSER:-}" ]; then
    if [ -n "$PHP_CONTAINER" ]; then
        log "Running composer install inside container: $PHP_CONTAINER"
        docker exec -u "$RUN_AS_USER" "$PHP_CONTAINER" \
            sh -c "cd $LOCAL_DIR && composer install --no-dev --optimize-autoloader --no-interaction"
    elif command -v composer >/dev/null 2>&1; then
        log "Running composer install locally"
        (cd "$LOCAL_DIR" && composer install --no-dev --optimize-autoloader --no-interaction)
    else
        warn "composer not found. Установите composer и выполните:"
        warn "    cd $LOCAL_DIR && composer install --no-dev --optimize-autoloader"
        warn "Либо запустите этот скрипт с --php-container=<имя контейнера>"
    fi
else
    log "Skipping composer install (--skip-composer)"
fi

# -----------------------------------------------------------------------------
# 3. Модифицируем init.php
# -----------------------------------------------------------------------------
INIT_PHP="$BITRIX_ROOT/bitrix/php_interface/init.php"
LOCAL_INIT_PHP="$PHP_IF_DIR/init.php"

# Bitrix сначала подключает /bitrix/php_interface/init.php, потом /local/php_interface/init.php
# Подключаем наш файл из /bitrix/php_interface/init.php — это самый ранний хук.

SENTINEL="require_once __DIR__ . '/sentry_init.php';"

if [ -f "$INIT_PHP" ]; then
    if grep -Fq "$SENTINEL" "$INIT_PHP"; then
        ok "init.php already contains require sentry_init.php — skip"
    else
        log "Patching $INIT_PHP"
        # Создаём бэкап
        cp -p "$INIT_PHP" "$INIT_PHP.bak.$(date +%Y%m%d%H%M%S)"
        # Вставляем в самое начало (после <?php)
        TMP_FILE="$(mktemp)"
        # Извлекаем первую строку (<?php) и вставляем require после неё
        awk -v req="$SENTINEL" '
            NR == 1 && /^\s*<\?php/ { print; print req; next }
            NR == 1                 { print "<?php"; print req; print; next }
                                   { print }
        ' "$INIT_PHP" > "$TMP_FILE"
        mv "$TMP_FILE" "$INIT_PHP"
        ok "init.php patched (backup created)"
    fi
else
    log "init.php not found, creating $INIT_PHP"
    cat > "$INIT_PHP" <<'PHP'
<?php
require_once __DIR__ . '/sentry_init.php';
PHP
    ok "init.php created"
fi

# -----------------------------------------------------------------------------
# 4. Подсказка про header.php
# -----------------------------------------------------------------------------
cat <<EOF

${GRN}=== Что осталось сделать вручную ===${NC}

1. ${YEL}JS-агент${NC}: откройте шаблон сайта
     $BITRIX_ROOT/bitrix/templates/<ваш_шаблон>/header.php
   и сразу после <head> (или после \$APPLICATION->ShowHead()) вставьте содержимое
     $REPO_ROOT/bitrix-integration/templates/header.php.snippet

2. ${YEL}Переменные окружения${NC}: в docker-compose Bitrix-проекта (php-сервис) или в .env,
   добавьте:
     SENTRY_DSN=http://<key>@<glitchtip-host>/<project_id>
     SENTRY_JS_DSN=http://<key>@<glitchtip-host>/<project_id>
     SENTRY_ENVIRONMENT=production
     SENTRY_TRACES_SAMPLE_RATE=0.1
     SENTRY_IGNORE_404=true
     SENTRY_IGNORE_EVAL=true
   Подсказки по DSN см. в $REPO_ROOT/README.md

3. ${YEL}Перезапустите${NC} Bitrix-php контейнер (если меняли env):
     docker compose restart php

4. ${YEL}Проверка${NC}:
     - PHP:  добавьте в /bitrix/php_interface/init.php временно строку
             throw new \\Exception('Sentry test from Bitrix PHP');
             Откройте любую страницу сайта. Удалите строку.
     - JS:   в консоли браузера выполните
             Sentry.captureException(new Error('Sentry test from browser'));
     - GlitchTip → Issues → события должны появиться в течение 5 сек.
     - В Telegram — прийти уведомление (если alert настроен).

${GRN}Готово.${NC}
EOF
