<?php

namespace App\Services;

use App\Models\SegundaCotizacion;
use App\Models\TechnicianReview;
use App\Models\User;
use App\Models\WorkOrder;
use App\Notifications\MovimientoNotificacion;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Agente Market: segunda cotización y su reporte (reporte 2).
 *
 * 1. El técnico titular envía el reporte 1 y el cliente lo confirma (o se confirma solo en 48 h).
 * 2. Se habilita la segunda cotización (sin plazo): técnico y cliente ya la acordaron en persona o por chat.
 *    Si el cliente la rechaza, el técnico puede corregirla y reenviarla (versión nueva). Solo una queda aceptada.
 * 3. Aceptada, se abre el reporte 2: fotos de antes y después con work_reports.fase = 2.
 * 4. El técnico lo envía y el cliente lo confirma (48 h, igual que el 1). Ya confirmado, el cliente
 *    puede actualizar la calificación que dejó tras el reporte 1 (la misma reseña, no otra).
 */
final class SegundaCotizacionRed
{
    public const ETAPAS_REPORTE = ['antes', 'despues'];

    /** La migración ya corrió (una consulta por petición). */
    public static function hayTabla(): bool
    {
        $attrs = request()->attributes;
        if (!$attrs->has('segunda_cotizacion.tabla')) {
            $attrs->set('segunda_cotizacion.tabla', Schema::hasTable('segundas_cotizaciones'));
        }
        return (bool) $attrs->get('segunda_cotizacion.tabla');
    }

    public static function aceptada(int $ordenId): ?SegundaCotizacion
    {
        if (!self::hayTabla()) return null;
        return SegundaCotizacion::where('work_order_id', $ordenId)->where('status', 'accepted')->first();
    }

    public static function pendiente(int $ordenId): ?SegundaCotizacion
    {
        if (!self::hayTabla()) return null;
        return SegundaCotizacion::where('work_order_id', $ordenId)->where('status', 'pending')->first();
    }

    /** Aceptada y con su reporte todavía sin enviar: el técnico puede subir fotos de fase 2. */
    public static function reporteAbierto(int $ordenId): bool
    {
        $s = self::aceptada($ordenId);
        return $s !== null && !$s->reporte_enviado_at;
    }

    /** El cliente ya confirmó el reporte 1 (él mismo o automático). */
    public static function reporteUnoConfirmado(WorkOrder $orden): bool
    {
        if (!Schema::hasColumn('work_orders', 'client_confirmed_at')) return false;
        return !empty($orden->report_sent_at) && !empty($orden->client_confirmed_at);
    }

    /** Confirma el reporte 2. $por = quien lo confirma; null = automático a las 48 h. */
    public static function confirmar(SegundaCotizacion $s, ?User $por = null): bool
    {
        if (!$s->reporte_enviado_at || $s->reporte_confirmado_at) return false;
        $fecha = $por ? now() : Carbon::parse($s->reporte_enviado_at)->addHours(TrabajoFinalizadoRed::HORAS_AUTO);
        $cambio = SegundaCotizacion::where('id', $s->id)->whereNull('reporte_confirmado_at')
            ->update(['reporte_confirmado_at' => $fecha, 'reporte_confirmado_por' => $por?->id]);
        if (!$cambio) return false;

        $orden = WorkOrder::withoutGlobalScopes()->find($s->work_order_id);
        self::avisar((int) $s->technician_id, 'Reporte confirmado',
            $por
                ? sprintf('El cliente confirmó el reporte de la segunda cotización de "%s".', self::titulo($orden))
                : sprintf('El reporte de la segunda cotización de "%s" se confirmó automáticamente: pasaron %d horas.', self::titulo($orden), TrabajoFinalizadoRed::HORAS_AUTO),
            TrabajoFinalizadoRed::urlTecnico((int) $s->work_order_id), 'segunda_reporte_confirmado', (int) $s->work_order_id);
        return true;
    }

    /** Confirma solo el reporte 2 que lleva 48 h sin confirmar. */
    public static function autoConfirmar(?SegundaCotizacion $s): void
    {
        if ($s && $s->reporte_enviado_at && !$s->reporte_confirmado_at
            && Carbon::parse($s->reporte_enviado_at)->lte(now()->subHours(TrabajoFinalizadoRed::HORAS_AUTO))) {
            self::confirmar($s);
            $s->refresh();
        }
    }

