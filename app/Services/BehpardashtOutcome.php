<?php

namespace App\Services;

class BehpardashtOutcome
{
    public static function isSuccess(string $code): bool
    {
        return in_array($code, ['0', '43', '45'], true);
    }

    public static function isDefinitivePayRequestFailure(string $code): bool
    {
        // Only clear request rejections are definitive; duplicate and transport/system outcomes are excluded.
        return in_array($code, ['11', '12', '13', '14', '15', '16', '17', '18', '19', '21', '23', '24', '25', '32', '33', '35', '98', '111', '114', '115', '412', '413', '417'], true);
    }

    public static function isDefinitiveCallbackFailure(string $code): bool
    {
        return in_array($code, ['11', '12', '13', '14', '15', '16', '17', '18', '19', '42', '48', '114', '115'], true);
    }

    public static function isDefinitiveVerificationFailure(string $code): bool
    {
        // Verification errors that do not conclusively establish a failed payment stay uncertain.
        return in_array($code, ['42', '44', '48'], true);
    }
}
