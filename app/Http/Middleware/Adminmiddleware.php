<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Support\Facades\Auth;
class Adminmiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (Auth::check() && Auth::user()->is_admin == 1) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            if (Auth::check()) {
                return response()->json(['message' => 'برای انجام این عملیات دسترسی مدیر لازم است.'], 403);
            }

            $referer = $request->headers->get('referer');
            $refererParts = $referer ? parse_url($referer) : false;
            $refererPath = is_array($refererParts) ? ($refererParts['path'] ?? '') : '';

            if (is_array($refererParts)
                && isset($refererParts['host'])
                && strcasecmp($refererParts['host'], $request->getHost()) === 0
                && (int) ($refererParts['port'] ?? $request->getPort()) === $request->getPort()
                && ($refererPath === '/admin' || str_starts_with($refererPath, '/admin/'))) {
                $intendedUrl = $request->getSchemeAndHttpHost() . $refererPath;
                if (!empty($refererParts['query'])) {
                    $intendedUrl .= '?' . $refererParts['query'];
                }

                $request->session()->put('url.intended', $intendedUrl);
            }

            return response()->json(['message' => 'لطفاً دوباره وارد پنل مدیریت شوید.'], 401);
        }

        // For page requests, clear the session and send to login.
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('admin.login');
    }
}