    /**
     * Pendientes del cliente con la segunda cotización:
     *  - por_confirmar: reporte 2 enviado y sin confirmar.
     *  - actualizar_calificacion: reporte 2 confirmado y su reseña es anterior a esa confirmación.
     */
    public static function pendientesCliente(User $user): array
    {
        $vacio = ['por_confirmar' => [], 'actualizar_calificacion' => [], 'por_responder' => []];
        if (!self::hayTabla()) return $vacio;
        $propiedades = TrabajoFinalizadoRed::propiedadesDe($user);
        if (empty($propiedades)) return $vacio;

        $segundas = SegundaCotizacion::where('status', 'accepted')->whereNotNull('reporte_enviado_at')
            ->whereIn('work_order_id', DB::table('work_orders')->whereIn('property_id', $propiedades)->select('id'))
            ->get();

        $porConfirmar = [];
        $actualizar = [];
        foreach ($segundas as $s) {
            self::autoConfirmar($s);
            $orden = WorkOrder::withoutGlobalScopes()->find($s->work_order_id);
            $dato = $orden ? TrabajoFinalizadoRed::resumen($orden) : null;
            if (!$dato) continue;
            $dato['segunda_cotizacion_id'] = (int) $s->id;
            // Siempre hay fecha de envío: la consulta solo trae las enviadas
            $dato['reporte_enviado_at'] = $s->reporte_enviado_at->toIso8601String();
            $dato['confirma_solo_at'] = $s->reporte_enviado_at->copy()->addHours(TrabajoFinalizadoRed::HORAS_AUTO)->toIso8601String();

            if (!$s->reporte_confirmado_at) {
                // Solo al dueño (o invitado) se le pide confirmar
                if (TrabajoFinalizadoRed::puedeConfirmar($user, $orden)) $porConfirmar[] = $dato;
                continue;
            }
            $resena = TechnicianReview::where('work_order_id', $s->work_order_id)
                ->where('technician_id', $s->technician_id)->first();
            if ($resena && Carbon::parse($resena->updated_at)->lt(Carbon::parse($s->reporte_confirmado_at))) {
                $dato['calificacion_actual'] = [
                    'rating_stars' => (float) $resena->rating_stars,
                    'rating_time' => (float) $resena->rating_time,
                    'comment' => $resena->comment,
                ];
                $actualizar[] = $dato;
            }
        }
        return [
            'por_confirmar' => $porConfirmar,
            'actualizar_calificacion' => $actualizar,
            'por_responder' => self::porResponderCliente($user, $propiedades),
        ];
    }

    /**
     * Segundas cotizaciones que el técnico envió y el cliente aún no responde (aviso del mapa).
     * Solo las que este usuario puede responder (dueño o invitado), como en SegundaCotizacionController::responder.
     */
    public static function porResponderCliente(User $user, array $propiedades): array
    {
        $pendientes = SegundaCotizacion::where('status', 'pending')
            ->where('technician_id', '!=', $user->id)
            ->whereIn('work_order_id', DB::table('work_orders')->whereIn('property_id', $propiedades)->select('id'))
            ->orderBy('created_at')
            ->get();

        $lista = [];
        foreach ($pendientes as $s) {
            $orden = WorkOrder::withoutGlobalScopes()->find($s->work_order_id);
            if (!$orden || str_starts_with((string) $orden->status, 'Cancelado')) continue;
            if (!\App\Http\Controllers\AjusteCotizacionController::puedeResponderPorDueno($user, $orden)) continue;
            $tecnico = User::withoutGlobalScopes()->find($s->technician_id);
            $lista[] = [
                'segunda_cotizacion_id' => (int) $s->id,
                'work_order_id' => (int) $s->work_order_id,
                'version' => (int) $s->version,
                'titulo' => self::titulo($orden),
                'precio' => (float) $s->precio,
                'descripcion' => $s->descripcion,
                'tecnico' => ['nombre' => $tecnico ? (trim("{$tecnico->first_name} {$tecnico->last_name}") ?: $tecnico->name) : 'El técnico'],
                'created_at' => optional($s->created_at)->toIso8601String(),
            ];
        }
        return $lista;
    }

    /** { work_order_id => precio } de las segundas cotizaciones por responder (marca de la tarjeta del Mercado). */
    public static function pendientesPorOrden(array $ordenIds): array
    {
        if (!self::hayTabla() || empty($ordenIds)) return [];
        return SegundaCotizacion::where('status', 'pending')->whereIn('work_order_id', $ordenIds)
            ->pluck('precio', 'work_order_id')->map(fn ($p) => (float) $p)->all();
    }

    // ───────────────────────── Avisos ─────────────────────────

    /** Campanita (el push sale solo con PushForDatabaseNotifications). */
    public static function avisar(int $userId, string $titulo, string $mensaje, string $url, string $tipo, int $ordenId): void
    {
        try {
            User::withoutGlobalScopes()->find($userId)?->notify(new MovimientoNotificacion([
                'titulo' => $titulo,
                'mensaje' => $mensaje,
                'url' => $url,
                'alert_type' => $tipo,
                'extra' => ['work_order_id' => $ordenId],
            ]));
        } catch (\Throwable $e) {
            Log::warning("Segunda cotización: no se pudo avisar al usuario {$userId}: " . $e->getMessage());
        }
    }

    /** Al dueño y a los invitados de la propiedad. */
    public static function avisarCliente(int $ordenId, string $titulo, string $mensaje, string $tipo, ?string $url = null): void
    {
        foreach (AccesoPropiedad::interesadosDeOrden($ordenId) as $id) {
            self::avisar((int) $id, $titulo, $mensaje, $url ?? '/red-autonomos?trabajo=' . $ordenId, $tipo, $ordenId);
        }
    }

    public static function titulo(?WorkOrder $o): string
    {
        if (!$o) return 'el trabajo';
        return trim(($o->type ?: 'Servicio') . ($o->equipment ? ' - ' . $o->equipment : '')) . " (folio #{$o->id})";
    }
}
