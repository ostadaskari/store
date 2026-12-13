<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

class CartSnapshot
{
    public static function sessionFingerprint(): string
    {
        return hash('sha256', (string) session()->get('_shirazchip_cart_cache_token', ''));
    }

    public static function contentFingerprint(): string
    {
        $items = \Cart::getContent()->map(fn ($item) => [
            'id' => (string) $item->id,
            'quantity' => (int) $item->quantity,
            'price' => (string) $item->price,
            'attributes' => $item->attributes->toArray(),
        ])->sortBy('id')->values()->all();
        return hash('sha256', json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public static function rememberOrderSnapshot(int $orderId, string $sessionFingerprint, string $contentFingerprint): void
    {
        Cache::put('shirazchip:checkout-snapshot:' . $orderId, ['session' => $sessionFingerprint, 'content' => $contentFingerprint], now()->addDays(2));
    }

    public static function orderSnapshot(int $orderId): ?array
    {
        $snapshot = Cache::get('shirazchip:checkout-snapshot:' . $orderId);
        return is_array($snapshot) ? $snapshot : null;
    }

    public static function clearIfUnchanged(int $orderId): bool
    {
        $snapshot = Cache::get('shirazchip:checkout-snapshot:' . $orderId);
        if (!$snapshot || !hash_equals($snapshot['session'], self::sessionFingerprint())) return false;
        if (!hash_equals($snapshot['content'], self::contentFingerprint())) return false;
        \Cart::clear();
        session()->forget('cart.discount');
        return true;
    }
}
