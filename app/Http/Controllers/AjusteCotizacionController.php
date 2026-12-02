<?php

namespace App\Http\Controllers;

use App\Models\NetworkQuote;
use App\Models\NetworkQuoteAjuste;
use App\Models\User;
use App\Models\WorkOrder;
use App\Notifications\MovimientoNotificacion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Red (Agente Market): ajuste de una cotización ya aceptada.
 *
 * Desde 2026-12-02 ya no se crean ajustes: los reemplazó la segunda cotización. Los que existen
 * (aun pendientes) se siguen respondiendo, retirando y viendo como historial.
 * Antes: el técnico proponía un nuevo precio (v2, v3…) con motivo; el dueño lo aceptaba o rechazaba.
 * - Aceptado: network_quotes.price pasa a ser el nuevo precio (el anterior queda en el historial).
 * - Rechazado: el técnico decide si continúa con el precio vigente o cancela sin penalización.
 */
class AjusteCotizacionController extends Controller
{
    // Estados de la orden en los que se puede ajustar: antes de comenzar y ya en curso
    private const ESTADOS_AJUSTABLES = ['Asignado', 'En Progreso'];

    /**
     * ¿Puede este usuario aceptar/rechazar por el dueño de la orden?
     * Root/Admin, el dueño de la propiedad o un cliente de la red del mismo tenant.
     * También lo usan /network-quotes/{id}/accept y /reject.
     */
    public static function puedeResponderPorDueno(?User $user, ?WorkOrder $orden): bool
    {
        if (!$user || !$orden) return false;
        if (in_array((int) $user->role_id, [0, 1], true)) return true;

        $duenoId = MisClientesController::duenoDeOrden((int) $orden->id);
        if ($duenoId && (int) $duenoId === (int) $user->id) return true;

        $orden->loadMissing(['property' => fn ($q) => $q->withoutGlobalScopes(), 'property.client' => fn ($q) => $q->withoutGlobalScopes()]);
        $client = $orden->property?->client;
        if ($client && ((int) $client->user_id === (int) $user->id || ($client->email && $client->email === $user->email))) {
            return true;
        }

        // Propiedad compartida: el invitado actúa como dueño
        if (\App\Services\AccesoPropiedad::esInvitado($user, $orden->property_id)) {
            return true;
        }

        // Equipo del cliente de la red (gestor, contratista): mismo tenant que la orden
        $tenantOrden = \App\Models\ClientTechnicianRelation::tenantDeBloqueo($orden->tenant_id ?: $orden->property?->tenant_id);
        return $tenantOrden
            && (int) $user->tenant_id === $tenantOrden
            && in_array((int) $user->role_id, [3, 4, 5, 7], true);
    }

    // GET /mercado-trabajos/{id}/ajustes — historial para el técnico y para el dueño
    public function index(Request $request, $workOrderId)
    {
        $user = $request->user();
        $orden = WorkOrder::withoutGlobalScopes()->find($workOrderId);
        if (!$orden) return response()->json(['success' => false, 'message' => 'Trabajo no encontrado'], 404);

        $quote = $this->cotizacionAceptada($orden->id);
        if (!$quote) {
            return response()->json(['success' => true, 'ajustes' => [], 'precio_original' => null, 'precio_vigente' => null, 'puede_ajustar' => false]);
        }

        $esTecnico = (int) $quote->technician_id === (int) $user->id;
        $esDueno = self::puedeResponderPorDueno($user, $orden);
        if (!$esTecnico && !$esDueno) {
            return response()->json(['success' => false, 'message' => 'No tienes acceso a este trabajo'], 403);
        }

        return response()->json(array_merge(['success' => true], $this->resumen($quote, $orden, $esTecnico, $esDueno)));
    }

    // POST /mercado-trabajos/{id}/ajustes — ya no se crean ajustes (2026-12-02): los reemplazó la
    // segunda cotización (SegundaCotizacionController), que se envía tras confirmar el reporte 1.
    // La ruta se queda para que una versión vieja de la app reciba un mensaje claro.
    public function proponer(Request $request, $workOrderId)
    {
        return response()->json([
            'success' => false,
            'message' => 'El ajuste de cotización ya no existe. Si el trabajo resultó más grande, termina y envía el reporte; cuando el cliente lo confirme podrás enviarle una segunda cotización.',
        ], 410);
    }

