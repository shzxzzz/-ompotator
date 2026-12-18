<?php

namespace App\Services;

use Illuminate\Log\Logger;
use Monolog\LogRecord;

final class PrivateLog
{
    public function __invoke(Logger $log): void
    {
        $logger = $log->getLogger();
        if ($logger instanceof \Monolog\Logger) {
            $logger->pushProcessor(self::sanitize(...));
        }
    }

    public static function sanitize(LogRecord $record): LogRecord
    {
        $error = $record->context['exception'] ?? null;
        $event = $error instanceof \Throwable
            ? get_class($error).' in '.basename($error->getFile()).':'.$error->getLine()
            : 'Application event';

        return $record->with(message: $event, context: [], extra: []);
    }
}
