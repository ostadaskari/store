<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class CartCacheStorage
{
    private function key(string $key): string
    {
        $token = session()->get('_shirazchip_cart_cache_token');
        if (!$token) {
            $token = (string) Str::uuid();
            session()->put('_shirazchip_cart_cache_token', $token);
        }
        return 'shirazchip:cart:' . $token . ':' . $key;
    }

    public function get(string $key, $default = null)
    {
        return Cache::get($this->key($key), $default);
    }

    public function put(string $key, $value): void
    {
        Cache::put($this->key($key), $value, now()->addDays(30));
    }
}