    // POST /ajustes-cotizacion/{id}/responder — el dueño acepta o rechaza
    public function responder(Request $request, $ajusteId)
    {
        $request->validate(['accion' => 'required|in:aceptar,rechazar']);
        $user = $request->user();

        $ajuste = NetworkQuoteAjuste::find($ajusteId);
        if (!$ajuste) return response()->json(['success' => false, 'message' => 'Ajuste no encontrado'], 404);
        $orden = WorkOrder::withoutGlobalScopes()->find($ajuste->work_order_id);
        // El técnico nunca responde su propio ajuste, aunque comparta empresa con la orden
        if ((int) $ajuste->technician_id === (int) $user->id || !self::puedeResponderPorDueno($user, $orden)) {
            return response()->json(['success' => false, 'message' => 'Solo el dueño del trabajo puede responder el ajuste'], 403);
        }
        if ($ajuste->status !== 'pending') {
            return response()->json(['success' => false, 'message' => 'Este ajuste ya fue respondido'], 422);
        }
        // Trabajo ya entregado o cancelado: el precio ya no cambia
        if (!in_array($orden->status, self::ESTADOS_AJUSTABLES, true)) {
            return response()->json(['success' => false, 'message' => 'Este trabajo ya no admite ajustes de cotización'], 422);
        }

        $quote = NetworkQuote::withoutGlobalScopes()->find($ajuste->network_quote_id);
        $acepta = $request->input('accion') === 'aceptar';

        DB::transaction(function () use ($ajuste, $quote, $user, $acepta) {
            $ajuste->status = $acepta ? 'accepted' : 'rejected';
            $ajuste->respondido_por = $user->id;
            $ajuste->respondido_at = now();
            $ajuste->save();

            if ($acepta && $quote) {
                $quote->price = $ajuste->precio;
                $quote->save();
            }
        });

        if ($quote) {
            $this->anotarEnChat($quote, $user, $acepta
                ? sprintf('✅ [AJUSTE v%d ACEPTADO]: el nuevo precio es %s.', $ajuste->version, $this->dinero($ajuste->precio))
                : sprintf('❌ [AJUSTE v%d RECHAZADO]: el precio sigue en %s.', $ajuste->version, $this->dinero($ajuste->precio_anterior)));
        }

        $this->avisar(
            (int) $ajuste->technician_id,
            $acepta ? '✅ Ajuste aceptado' : '❌ Ajuste rechazado',
            $acepta
                ? sprintf('%s aceptó el nuevo precio de %s para "%s". Ya puedes continuar.', $this->nombre($user), $this->dinero($ajuste->precio), $this->tituloOrden($orden))
                : sprintf('%s rechazó el ajuste para "%s". Decide si continúas con %s o cancelas sin penalización.', $this->nombre($user), $this->tituloOrden($orden), $this->dinero($ajuste->precio_anterior)),
            '/mercado-trabajos?trabajo=' . $orden->id,
            $acepta ? 'ajuste_cotizacion_aceptado' : 'ajuste_cotizacion_rechazado',
            $orden->id
        );

        return response()->json(array_merge(
            ['success' => true, 'message' => $acepta ? 'Ajuste aceptado. El técnico ya puede continuar.' : 'Ajuste rechazado. Le avisamos al técnico.'],
            $this->resumen($quote, $orden, false, true)
        ));
    }

    // POST /ajustes-cotizacion/{id}/retirar — el técnico se arrepiente antes de que respondan
    public function retirar(Request $request, $ajusteId)
    {
        $user = $request->user();
        $ajuste = NetworkQuoteAjuste::find($ajusteId);
        if (!$ajuste || (int) $ajuste->technician_id !== (int) $user->id) {
            return response()->json(['success' => false, 'message' => 'Ajuste no encontrado'], 404);
        }
        if ($ajuste->status !== 'pending') {
            return response()->json(['success' => false, 'message' => 'El cliente ya respondió este ajuste'], 422);
        }

        $ajuste->status = 'retirado';
        $ajuste->save();

        $quote = NetworkQuote::withoutGlobalScopes()->find($ajuste->network_quote_id);
        $orden = WorkOrder::withoutGlobalScopes()->find($ajuste->work_order_id);
        if ($quote) {
            $this->anotarEnChat($quote, $user, sprintf('↩️ [AJUSTE v%d RETIRADO]: el precio sigue en %s.', $ajuste->version, $this->dinero($ajuste->precio_anterior)));
        }

        return response()->json(array_merge(
            ['success' => true, 'message' => 'Ajuste retirado.'],
            $this->resumen($quote, $orden, true, false)
        ));
    }

