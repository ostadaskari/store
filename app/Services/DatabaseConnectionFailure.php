<?php

namespace App\Services;

use PDOException;
use Throwable;

final class DatabaseConnectionFailure
{
    public static function code(PDOException $exception): ?int
    {
        for ($current = $exception; $current instanceof Throwable; $current = $current->getPrevious()) {
            $driverCode = $current instanceof PDOException ? ($current->errorInfo[1] ?? null) : null;
            foreach ([$driverCode, $current->getCode()] as $code) {
                if (is_numeric($code) && in_array((int) $code, [1040, 1045, 1203, 1226, 2002, 2003, 2006, 2013], true)) {
                    return (int) $code;
                }
            }
            if (str_starts_with((string) $current->getCode(), '08')) return 2002;
        }

        return null;
    }

    public static function safeMessage(Throwable $exception): string
    {
        for ($current = $exception; $current instanceof Throwable; $current = $current->getPrevious()) {
            if ($current instanceof PDOException) {
                $code = self::code($current);
                return $code === null ? 'Database operation failed.' : 'Database connection unavailable. Code: ' . $code;
            }
        }

        return $exception->getMessage();
    }
}
