<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Cuánto se guardan los registros que crecen solos (sin cron: el scheduler no corre en Railway).
 *
 * Cada limpieza corre como máximo una vez al día, cuando alguien usa la pantalla que la genera,
 * y borra por tandas para no frenar la petición. Si quedan más, sigue al día siguiente.
 * El GPS (30 días) ya lo limpia LiveLocationController al abrir el mapa del equipo.
 */
final class Retencion
{
    public const DIAS_ACCESOS_MAPA = 90;
    public const DIAS_NOTIFICACIONES_LEIDAS = 60;
    public const DIAS_SESIONES_SIN_USO = 60;

    private const TANDA = 1000;
    private const TANDAS_POR_DIA = 5;

    /** Registro de quién vio el mapa en vivo: 90 días. */
    public static function accesosMapa(): int
    {
        return self::unaVezAlDia('accesos_mapa', function () {
            $limite = now()->subDays(self::DIAS_ACCESOS_MAPA);
            return self::borrarPorTandas(fn () => DB::table('location_access_logs')
                ->where('created_at', '<', $limite)->limit(self::TANDA)->delete());
        });
    }

    /** Notificaciones ya leídas: 60 días desde que se leyeron. Las no leídas se conservan. */
    public static function notificacionesLeidas(): int
    {
        return self::unaVezAlDia('notificaciones_leidas', function () {
            $limite = now()->subDays(self::DIAS_NOTIFICACIONES_LEIDAS);
            return self::borrarPorTandas(fn () => DB::table('notifications')
                ->whereNotNull('read_at')->where('read_at', '<', $limite)->limit(self::TANDA)->delete());
        });
    }

    /**
     * Sesiones (tokens de Sanctum) sin usar en 60 días: quien vuelva solo tiene que iniciar sesión otra vez.
     * Un token que nunca se usó cuenta desde que se creó.
     */
    public static function sesionesSinUso(): int
    {
        return self::unaVezAlDia('sesiones_sin_uso', function () {
            $limite = now()->subDays(self::DIAS_SESIONES_SIN_USO);
            return self::borrarPorTandas(fn () => DB::table('personal_access_tokens')
                ->where(fn ($q) => $q->where('last_used_at', '<', $limite)
                    ->orWhere(fn ($q) => $q->whereNull('last_used_at')->where('created_at', '<', $limite)))
                ->limit(self::TANDA)->delete());
        });
    }

    private static function unaVezAlDia(string $nombre, callable $limpiar): int
    {
        // Cache::add solo gana una vez por día (también con varias peticiones a la vez)
        if (!Cache::add("retencion:{$nombre}:" . now()->toDateString(), true, now()->addDay())) {
            return 0;
        }
        try {
            return $limpiar();
        } catch (\Throwable $e) {
            // La limpieza nunca debe tumbar la pantalla que la disparó
            Log::warning("Retención {$nombre}: " . $e->getMessage());
            return 0;
        }
    }

    private static function borrarPorTandas(callable $tanda): int
    {
        $total = 0;
        for ($i = 0; $i < self::TANDAS_POR_DIA; $i++) {
            $borradas = $tanda();
            $total += $borradas;
            if ($borradas < self::TANDA) break;
        }
        return $total;
    }
}