    // POST /ajustes-cotizacion/{id}/decidir — tras un rechazo: continuar o cancelar sin penalización
    public function decidir(Request $request, $ajusteId)
    {
        $request->validate(['decision' => 'required|in:continuar,cancelar']);
        $user = $request->user();

        $ajuste = NetworkQuoteAjuste::find($ajusteId);
        if (!$ajuste || (int) $ajuste->technician_id !== (int) $user->id) {
            return response()->json(['success' => false, 'message' => 'Ajuste no encontrado'], 404);
        }
        if ($ajuste->status !== 'rejected' || $ajuste->decision_tecnico) {
            return response()->json(['success' => false, 'message' => 'No hay una decisión pendiente para este ajuste'], 422);
        }

        $orden = WorkOrder::withoutGlobalScopes()->with(['property' => fn ($q) => $q->withoutGlobalScopes()])->find($ajuste->work_order_id);
        $quote = NetworkQuote::withoutGlobalScopes()->find($ajuste->network_quote_id);
        $decision = $request->input('decision');

        if (!$orden) {
            return response()->json(['success' => false, 'message' => 'Trabajo no encontrado'], 404);
        }
        if ($decision === 'cancelar' && !in_array($orden->status, self::ESTADOS_AJUSTABLES, true)) {
            return response()->json(['success' => false, 'message' => 'Este trabajo ya no se puede cancelar'], 422);
        }

        $ajuste->decision_tecnico = $decision;
        $ajuste->save();

        if ($decision === 'continuar') {
            if ($quote) {
                $this->anotarEnChat($quote, $user, sprintf('🤝 Continuaré el trabajo con el precio de %s.', $this->dinero($quote->price)));
            }
            foreach (($orden ? \App\Services\AccesoPropiedad::interesadosDeOrden($orden->id) : []) as $duenoId) {
                $this->avisar((int) $duenoId, 'El técnico continuará el trabajo',
                    sprintf('%s continuará "%s" con el precio de %s.', $this->nombre($user), $this->tituloOrden($orden), $this->dinero($quote?->price ?? $ajuste->precio_anterior)),
                    '/red-autonomos?trabajo=' . $orden->id, 'ajuste_cotizacion_continua', $orden->id);
            }

            return response()->json(array_merge(
                ['success' => true, 'message' => 'Listo, continúas con el precio vigente.'],
                $this->resumen($quote, $orden, true, false)
            ));
        }

        // Cancelar SIN penalización: igual que "cancelar servicio" pero sin el bloqueo de 24 h
        $motivo = 'El cliente no aceptó el ajuste de cotización.';
        $orden->cancelled_by_tech = true;
        $orden->cancelled_technician_id = $user->id;
        $orden->cancellation_reason = $motivo;
        $orden->cancelled_at = now();
        $orden->status = 'Cancelado_Tecnico';
        $orden->tecnico_id = null;
        $orden->save();

        if ($quote) {
            $quote->status = 'rejected';
            $quote->save();
            $this->anotarEnChat($quote, $user, "🚫 [CANCELACIÓN SIN PENALIZACIÓN]: {$motivo}", ['is_cancellation' => true]);
        }

        try {
            // Dueño e invitados de la propiedad: un solo aviso cada uno (campanita + push automático)
            foreach (\App\Services\AccesoPropiedad::interesadosDeOrden($orden->id) as $duenoId) {
                $dueno = User::withoutGlobalScopes()->find($duenoId);
                if ($dueno) {
                    $dueno->notify(new \App\Notifications\WorkOrderCancelledNotification($orden, 'client'));
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Ajuste de cotización: no se pudo avisar la cancelación: ' . $e->getMessage());
        }

        return response()->json([
            'success' => true,
            'message' => 'Servicio cancelado sin penalización. Le avisamos al cliente.',
            'cancelado' => true,
        ]);
    }

    // ───────────────────────── Ayudantes ─────────────────────────

    private function cotizacionAceptada(int $workOrderId): ?NetworkQuote
    {
        return NetworkQuote::withoutGlobalScopes()
            ->where('work_order_id', $workOrderId)
            ->where('status', 'accepted')
            ->latest('updated_at')
            ->first();
    }

    private function resumen(?NetworkQuote $quote, ?WorkOrder $orden, bool $esTecnico, bool $esDueno): array
    {
        if (!$quote) {
            return ['ajustes' => [], 'precio_original' => null, 'precio_vigente' => null, 'puede_ajustar' => false];
        }

        $ajustes = $quote->ajustes()->get();
        $primero = $ajustes->first();
        $pendiente = $ajustes->firstWhere('status', 'pending');
        $porDecidir = $ajustes->first(fn ($a) => $a->status === 'rejected' && !$a->decision_tecnico);

        return [
            'network_quote_id' => $quote->id,
            'precio_original' => (float) ($primero ? $primero->precio_anterior : $quote->price),
            'precio_vigente' => (float) $quote->price,
            'ajuste_pendiente' => $pendiente ? $this->formato($pendiente) : null,
            'ajuste_por_decidir' => $porDecidir ? $this->formato($porDecidir) : null,
            'puede_ajustar' => false, // ya no se crean ajustes (ver proponer)
            'puede_responder' => $esDueno,
            'ajustes' => $ajustes->map(fn ($a) => $this->formato($a))->values(),
        ];
    }

    private function formato(NetworkQuoteAjuste $a): array
    {
        return [
            'id' => $a->id,
            'version' => (int) $a->version,
            'precio_anterior' => (float) $a->precio_anterior,
            'precio' => (float) $a->precio,
            'motivo' => $a->motivo,
            'desglose' => $a->desglose,
            'fotos' => $a->fotos ?: [],
            'archivo_url' => $a->archivo_url ?? null,
            'archivo_nombre' => $a->archivo_nombre ?? null,
            'con_iva' => (bool) ($a->con_iva ?? false),
            'status' => $a->status,
            'decision_tecnico' => $a->decision_tecnico,
            'created_at' => optional($a->created_at)->toIso8601String(),
            'respondido_at' => optional($a->respondido_at)->toIso8601String(),
        ];
    }

    // Deja constancia en el chat de la cotización (historial que ya ven ambos)
    private function anotarEnChat(NetworkQuote $quote, User $user, string $mensaje, array $extra = []): void
    {
        try {
            $rol = (int) $user->id === (int) $quote->technician_id ? 'Técnico de la Red' : 'Cliente';
            $historial = $quote->chat_history ?? [];
            $historial[] = array_merge([
                'sender_id' => $user->id,
                'sender_name' => $this->nombre($user),
                'sender_role' => $rol,
                'message' => $mensaje,
                'is_ajuste' => true,
                'created_at' => now()->toIso8601String(),
            ], $extra);
            $quote->chat_history = $historial;
            $quote->save();
        } catch (\Throwable $e) {
            Log::warning('Ajuste de cotización: no se pudo anotar en el chat: ' . $e->getMessage());
        }
    }

    // Campanita (el push sale solo con PushForDatabaseNotifications)
    private function avisar(int $userId, string $titulo, string $mensaje, string $url, string $tipo, int $workOrderId): void
    {
        try {
            $destino = User::withoutGlobalScopes()->find($userId);
            if (!$destino) return;
            $destino->notify(new MovimientoNotificacion([
                'titulo' => $titulo,
                'mensaje' => $mensaje,
                'url' => $url,
                'alert_type' => $tipo,
                'extra' => ['work_order_id' => $workOrderId],
            ]));
            // El push sale solo: PushForDatabaseNotifications lo envía por cada aviso de la campanita
        } catch (\Throwable $e) {
            Log::warning("Ajuste de cotización: no se pudo avisar al usuario {$userId}: " . $e->getMessage());
        }
    }

    private function nombre(User $u): string
    {
        return trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: ($u->name ?? 'Usuario');
    }

    private function tituloOrden(?WorkOrder $o): string
    {
        if (!$o) return 'el trabajo';
        return trim($o->type . ($o->equipment ? ' - ' . $o->equipment : '')) . " (folio #{$o->id})";
    }

    private function dinero($valor): string
    {
        return '$' . number_format((float) $valor, 2);
    }
}
