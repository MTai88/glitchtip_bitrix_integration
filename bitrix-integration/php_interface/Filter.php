<?php
/**
 * Фильтр событий Sentry: убираем шум, специфичный для Bitrix.
 *
 * Вызывается из before_send в sentry_init.php.
 * Возвращает null, чтобы выбросить событие, или $event чтобы отправить.
 */

declare(strict_types=1);

namespace Local\GlitchTipBridge;

use Sentry\Event;
use Sentry\EventHint;
use Sentry\ExceptionMechanism;

final class Filter
{
    /**
     * @param array{ignore_404: bool, ignore_eval: bool} $opts
     */
    public static function apply(Event $event, ?EventHint $hint, array $opts): ?Event
    {
        // 1) Игнорируем 404-ошибки
        if ($opts['ignore_404'] && self::isHttp404($event)) {
            return null;
        }

        // 2) Игнорируем eval()/assert() — обычно это шум от минификаторов
        if ($opts['ignore_eval'] && self::hasEvalFrame($event)) {
            return null;
        }

        // 3) Игнорируем Deprecated и notice-уровень, если явно попало
        $exc = self::getMainException($event);
        if ($exc !== null) {
            $type = $exc['type'] ?? '';
            $value = $exc['value'] ?? '';

            // Часто Bitrix любит бросать NotFoundException — не шлём в GlitchTip
            if ($type === 'Bitrix\\Main\\ObjectNotFoundException'
                || $type === 'Bitrix\\Main\\ArgumentException'
                || str_contains($value, 'Object not found')
            ) {
                return null;
            }

            // CSRF/Session — типичный шум ботов
            if (str_contains($value, 'CSRF')
                || str_contains($value, 'Invalid session')
            ) {
                return null;
            }
        }

        return $event;
    }

    private static function isHttp404(Event $event): bool
    {
        $url = $event->getRequest() ? $event->getRequest()->getUrl() : '';
        // Bitrix часто отдаёт 404 без явного тега — пробуем по request
        if ($url !== '' && stripos($url, '/404.php') !== false) {
            return true;
        }
        return false;
    }

    private static function hasEvalFrame(Event $event): bool
    {
        $exc = self::getMainException($event);
        if ($exc === null) {
            return false;
        }
        $frames = $exc['stacktrace']['frames'] ?? [];
        foreach ($frames as $frame) {
            // Sentry 4.x: $frame — это \Sentry\Frame (объект), а не массив.
            $abs = is_array($frame)
                ? (string)($frame['abs_path'] ?? '')
                : (string)$frame->getAbsoluteFilePath();
            if (str_contains($abs, "eval()'d code")) {
                return true;
            }
        }
        return false;
    }

    private static function getMainException(Event $event): ?array
    {
        $exceptions = $event->getExceptions();
        if (empty($exceptions)) {
            return null;
        }
        $first = $exceptions[0];
        // В Sentry 4.x значение — ExceptionDataBag, поэтому нормализуем в массив
        if (is_object($first) && method_exists($first, 'getType')) {
            return [
                'type'       => (string)$first->getType(),
                'value'      => (string)$first->getValue(),
                'stacktrace' => self::stacktraceToArray($first->getStacktrace()),
            ];
        }
        if (is_array($first)) {
            return $first;
        }
        return null;
    }

    private static function stacktraceToArray($st): array
    {
        if ($st === null) {
            return [];
        }
        if (is_array($st)) {
            return $st;
        }
        if (is_object($st) && method_exists($st, 'getFrames')) {
            return ['frames' => $st->getFrames()];
        }
        return [];
    }
}
