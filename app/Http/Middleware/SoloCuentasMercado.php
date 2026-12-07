<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Agente Market solo es para Root y las cuentas del Mercado (roles 4 y 6-9; el 5 ya no existe).
 * Las cuentas de Agente Solutions (Admin, Técnico y Cliente internos: roles 1-3) no usan
 * esta API, aunque traigan un token de cuando ambas apps compartían base.
 */
class SoloCuentasMercado
{
    public const ROLES = [0, 4, 6, 7, 8, 9];
    public const MENSAJE = 'Esta cuenta es de Agente Solutions. Entra desde la app interna.';

    public static function esDelMercado($user): bool
    {
        return $user && in_array((int) $user->role_id, self::ROLES, true);
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->bearerToken() ? $request->user('sanctum') : $request->user();
        if (!$user || self::esDelMercado($user) || $request->is('api/logout')) {
            return $next($request);
        }

        return response()->json(['blocked' => true, 'reason' => 'cuenta_interna', 'error' => self::MENSAJE], 403);
    }
}
