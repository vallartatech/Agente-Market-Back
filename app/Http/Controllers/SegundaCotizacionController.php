<?php

namespace App\Http\Controllers;

use App\Models\NetworkQuote;
use App\Models\SegundaCotizacion;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkReport;
use App\Services\SegundaCotizacionRed;
use App\Services\TrabajoFinalizadoRed;
use Cloudinary\Cloudinary;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Agente Market: segunda cotización (hija de la aceptada) y su reporte 2.
 * Reglas en App\Services\SegundaCotizacionRed.
 */
class SegundaCotizacionController extends Controller
{
    private const MAX_FOTOS = 4;
    private const MAX_FILAS = 50;
    private const IVA = 0.16;

    // GET /mercado-trabajos/{id}/segunda-cotizacion — estado para el técnico y para el dueño
    public function index(Request $request, $workOrderId)
    {
        [$orden, $quote, $error] = $this->contexto($workOrderId);
        if ($error) return $error;

        $user = $request->user();
        $esTecnico = (int) $quote->technician_id === (int) $user->id;
        $esDueno = !$esTecnico && AjusteCotizacionController::puedeResponderPorDueno($user, $orden);
        if (!$esTecnico && !$esDueno) {
            return response()->json(['success' => false, 'message' => 'No tienes acceso a este trabajo'], 403);
        }

        return response()->json(array_merge(['success' => true], $this->resumen($orden, $quote, $esTecnico, $esDueno)));
    }

