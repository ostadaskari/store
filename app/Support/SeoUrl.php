<?php

namespace App\Support;

class SeoUrl
{
    public static function route(string $name, mixed $parameters = []): string
    {
        return 'https://shirazchip.ir' . route($name, $parameters, false);
    }
}
