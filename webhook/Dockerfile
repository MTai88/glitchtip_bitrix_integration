FROM mirror.gcr.io/library/php:8.3-cli-alpine

# Системные зависимости
RUN apk add --no-cache \
        curl \
        tini \
    && docker-php-ext-install -j$(nproc) opcache

# Production-INI
RUN { \
        echo 'display_errors=Off'; \
        echo 'log_errors=On'; \
        echo 'error_log=/dev/stderr'; \
        echo 'expose_php=Off'; \
        echo 'memory_limit=128M'; \
        echo 'max_execution_time=10'; \
        echo 'opcache.enable=1'; \
        echo 'opcache.enable_cli=1'; \
        echo 'opcache.memory_consumption=64'; \
        echo 'opcache.max_accelerated_files=10000'; \
    } > /usr/local/etc/php/php.ini

# Тулзы для диагностики в контейнере (минимально, не для прода)
RUN apk add --no-cache bash

WORKDIR /app

# Сначала копируем ТОЛЬКО код, без env-файлов
COPY index.php ./
COPY notify.php ./

# Порт встроенного PHP-сервера
EXPOSE 8080

# tini — корректная обработка сигналов
ENTRYPOINT ["/sbin/tini", "--"]

# Встроенный PHP-сервер. Router = index.php, fallback на notify.php
# для путей вида /notify
CMD ["php", "-S", "0.0.0.0:8080", "-t", "/app", "/app/index.php"]