    // POST /mercado-trabajos/{id}/segunda-cotizacion — el técnico la envía (o la reenvía tras un rechazo)
    public function enviar(Request $request, $workOrderId)
    {
        [$orden, $quote, $error] = $this->contexto($workOrderId);
        if ($error) return $error;

        $user = $request->user();
        if ((int) $quote->technician_id !== (int) $user->id) {
            return response()->json(['success' => false, 'message' => 'Solo el técnico con la cotización aceptada puede enviar la segunda'], 403);
        }
        if ($motivo = $this->motivoNoSePuedeEnviar($orden)) {
            return response()->json(['success' => false, 'message' => $motivo], 422);
        }

        $request->validate([
            'precio' => 'nullable|numeric|min:0|max:99999999',
            'descuento' => 'nullable|numeric|min:0|max:99999999',
            'descripcion' => 'required|string|min:5|max:1000',
            'desglose' => 'nullable|string|max:20000',
            'con_iva' => 'nullable|boolean',
            'fotos' => 'nullable|array|max:' . self::MAX_FOTOS,
            'fotos.*' => 'image|max:12288',
            'archivo' => 'nullable|file|mimes:pdf,jpg,jpeg,png,webp|max:10240',
        ], [
            'descripcion.required' => 'Describe qué incluye la segunda cotización.',
            'descripcion.min' => 'Describe qué incluye la segunda cotización.',
            'archivo.mimes' => 'El archivo debe ser PDF o imagen (JPG, PNG, WEBP).',
            'archivo.max' => 'El archivo debe pesar menos de 10 MB.',
            'fotos.max' => 'Puedes adjuntar hasta ' . self::MAX_FOTOS . ' fotos.',
            'fotos.*.image' => 'Las fotos deben ser imágenes.',
            'fotos.*.max' => 'Cada foto debe pesar menos de 12 MB.',
        ]);

        $desglose = $this->limpiarDesglose($request->input('desglose'));
        if (!$desglose && !$request->hasFile('archivo')) {
            return response()->json(['success' => false, 'message' => 'Agrega al menos un concepto o material, o carga el archivo de la cotización.'], 422);
        }
        if (!$desglose && !$request->filled('precio')) {
            return response()->json(['success' => false, 'message' => 'Escribe el total de la cotización que cargaste.'], 422);
        }

        // Con desglose, el total sale de las filas (+16% si marcó IVA); no se confía en el precio enviado.
        // El descuento (p. ej. lo que ya pagó en la primera) se resta al final.
        $conIva = $request->boolean('con_iva');
        $bruto = $desglose
            ? $this->totalDesglose($desglose) * ($conIva ? 1 + self::IVA : 1)
            : (float) $request->input('precio');
        $descuento = round((float) $request->input('descuento', 0), 2);
        $precio = round($bruto - $descuento, 2);
        if ($precio <= 0) {
            return response()->json(['success' => false, 'message' => 'El total con el descuento debe ser mayor a $0.'], 422);
        }

        try {
            $fotos = [];
            foreach ((array) $request->file('fotos', []) as $foto) {
                $fotos[] = $this->subir($foto->getRealPath(), 'segundas_cotizaciones', 'image');
            }
            $archivo = $request->hasFile('archivo') ? [
                'archivo_url' => $this->subir($request->file('archivo')->getRealPath(), 'segundas_cotizaciones/archivos', 'auto'),
                'archivo_nombre' => mb_substr($request->file('archivo')->getClientOriginalName(), 0, 191),
            ] : [];
        } catch (\Throwable $e) {
            Log::error('Segunda cotización: error subiendo archivos: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'No se pudieron subir los archivos. Inténtalo de nuevo.'], 500);
        }

        $segunda = DB::transaction(function () use ($quote, $orden, $user, $precio, $descuento, $conIva, $request, $desglose, $fotos, $archivo) {
            $ultima = (int) SegundaCotizacion::where('work_order_id', $orden->id)->lockForUpdate()->max('version');
            return SegundaCotizacion::create($archivo + [
                'network_quote_id' => $quote->id,
                'work_order_id' => $orden->id,
                'technician_id' => $user->id,
                'version' => $ultima + 1,
                'precio' => $precio,
                'descuento' => $descuento,
                'con_iva' => $conIva,
                'descripcion' => trim($request->input('descripcion')),
                'desglose' => $desglose,
                'fotos' => $fotos ?: null,
                'status' => 'pending',
            ]);
        });

        $this->anotarEnChat($quote, $user, sprintf('📝 [SEGUNDA COTIZACIÓN%s]: %s. %s',
            $segunda->version > 1 ? " v{$segunda->version}" : '', $this->dinero($precio), $segunda->descripcion));
        SegundaCotizacionRed::avisarCliente($orden->id, 'Segunda cotización',
            sprintf('%s te envió la segunda cotización de %s por %s. Revísala para aceptarla.',
                $this->nombre($user), SegundaCotizacionRed::titulo($orden), $this->dinero($precio)),
            'segunda_cotizacion_enviada');

        return response()->json(array_merge(
            ['success' => true, 'message' => 'Segunda cotización enviada. El cliente debe aceptarla.'],
            $this->resumen($orden, $quote, true, false)
        ));
    }

    // POST /segundas-cotizaciones/{id}/responder — el dueño la acepta o la rechaza
    public function responder(Request $request, $segundaId)
    {
        $request->validate([
            'accion' => 'required|in:aceptar,rechazar',
            'motivo' => 'nullable|string|max:500',
        ]);
        $user = $request->user();

        $segunda = SegundaCotizacion::find($segundaId);
        if (!$segunda) return response()->json(['success' => false, 'message' => 'Cotización no encontrada'], 404);
        $orden = WorkOrder::withoutGlobalScopes()->find($segunda->work_order_id);
        if ((int) $segunda->technician_id === (int) $user->id || !AjusteCotizacionController::puedeResponderPorDueno($user, $orden)) {
            return response()->json(['success' => false, 'message' => 'Solo el dueño del trabajo puede responder la segunda cotización'], 403);
        }
        if ($segunda->status !== 'pending') {
            return response()->json(['success' => false, 'message' => 'Esta cotización ya fue respondida'], 422);
        }
        if (str_starts_with((string) $orden->status, 'Cancelado')) {
            return response()->json(['success' => false, 'message' => 'Este trabajo está cancelado'], 422);
        }

        $acepta = $request->input('accion') === 'aceptar';
        $segunda->status = $acepta ? 'accepted' : 'rejected';
        $segunda->respondido_por = $user->id;
        $segunda->respondido_at = now();
        if (!$acepta && $request->filled('motivo')) {
            $segunda->motivo_rechazo = trim($request->input('motivo'));
        }
        $segunda->save();

        $quote = NetworkQuote::withoutGlobalScopes()->find($segunda->network_quote_id);
        if ($quote) {
            $this->anotarEnChat($quote, $user, $acepta
                ? sprintf('✅ [SEGUNDA COTIZACIÓN ACEPTADA]: %s.', $this->dinero($segunda->precio))
                : '❌ [SEGUNDA COTIZACIÓN RECHAZADA]' . ($segunda->motivo_rechazo ? ": \"{$segunda->motivo_rechazo}\"" : '.'));
        }

        SegundaCotizacionRed::avisar((int) $segunda->technician_id,
            $acepta ? '✅ Segunda cotización aceptada' : '❌ Segunda cotización rechazada',
            $acepta
                ? sprintf('%s aceptó la segunda cotización de %s. Ya puedes subir las fotos del segundo reporte.', $this->nombre($user), SegundaCotizacionRed::titulo($orden))
                : sprintf('%s rechazó la segunda cotización de %s.%s Puedes corregirla y enviarla de nuevo.', $this->nombre($user), SegundaCotizacionRed::titulo($orden), $segunda->motivo_rechazo ? " Motivo: \"{$segunda->motivo_rechazo}\"." : ''),
            TrabajoFinalizadoRed::urlTecnico((int) $orden->id),
            $acepta ? 'segunda_cotizacion_aceptada' : 'segunda_cotizacion_rechazada',
            (int) $orden->id);

        return response()->json(array_merge(
            ['success' => true, 'message' => $acepta ? 'Aceptaste la segunda cotización. El técnico ya puede continuar.' : 'Rechazaste la segunda cotización. Le avisamos al técnico.'],
            $quote ? $this->resumen($orden, $quote, false, true) : []
        ));
    }

    // POST /segundas-cotizaciones/{id}/retirar — el técnico la retira antes de que respondan
    public function retirar(Request $request, $segundaId)
    {
        $user = $request->user();
        $segunda = SegundaCotizacion::find($segundaId);
        if (!$segunda || (int) $segunda->technician_id !== (int) $user->id) {
            return response()->json(['success' => false, 'message' => 'Cotización no encontrada'], 404);
        }
        if ($segunda->status !== 'pending') {
            return response()->json(['success' => false, 'message' => 'El cliente ya respondió esta cotización'], 422);
        }
        $segunda->update(['status' => 'retirado']);

        $orden = WorkOrder::withoutGlobalScopes()->find($segunda->work_order_id);
        $quote = NetworkQuote::withoutGlobalScopes()->find($segunda->network_quote_id);
        if ($quote) $this->anotarEnChat($quote, $user, '↩️ [SEGUNDA COTIZACIÓN RETIRADA]');

        return response()->json(array_merge(
            ['success' => true, 'message' => 'Segunda cotización retirada.'],
            $quote ? $this->resumen($orden, $quote, true, false) : []
        ));
    }

    // POST /mercado-trabajos/{id}/segunda-cotizacion/enviar-reporte — el técnico entrega el reporte 2
    public function enviarReporte(Request $request, $workOrderId)
    {
        [$orden, $quote, $error] = $this->contexto($workOrderId);
        if ($error) return $error;

        $user = $request->user();
        $segunda = SegundaCotizacionRed::aceptada($orden->id);
        if (!$segunda || (int) $segunda->technician_id !== (int) $user->id) {
            return response()->json(['success' => false, 'message' => 'No hay una segunda cotización aceptada a tu nombre'], 403);
        }
        if ($segunda->reporte_enviado_at) {
            return response()->json(['success' => false, 'message' => 'El segundo reporte ya se envió'], 422);
        }
        $etapas = WorkReport::where('work_order_id', $orden->id)->where('fase', 2)->pluck('stage')->unique()->all();
        $faltan = array_diff(SegundaCotizacionRed::ETAPAS_REPORTE, $etapas);
        if ($faltan) {
            return response()->json(['success' => false, 'message' => 'Faltan las fotos de ' . implode(' y ', array_map(fn ($e) => $e === 'despues' ? 'después' : $e, $faltan)) . ' del segundo reporte.'], 422);
        }

        $segunda->update(['reporte_enviado_at' => now()]);

        SegundaCotizacionRed::avisarCliente($orden->id, 'Segundo reporte recibido',
            sprintf('Te llegó el reporte de la segunda cotización de %s. Revísalo y confírmalo; si no, se confirmará solo en %d horas.',
                SegundaCotizacionRed::titulo($orden), TrabajoFinalizadoRed::HORAS_AUTO),
            'segunda_reporte_enviado', TrabajoFinalizadoRed::urlCliente((int) $orden->id));

        return response()->json(array_merge(
            ['success' => true, 'message' => 'Segundo reporte enviado al cliente.'],
            $this->resumen($orden, $quote, true, false)
        ));
    }

    // POST /mercado-trabajos/{id}/segunda-cotizacion/confirmar-reporte — el cliente confirma el reporte 2
    public function confirmarReporte(Request $request, $workOrderId)
    {
        [$orden, $quote, $error] = $this->contexto($workOrderId);
        if ($error) return $error;

        $user = $request->user();
        if (!TrabajoFinalizadoRed::esDelCliente($user, $orden)) {
            return response()->json(['success' => false, 'message' => 'No tienes acceso a este trabajo.'], 403);
        }
        // Lo ve su empresa, pero solo el dueño (o un invitado de la propiedad) lo confirma
        if (!TrabajoFinalizadoRed::puedeConfirmar($user, $orden)) {
            return response()->json(['success' => false, 'message' => 'Solo el dueño del trabajo puede confirmar el reporte.'], 403);
        }
        $segunda = SegundaCotizacionRed::aceptada($orden->id);
        if (!$segunda || !$segunda->reporte_enviado_at) {
            return response()->json(['success' => false, 'message' => 'El técnico aún no envía el segundo reporte.'], 422);
        }
        SegundaCotizacionRed::confirmar($segunda, $user);

        return response()->json(array_merge(
            ['success' => true, 'message' => 'Confirmaste el segundo reporte.', 'trabajo' => TrabajoFinalizadoRed::resumen($orden->fresh())],
            $this->resumen($orden, $quote, false, true)
        ));
    }

    // ───────────────────────── Ayudantes ─────────────────────────

    /** [orden, cotización aceptada, respuesta de error] */
    private function contexto($workOrderId): array
    {
        if (!SegundaCotizacionRed::hayTabla()) {
            return [null, null, response()->json(['success' => false, 'message' => 'La segunda cotización aún no está disponible'], 503)];
        }
        $orden = WorkOrder::withoutGlobalScopes()->find($workOrderId);
        if (!$orden) return [null, null, response()->json(['success' => false, 'message' => 'Trabajo no encontrado'], 404)];

        $quote = NetworkQuote::withoutGlobalScopes()->where('work_order_id', $orden->id)
            ->where('status', 'accepted')->latest('updated_at')->first();
        if (!$quote) return [$orden, null, response()->json(['success' => false, 'message' => 'Este trabajo no tiene una cotización aceptada del Mercado'], 404)];

        return [$orden, $quote, null];
    }

    private function motivoNoSePuedeEnviar(WorkOrder $orden): ?string
    {
        if (str_starts_with((string) $orden->status, 'Cancelado')) return 'Este trabajo está cancelado.';
        if (!SegundaCotizacionRed::reporteUnoConfirmado($orden)) {
            return 'Podrás enviar la segunda cotización cuando el cliente confirme el primer reporte.';
        }
        if (SegundaCotizacionRed::aceptada($orden->id)) return 'Este trabajo ya tiene su segunda cotización aceptada.';
        if (SegundaCotizacionRed::pendiente($orden->id)) return 'Ya enviaste la segunda cotización; espera la respuesta del cliente o retírala.';
        return null;
    }

    private function resumen(WorkOrder $orden, NetworkQuote $quote, bool $esTecnico, bool $esDueno): array
    {
        $versiones = SegundaCotizacion::where('work_order_id', $orden->id)->orderBy('version')->get();
        $aceptada = $versiones->firstWhere('status', 'accepted');
        $pendiente = $versiones->firstWhere('status', 'pending');
        SegundaCotizacionRed::autoConfirmar($aceptada);

        $precioPrimera = (float) $quote->price;
        $reporte = $aceptada ? [
            'abierto' => !$aceptada->reporte_enviado_at,
            'enviado_at' => optional($aceptada->reporte_enviado_at)->toIso8601String(),
            'confirmado_at' => optional($aceptada->reporte_confirmado_at)->toIso8601String(),
            'confirma_solo_at' => $aceptada->reporte_enviado_at
                ? $aceptada->reporte_enviado_at->copy()->addHours(TrabajoFinalizadoRed::HORAS_AUTO)->toIso8601String() : null,
        ] : null;

        return [
            'habilitada' => SegundaCotizacionRed::reporteUnoConfirmado($orden),
            'puede_enviar' => $esTecnico && $this->motivoNoSePuedeEnviar($orden) === null,
            'puede_responder' => $esDueno && $pendiente !== null,
            // Confirmar el reporte 2: solo el dueño o un invitado (no el resto de su empresa)
            'puede_confirmar' => $esDueno && request()->user() && TrabajoFinalizadoRed::puedeConfirmar(request()->user(), $orden),
            'precio_primera' => $precioPrimera,
            'total' => round($precioPrimera + (float) ($aceptada->precio ?? 0), 2),
            'aceptada' => $aceptada ? $this->formato($aceptada) : null,
            'pendiente' => $pendiente ? $this->formato($pendiente) : null,
            'reporte' => $reporte,
            'versiones' => $versiones->map(fn ($s) => $this->formato($s))->values(),
        ];
    }

    private function formato(SegundaCotizacion $s): array
    {
        return [
            'id' => $s->id,
            'version' => (int) $s->version,
            'precio' => (float) $s->precio,
            'descuento' => (float) $s->descuento,
            'con_iva' => (bool) $s->con_iva,
            'descripcion' => $s->descripcion,
            'desglose' => $s->desglose,
            'fotos' => $s->fotos ?: [],
            'archivo_url' => $s->archivo_url,
            'archivo_nombre' => $s->archivo_nombre,
            'status' => $s->status,
            'motivo_rechazo' => $s->motivo_rechazo,
            'created_at' => optional($s->created_at)->toIso8601String(),
            'respondido_at' => optional($s->respondido_at)->toIso8601String(),
        ];
    }

    // Filas válidas de servicios y materiales; null si no hay ninguna
    private function limpiarDesglose($json): ?array
    {
        if (!$json) return null;
        $datos = json_decode($json, true);
        if (!is_array($datos)) return null;

        $limpio = [];
        foreach (['servicios', 'materiales'] as $grupo) {
            $filas = [];
            foreach (array_slice((array) ($datos[$grupo] ?? []), 0, self::MAX_FILAS) as $f) {
                $desc = trim(mb_substr((string) ($f['descripcion'] ?? ''), 0, 200));
                $cant = max(0, (float) ($f['cantidad'] ?? 0));
                $precio = max(0, (float) ($f['precio'] ?? 0));
                if ($desc === '' && $precio <= 0) continue;
                $filas[] = ['descripcion' => $desc, 'cantidad' => $cant ?: 1, 'precio' => round($precio, 2)];
            }
            $limpio[$grupo] = $filas;
        }
        return ($limpio['servicios'] || $limpio['materiales']) ? $limpio : null;
    }

    private function totalDesglose(array $desglose): float
    {
        $total = 0;
        foreach (['servicios', 'materiales'] as $grupo) {
            foreach ($desglose[$grupo] ?? [] as $f) {
                $total += $f['cantidad'] * $f['precio'];
            }
        }
        return round($total, 2);
    }

    private function subir(string $ruta, string $carpeta, string $tipo): string
    {
        $cloudinary = new Cloudinary(env('CLOUDINARY_URL') ?: config('cloudinary.cloud_url'));
        return $cloudinary->uploadApi()->upload($ruta, ['folder' => $carpeta, 'resource_type' => $tipo])['secure_url'];
    }

    // Deja constancia en el chat de la cotización (historial que ya ven ambos)
    private function anotarEnChat(NetworkQuote $quote, User $user, string $mensaje): void
    {
        try {
            $historial = $quote->chat_history ?? [];
            $historial[] = [
                'sender_id' => $user->id,
                'sender_name' => $this->nombre($user),
                'sender_role' => (int) $user->id === (int) $quote->technician_id ? 'Técnico de la Red' : 'Cliente',
                'message' => $mensaje,
                'is_segunda_cotizacion' => true,
                'created_at' => now()->toIso8601String(),
            ];
            $quote->chat_history = $historial;
            $quote->save();
        } catch (\Throwable $e) {
            Log::warning('Segunda cotización: no se pudo anotar en el chat: ' . $e->getMessage());
        }
    }

    private function nombre(User $u): string
    {
        return trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: ($u->name ?? 'Usuario');
    }

    private function dinero($valor): string
    {
        return '$' . number_format((float) $valor, 2);
    }
}
