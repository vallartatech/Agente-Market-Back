<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Service;
use Illuminate\Support\Facades\DB;
use App\Models\User;
use App\Notifications\RescheduleRequested;
use App\Notifications\SecondVisitRequested;
use App\Notifications\SecondVisitAgreed;
use App\Notifications\SecondVisitAdminScheduled;
use Illuminate\Support\Facades\Notification;
use App\Notifications\VisitRescheduled;
use App\Notifications\VisitConfirmed;
use App\Notifications\NewServiceRequested;
use App\Models\PropertyArea;
use Cloudinary\Cloudinary;
use Illuminate\Support\Facades\Log;
use App\Notifications\TechnicianMissedVisitNotification;
use App\Models\WorkOrder;
use App\Models\WorkReport;
use App\Models\FinalWorkReport;


class ServiceController extends Controller
{
    // ... (store, index, assignTechnician, assignWorkOrder methods remain unchanged)

    private function parseCompositeId($raw)
    {
        $decoded = trim(urldecode((string) $raw));
        $isWorkOrder = (bool) preg_match('/work[_\s-]*order/i', $decoded);
        $isService = (bool) preg_match('/servicio/i', $decoded);

        preg_match('/\d+/', $decoded, $matches);
        $realId = isset($matches[0]) ? (int) $matches[0] : null;

        return [
            'raw' => $decoded,
            'isWorkOrder' => $isWorkOrder,
            'isService' => $isService,
            'realId' => $realId,
            'column' => $isWorkOrder ? 'work_order_id' : 'service_id'
        ];
    }

    // ── Evidencias cerradas ──
    // Agente Solutions: el técnico deja de poder tocar sus evidencias al enviar el trabajo a aprobación;
    // el admin puede corregirlas hasta validarlo (Listo / Finalizado). La red (Market) conserva su flujo.
    private const ESTADOS_VALIDADOS = ['listo', 'finalizado', 'completed', 'completado', 'terminado'];

    private function estadoDelTrabajo(string $column, ?int $realId): ?string
    {
        if (!$realId) {
            return null;
        }
        $modelo = $column === 'work_order_id'
            ? WorkOrder::withoutGlobalScopes()->find($realId)
            : Service::withoutGlobalScopes()->find($realId);
        return $modelo?->status;
    }

    private function motivoEvidenciaCerrada($user, ?string $estado): ?string
    {
        if (!$user) {
            return null;
        }
        $estado = mb_strtolower(trim((string) $estado));

        // Agente Market: el técnico entrega el reporte al cliente; ya enviado (o cancelado el trabajo)
        // nadie de la red lo modifica, como ya avisa la galería.
        if (\App\Services\RolesRed::esTecnico($user->role_id)) {
            if (in_array($estado, self::ESTADOS_VALIDADOS, true) || $estado === 'por aprobar') {
                return 'El reporte ya se envió al cliente: sus evidencias ya no se pueden modificar.';
            }
            if (str_starts_with($estado, 'cancelado')) {
                return 'Este trabajo está cancelado: ya no se pueden subir ni modificar evidencias.';
            }
            return null;
        }

        if (!in_array((int) $user->role_id, [0, 1, 2], true)) {
            return null;
        }
        if (in_array($estado, self::ESTADOS_VALIDADOS, true)) {
            return 'Este trabajo ya fue validado: sus evidencias ya no se pueden modificar.';
        }
        if ($estado === 'por aprobar' && !in_array((int) $user->role_id, [0, 1], true)) {
            return 'El trabajo ya se envió a aprobación: solo el administrador puede modificar sus evidencias.';
        }
        return null;
    }

    private function motivoReporteCerrado($user, WorkReport $report): ?string
    {
        // Reporte 2 (segunda cotización del Mercado): abierto mientras no se envía, aunque la orden ya esté "Listo"
        if ((int) ($report->fase ?? 1) === 2) {
            return $this->motivoFaseDosCerrada((int) $report->work_order_id);
        }
        $estado = $report->work_order_id
            ? $this->estadoDelTrabajo('work_order_id', (int) $report->work_order_id)
            : $this->estadoDelTrabajo('service_id', $report->service_id ? (int) $report->service_id : null);
        return $this->motivoEvidenciaCerrada($user, $estado);
    }

    private function motivoFaseDosCerrada(int $workOrderId): ?string
    {
        if (\App\Services\SegundaCotizacionRed::reporteAbierto($workOrderId)) {
            return null;
        }
        return \App\Services\SegundaCotizacionRed::aceptada($workOrderId)
            ? 'El segundo reporte ya se envió al cliente: sus evidencias ya no se pueden modificar.'
            : 'El segundo reporte se abre cuando el cliente acepta la segunda cotización.';
    }

    /** Fase de la evidencia que se sube: 1 (normal) o 2 (reporte de la segunda cotización). */
    private function faseEvidencia(Request $request): int
    {
        return (int) $request->input('fase', 1) === 2 ? 2 : 1;
    }

    /** Columna e id del trabajo al que pertenece una evidencia ya guardada. */
    private function trabajoDeReporte(WorkReport $report): array
    {
        return $report->work_order_id
            ? ['work_order_id', (int) $report->work_order_id]
            : ['service_id', $report->service_id ? (int) $report->service_id : null];
    }

    private function sinPermiso(string $mensaje = 'No tienes acceso a este trabajo.')
    {
        return response()->json(['success' => false, 'error' => $mensaje], 403);
    }

    public function getReports($id)
    {
        try {
            $parsed = $this->parseCompositeId($id);
            $realId = $parsed['realId'];

            if (!$realId) {
                return response()->json([], 200);
            }

            $column = $parsed['column'];
            if (!\App\Services\AccesoOrden::puedeVer(auth('sanctum')->user(), $column, $realId)) {
                return $this->sinPermiso();
            }

            $reports = WorkReport::with('technician:id,first_name,last_name,profile_picture')
                ->where($column, $realId)
                ->orderBy('created_at', 'desc')
                ->get();
            return response()->json($reports, 200);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Error al obtener reportes: ' . $e->getMessage()], 500);
        }
    }

    // La evidencia 4 (EXTRA) puede ser foto o un video de máximo 5 segundos; las demás, solo foto
    private const VIDEO_MAX_SEGUNDOS = 4;

    // Logo (resources/marca/marca_agua.png) que va en la esquina de cada evidencia
    private const MARCA_AGUA_ID = 'agente_marca_agua';

    private function reglaEvidencia(Request $request, bool $requerida): string
    {
        $base = $requerida ? 'required|file' : 'nullable|file';
        if (str_contains(strtoupper((string) $request->description), '[EXTRA]')) {
            return $base . '|mimes:jpeg,png,jpg,webp,mp4,mov,qt,webm|max:12288';
        }
        return $base . '|image|mimes:jpeg,png,jpg,webp|max:10240';
    }

    // Sube el logo a Cloudinary una sola vez (después queda en caché)
    private function asegurarMarcaAgua(Cloudinary $cloudinary): bool
    {
        return \Illuminate\Support\Facades\Cache::rememberForever('cloudinary_marca_agua_v1', function () use ($cloudinary) {
            $cloudinary->uploadApi()->upload(resource_path('marca/marca_agua.png'), [
                'public_id' => self::MARCA_AGUA_ID,
                'overwrite' => true,
                'invalidate' => true,
            ]);
            return true;
        });
    }

    // Sube la foto o el video a Cloudinary ya reducidos y con la marca de agua.
    // Fotos: máx. 1600 px, calidad automática, JPG. Videos: 720p, MP4 H.264 (el HEVC del iPhone no se ve en Android/Windows).
    // El video se rechaza si dura más de VIDEO_MAX_SEGUNDOS.
    // El ticket va sin marca de agua: es un documento de la empresa cliente.
    private function subirEvidencia($archivo, bool $marcaAgua = true): array
    {
        $cloudinary = new Cloudinary(env('CLOUDINARY_URL') ?: config('cloudinary.cloud_url'));
        $esVideo = str_starts_with((string) $archivo->getMimeType(), 'video/');

        $conMarca = false;
        if ($marcaAgua) {
            try {
                $conMarca = $this->asegurarMarcaAgua($cloudinary);
            } catch (\Exception $e) {
                // Si el logo no se pudo subir, la evidencia se guarda igual (sin marca)
                Log::warning('No se pudo preparar la marca de agua: ' . $e->getMessage());
            }
        }
        $marca = $conMarca ? [[
            'overlay' => self::MARCA_AGUA_ID,
            'gravity' => 'south_east',
            'width' => 0.28,
            'flags' => 'relative',
            'opacity' => 75,
            'x' => 16,
            'y' => 16,
        ]] : [];

        $opciones = $esVideo
            ? [
                'folder' => 'agente_reportes',
                'resource_type' => 'video',
                'format' => 'mp4',
                'transformation' => array_merge([[
                    'width' => 1280, 'height' => 1280, 'crop' => 'limit',
                    'quality' => 'auto', 'video_codec' => 'h264', 'audio_codec' => 'aac',
                ]], $marca),
            ]
            : [
                'folder' => 'agente_reportes',
                'resource_type' => 'image',
                'format' => 'jpg',
                'transformation' => array_merge([[
                    'width' => 1600, 'height' => 1600, 'crop' => 'limit', 'quality' => 'auto:good',
                ]], $marca),
            ];

        $respuesta = $cloudinary->uploadApi()->upload($archivo->getRealPath(), $opciones);

        // +0.5 s de tolerancia por el redondeo del celular
        if ($esVideo && (float) ($respuesta['duration'] ?? 0) > self::VIDEO_MAX_SEGUNDOS + 0.5) {
            try {
                $cloudinary->uploadApi()->destroy($respuesta['public_id'], ['resource_type' => 'video']);
            } catch (\Exception $e) {
                Log::warning('No se pudo borrar el video rechazado: ' . $e->getMessage());
            }
            return ['error' => 'El video dura ' . round($respuesta['duration'], 1) . ' s. El máximo es ' . self::VIDEO_MAX_SEGUNDOS . ' segundos.'];
        }

        return ['url' => $respuesta['secure_url']];
    }

    private const ETAPAS = ['antes', 'durante', 'despues', 'extra', 'ticket'];

    // Etapa de la evidencia: la que manda el front o, si no, la etiqueta "[ANTES]"… de la descripción
    private function etapaEvidencia(Request $request): ?string
    {
        $stage = strtolower((string) $request->input('stage'));
        if (in_array($stage, self::ETAPAS, true)) {
            return $stage;
        }
        $desc = mb_strtoupper((string) $request->description);
        foreach (['antes' => ['[ANTES]'], 'durante' => ['[DURANTE]'], 'despues' => ['[DESPUÉS]', '[DESPUES]'], 'extra' => ['[EXTRA]'], 'ticket' => ['[TICKET]']] as $etapa => $tags) {
            foreach ($tags as $tag) {
                if (str_contains($desc, $tag)) {
                    return $etapa;
                }
            }
        }
        return null;
    }

    // Si el trabajo ya se había cerrado "sin ticket" y después llega el ticket, se corrige el registro
    private function marcarTicketRecibido(?int $workOrderId): void
    {
        if (!$workOrderId) {
            return;
        }
        WorkOrder::withoutGlobalScopes()
            ->where('id', $workOrderId)
            ->where('ticket_status', 'sin_ticket')
            ->update(['ticket_status' => 'con_ticket']);
    }

    public function storeReport(Request $request, $id)
    {
        try {
            $request->validate([
                'description' => 'required|string',
                'image' => $this->reglaEvidencia($request, true),
            ]);

            $parsed = $this->parseCompositeId($id);
            $realId = $parsed['realId'];
            $column = $parsed['column'];
            $stage = $this->etapaEvidencia($request);

            // Solo quien hace el trabajo (o su admin) sube evidencias
            if (!\App\Services\AccesoOrden::puedeTrabajar($request->user(), $column, $realId)) {
                return $this->sinPermiso('Solo el técnico del trabajo puede subir evidencias.');
            }

            $fase = $this->faseEvidencia($request);
            if ($fase === 2) {
                // Reporte 2: solo antes y después de una orden con la segunda cotización aceptada
                if ($column !== 'work_order_id' || !in_array($stage, \App\Services\SegundaCotizacionRed::ETAPAS_REPORTE, true)) {
                    return response()->json(['success' => false, 'error' => 'El segundo reporte solo lleva fotos de antes y después.'], 422);
                }
                if ($motivo = $this->motivoFaseDosCerrada((int) $realId)) {
                    return response()->json(['success' => false, 'error' => $motivo], 403);
                }
            } elseif ($motivo = $this->motivoEvidenciaCerrada($request->user(), $this->estadoDelTrabajo($column, $realId))) {
                return response()->json(['success' => false, 'error' => $motivo], 403);
            }

            // Evidencia de un elemento: debe ser de este mismo trabajo
            $elementoId = $request->filled('work_order_component_id') ? (int) $request->work_order_component_id : null;
            if ($elementoId && ($column !== 'work_order_id' || !\App\Models\WorkOrderComponent::where('work_order_id', $realId)->whereKey($elementoId)->exists())) {
                return response()->json(['success' => false, 'error' => 'Ese elemento no pertenece a este trabajo.'], 422);
            }

            $subida = $this->subirEvidencia($request->file('image'), $stage !== 'ticket');
            if (isset($subida['error'])) {
                return response()->json(['success' => false, 'error' => $subida['error']], 422);
            }

            // Un solo ticket por trabajo: el nuevo reemplaza al anterior
            if ($stage === 'ticket') {
                WorkReport::where($column, $realId)->where('stage', 'ticket')->delete();
            }

            $report = WorkReport::create(array_merge([
                $column => $realId,
                'technician_id' => $request->user()->id,
                'work_order_component_id' => $elementoId,
                'stage' => $stage,
                'image_url' => $subida['url'],
                'description' => $request->description,
            ], $fase === 2 ? ['fase' => 2] : []));

            if ($stage === 'ticket' && $column === 'work_order_id') {
                $this->marcarTicketRecibido($realId);
            }

            return response()->json([
                'success' => true,
                'message' => 'Reporte guardado con éxito',
                'report' => $report
            ], 201);
        } catch (\Exception $e) {
            Log::error("Error guardando reporte: " . $e->getMessage());
            return response()->json(['success' => false, 'error' => 'Error al guardar reporte: ' . $e->getMessage()], 500);
        }
    }

    public function updateReport(Request $request, $id)
    {
        try {
            $request->validate([
                'description' => 'required|string',
                'image' => $this->reglaEvidencia($request, false),
            ]);

            $report = WorkReport::find($id);
            if (!$report) {
                return response()->json(['success' => false, 'error' => 'Reporte no encontrado'], 404);
            }
            if (!\App\Services\AccesoOrden::puedeTrabajar($request->user(), ...$this->trabajoDeReporte($report))) {
                return $this->sinPermiso('Solo el técnico del trabajo puede modificar sus evidencias.');
            }
            if ($motivo = $this->motivoReporteCerrado($request->user(), $report)) {
                return response()->json(['success' => false, 'error' => $motivo], 403);
            }

            $report->description = $request->description;
            $report->stage = $this->etapaEvidencia($request) ?? $report->stage;
            if ((int) ($report->fase ?? 1) === 2 && !in_array($report->stage, \App\Services\SegundaCotizacionRed::ETAPAS_REPORTE, true)) {
                return response()->json(['success' => false, 'error' => 'El segundo reporte solo lleva fotos de antes y después.'], 422);
            }

            if ($request->hasFile('image')) {
                $subida = $this->subirEvidencia($request->file('image'), $report->stage !== 'ticket');
                if (isset($subida['error'])) {
                    return response()->json(['success' => false, 'error' => $subida['error']], 422);
                }
                $report->image_url = $subida['url'];
            }

            $report->save();

            return response()->json([
                'success' => true,
                'message' => 'Reporte actualizado con éxito',
                'report' => $report
            ], 200);
        } catch (\Exception $e) {
            Log::error("Error actualizando reporte: " . $e->getMessage());
            return response()->json(['success' => false, 'error' => 'Error al actualizar reporte: ' . $e->getMessage()], 500);
        }
    }

    public function deleteReport(Request $request, $id)
    {
        try {
            $report = WorkReport::find($id);
            if (!$report) {
                return response()->json(['success' => false, 'error' => 'Reporte no encontrado'], 404);
            }
            if (!\App\Services\AccesoOrden::puedeTrabajar($request->user(), ...$this->trabajoDeReporte($report))) {
                return $this->sinPermiso('Solo el técnico del trabajo puede borrar sus evidencias.');
            }
            if ($motivo = $this->motivoReporteCerrado($request->user(), $report)) {
                return response()->json(['success' => false, 'error' => $motivo], 403);
            }

            $report->delete();

            return response()->json([
                'success' => true,
                'message' => 'Reporte eliminado con éxito'
            ], 200);
        } catch (\Exception $e) {
            Log::error("Error eliminando reporte: " . $e->getMessage());
            return response()->json(['success' => false, 'error' => 'Error al eliminar reporte: ' . $e->getMessage()], 500);
        }
    }

    // "work_order-5" → ['work_order_id', '5'];  "servicio-17" o "17" → ['service_id', '17']
    private function columnaReporteFinal($id)
    {
        if (str_contains($id, '-')) {
            [$prefix, $realId] = explode('-', $id, 2);
            return [$prefix === 'work_order' ? 'work_order_id' : 'service_id', $realId];
        }
        return ['service_id', $id];
    }

    // Cada guardado crea una versión nueva (#N+1); las anteriores no se tocan
    public function storeFinalReport(Request $request, $id)
    {
        if ((int) optional($request->user())->role_id === 3) {
            return response()->json(['success' => false, 'error' => 'No autorizado'], 403);
        }

        [$type, $realId] = $this->columnaReporteFinal($id);
        if ($realId === 'null' || !$realId) {
            return response()->json(['success' => false, 'error' => 'ID de trabajo inválido (null)'], 400);
        }
        if (!\App\Services\AccesoOrden::puedeTrabajar($request->user(), $type, (int) $realId)) {
            return $this->sinPermiso('Solo el técnico del trabajo o su administrador pueden guardar el reporte.');
        }

        try {
            // Copia completa de lo que se ve en el reporte (cliente, propiedad, técnico, logo...)
            $snapshot = $request->except(['service_id', 'work_order_id', 'version']);

            $report = DB::transaction(function () use ($request, $type, $realId, $snapshot) {
                $ultima = (int) FinalWorkReport::where($type, $realId)->lockForUpdate()->max('version');

                return FinalWorkReport::create([
                    $type => $realId,
                    'version' => $ultima + 1,
                    'folio' => $request->input('folio'),
                    'logo_url' => $request->input('logoUrl'),
                    'report_date' => $request->input('fechaTrabajo'),
                    'start_time' => $request->input('horaInicio'),
                    'end_time' => $request->input('horaFin'),
                    'description' => $request->input('descripcion'),
                    'materials' => $request->input('materiales'),
                    'observations' => $request->input('observaciones'),
                    'selected_images' => $request->input('imagenes'),
                    'data' => $snapshot,
                    'created_by' => optional($request->user())->id,
                ]);
            });

            return response()->json(['success' => true, 'report' => $report->load('creador')], 200);
        } catch (\Exception $e) {
            Log::error("Error en storeFinalReport: " . $e->getMessage());
            return response()->json(['success' => false, 'error' => $e->getMessage()], 500);
        }
    }

    // Devuelve la versión más reciente, o la indicada con ?version=N
    public function getFinalReport(Request $request, $id)
    {
        try {
            [$type, $realId] = $this->columnaReporteFinal($id);
            if ($realId === 'null' || !$realId) {
                return response()->json(null, 200);
            }
            if (!\App\Services\AccesoOrden::puedeVer($request->user(), $type, (int) $realId)) {
                return $this->sinPermiso();
            }

            $query = FinalWorkReport::with('creador')->where($type, $realId);
            if ($request->filled('version')) {
                $query->where('version', (int) $request->query('version'));
            }

            $report = $query->orderByDesc('version')->orderByDesc('id')->first();
            return response()->json($report, 200);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    // Historial de versiones del reporte oficial (la más reciente primero)
    public function getFinalReportVersions($id)
    {
        try {
            [$type, $realId] = $this->columnaReporteFinal($id);
            if ($realId === 'null' || !$realId) {
                return response()->json([], 200);
            }
            if (!\App\Services\AccesoOrden::puedeVer(auth('sanctum')->user(), $type, (int) $realId)) {
                return $this->sinPermiso();
            }

            $versiones = FinalWorkReport::with('creador')
                ->where($type, $realId)
                ->orderByDesc('version')
                ->orderByDesc('id')
                ->get(['id', 'version', 'folio', 'created_by', 'created_at'])
                ->map(fn ($r) => [
                    'id' => $r->id,
                    'version' => $r->version,
                    'folio' => $r->folio,
                    'autor' => $r->creador ? $r->creador->name : null,
                    'created_at' => $r->created_at,
                ]);

            return response()->json($versiones, 200);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /** La columna preferred_start existe (su migración puede no haber corrido aún). */
    private static function tienePreferredStart(): bool
    {
        static $existe = null;
        return $existe ??= \Illuminate\Support\Facades\Schema::hasColumn('services', 'preferred_start');
    }

    public function store(Request $request)
    {
        try {
            $request->validate([
                'property_id' => 'required|exists:properties,id',
                'title' => 'nullable|string|max:191',
                'property_area_id' => 'nullable|exists:property_areas,id',
                'foto' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:10240',
                'evidencia_1' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:10240',
                'evidencia_2' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:10240',
            ]);

            // Un solo levantamiento abierto por propiedad: si ya existe, se suma el técnico al mismo
            // (equipo) en lugar de crear un duplicado.
            if (str_contains(mb_strtolower((string) $request->title), 'levantamiento')) {
                $abierto = DB::table('services')
                    ->where('property_id', $request->property_id)
                    ->where('title', 'like', '%evantamiento%')
                    ->whereNotIn('status', ['completed', 'Finalizado', 'Listo', 'Cancelado'])
                    ->orderByDesc('id')
                    ->first();

                if ($abierto) {
                    // El cliente vuelve a pedir el mismo levantamiento: se actualiza su fecha preferida
                    if ($request->filled('preferred_start') && self::tienePreferredStart()) {
                        DB::table('services')->where('id', $abierto->id)->update([
                            'preferred_start' => $request->preferred_start,
                            'updated_at' => now(),
                        ]);
                    }

                    $rawTec = $request->input('technician_id', $request->input('tecnico_id'));
                    $tecId = !empty($rawTec) ? (int) str_replace('u_', '', (string) $rawTec) : null;
                    if ($tecId) {
                        DB::table('service_technician')->insertOrIgnore([
                            'service_id' => $abierto->id,
                            'technician_id' => $tecId,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                        $cambios = ['updated_at' => now()];
                        if (empty($abierto->assigned_to)) {
                            $cambios['assigned_to'] = $tecId;
                            $cambios['status'] = 'Programado';
                        }
                        DB::table('services')->where('id', $abierto->id)->update($cambios);
                    }

                    return response()->json([
                        'success' => true,
                        'message' => 'La propiedad ya tenía un levantamiento abierto; el técnico se sumó a ese mismo levantamiento.',
                        'service' => Service::withoutGlobalScopes()->find($abierto->id),
                        'reused' => true,
                    ], 200);
                }
            }

            $servicio = new Service();
            $servicio->property_id = $request->property_id;
            $servicio->property_area_id = $request->property_area_id;

            $user = $request->user();
            if ($user && $user->role_id == 3) {
                $servicio->requested_by = $user->id;
            } else {
                $servicio->requested_by = $request->filled('requested_by') ? $request->requested_by : null;
            }

            // --- SUBIDA A CLOUDINARY ---
            $cloudinary = new Cloudinary(env('CLOUDINARY_URL') ?: config('cloudinary.cloud_url'));

            // Caso retrocompatible (campo 'foto')
            if ($request->hasFile('foto')) {
                try {
                    $respuestaNube = $cloudinary->uploadApi()->upload($request->file('foto')->getRealPath(), [
                        'folder' => 'agente_servicios'
                    ]);
                    $servicio->evidence_path = $respuestaNube['secure_url'];
                } catch (\Exception $e) {
                    Log::error("Error subiendo evidencia a Cloudinary: " . $e->getMessage());
                }
            }

            // Evidencia 1
            if ($request->hasFile('evidencia_1')) {
                try {
                    $respuestaNube = $cloudinary->uploadApi()->upload($request->file('evidencia_1')->getRealPath(), [
                        'folder' => 'agente_servicios'
                    ]);
                    $servicio->evidence_path = $respuestaNube['secure_url'];
                } catch (\Exception $e) {
                    Log::error("Error subiendo evidencia_1: " . $e->getMessage());
                }
            }

            // Evidencia 2
            if ($request->hasFile('evidencia_2')) {
                try {
                    $respuestaNube = $cloudinary->uploadApi()->upload($request->file('evidencia_2')->getRealPath(), [
                        'folder' => 'agente_servicios'
                    ]);
                    // Intentamos guardar en evidence_path_2 si existe el atributo (vía asignación dinámica o si ya está en el modelo)
                    // Para evitar errores si la columna no existe aún, podemos usar un try catch o verificar Schema
                    $servicio->evidence_path_2 = $respuestaNube['secure_url'];
                } catch (\Exception $e) {
                    Log::error("Error subiendo evidencia_2: " . $e->getMessage());
                }
            }

            $rawTecnicoId = $request->filled('technician_id') ? $request->technician_id : ($request->filled('tecnico_id') ? $request->tecnico_id : null);
            $tecnicoId = !empty($rawTecnicoId) ? (int) str_replace('u_', '', (string)$rawTecnicoId) : null;
            if ($tecnicoId === 0) {
                $tecnicoId = null;
            }

            $servicio->service_category_id = $request->service_category_id ?? 1;
            $servicio->service_type = $request->service_type ?? $request->type ?? 'Mantenimiento';
            $servicio->priority = $request->priority ?? 'Media';
            $servicio->status = $tecnicoId ? 'Programado' : 'Por Asignar';

            // Generar título si no viene
            if (!$request->filled('title')) {
                $areaName = 'General';
                if ($request->property_area_id) {
                    $area = PropertyArea::find($request->property_area_id);
                    if ($area)
                        $areaName = $area->name;
                }
                $servicio->title = "Reporte: " . $areaName;
            } else {
                $servicio->title = $request->title;
            }

            $servicio->supervisor_name = $request->filled('supervisor_name') ? $request->supervisor_name : 'El propietario';
            $servicio->description = $request->description;

            $servicio->assigned_to = $tecnicoId;
            $servicio->scheduled_start = $request->filled('scheduled_start') ? $request->scheduled_start : ($request->filled('date') ? $request->date : now());
            $servicio->scheduled_end = $request->scheduled_end;

            // Red: fecha y hora en que el cliente prefiere la visita (el Root la ajusta con el técnico)
            if ($request->filled('preferred_start') && self::tienePreferredStart()) {
                $servicio->preferred_start = $request->preferred_start;
            }

            $servicio->save();

            if ($tecnicoId) {
                try {
                    DB::table('service_technician')->insertOrIgnore([
                        'service_id' => $servicio->id,
                        'technician_id' => $tecnicoId,
                        'created_at' => now(),
                        'updated_at' => now()
                    ]);
                } catch (\Exception $e) {
                    Log::warning('No se pudo asociar a service_technician: ' . $e->getMessage());
                }

                try {
                    $tecnicoUser = User::find($tecnicoId);
                    if ($tecnicoUser) {
                        Notification::send($tecnicoUser, new \App\Notifications\VisitRescheduled($servicio));
                    }
                } catch (\Exception $e) {
                    Log::warning('No se pudo notificar al técnico: ' . $e->getMessage());
                }
            }

            try {
                $admins = User::where('role_id', 0)->get();
                Notification::send($admins, new \App\Notifications\NewServiceRequested($servicio));
            } catch (\Exception $e) {
                \Log::error('Error al enviar notificación de nuevo servicio: ' . $e->getMessage());
            }

            if ($request->has('selected_components') && is_array($request->selected_components)) {
                $pivotData = [];
                foreach ($request->selected_components as $componentId) {
                    $pivotData[] = [
                        'service_id' => $servicio->id,
                        'property_component_id' => $componentId,
                        'created_at' => now(),
                        'updated_at' => now()
                    ];
                }
                DB::table('service_component')->insert($pivotData);
            }

            return response()->json([
                'success' => true,
                'message' => 'Servicio creado con éxito',
                'service' => $servicio
            ], 201);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al crear servicio: ' . $e->getMessage()
            ], 500);
        }
    }

    public function index(Request $request)
    {
        try {
            $user = $request->user();
            // La propiedad y su cliente se cargan sin TenantScope: una propiedad compartida puede ser de otro tenant
            $query = Service::with([
                    'property' => fn ($q) => $q->withoutGlobalScopes(),
                    'property.client' => fn ($q) => $q->withoutGlobalScopes(),
                    'technician',
                ])
                ->whereHas('property', fn ($q) => $q->withoutGlobalScopes())
                ->orderByDesc('created_at');

            // Propiedades que le compartieron al usuario: las usa como dueño
            $compartidas = \App\Services\AccesoPropiedad::compartidasCon($user);

            if ($user && $user->role_id == 3) {
                $cliente = DB::table('clients')->where('user_id', $user->id)->first();

                if ($cliente || !empty($compartidas)) {
                    $query->withoutGlobalScope(\App\Models\Scopes\TenantScope::class)
                        ->where(function ($q) use ($cliente, $compartidas) {
                            $q->whereIn('property_id', $compartidas);
                            if ($cliente) {
                                $q->orWhereHas('property', function ($qp) use ($cliente) {
                                    $qp->withoutGlobalScopes()->where('client_id', $cliente->id);
                                });
                            }
                        });
                } else {
                    return response()->json([], 200);
                }
            } elseif ($user && $user->role_id == 4) {
                // Autónomo: solo ve servicios de propiedades de su empresa (o asignados a técnicos de su empresa)
                // y los de propiedades que le compartieron. Sin tenant no se filtra por tenant NULL.
                $query->withoutGlobalScope(\App\Models\Scopes\TenantScope::class)
                    ->where(function ($q) use ($user, $compartidas) {
                        $q->whereIn('property_id', $compartidas);
                        if (!empty($user->tenant_id)) {
                            $q->orWhere('tenant_id', $user->tenant_id)
                                ->orWhereHas('property', function ($qp) use ($user) {
                                    $qp->where('tenant_id', $user->tenant_id);
                                })
                                ->orWhereHas('technician', function ($qt) use ($user) {
                                    $qt->where('tenant_id', $user->tenant_id);
                                });
                        }
                    });
            } elseif ($user && $user->role_id == 1) {
                // ADMIN (Rol 1): Solo ve levantamientos vinculados a su tenant / administración y sus técnicos
                $query->where(function ($q) use ($user) {
                    if (!empty($user->tenant_id)) {
                        $q->where('tenant_id', $user->tenant_id)
                            ->orWhereHas('property', function ($qp) use ($user) {
                                $qp->where('tenant_id', $user->tenant_id);
                            })
                            ->orWhereHas('technician', function ($qt) use ($user) {
                                $qt->where('tenant_id', $user->tenant_id);
                            });
                    } else {
                        // Admin matriz sin tenant asignado: solo servicios de la matriz (sin tenant o tenant_id = 1)
                        $q->whereNull('tenant_id')
                            ->orWhere('tenant_id', 1)
                            ->orWhereHas('property', function ($qp) {
                                $qp->whereNull('tenant_id')->orWhere('tenant_id', 1);
                            });
                    }
                });
            } elseif ($user && $user->role_id !== 0 && $user->tenant_id) {
                $query->where(function ($q) use ($user) {
                    $q->where('tenant_id', $user->tenant_id)
                        ->orWhereHas('property', function ($qp) use ($user) {
                            $qp->where('tenant_id', $user->tenant_id);
                        })
                        ->orWhereHas('technician', function ($qt) use ($user) {
                            $qt->where('tenant_id', $user->tenant_id);
                        });
                });
            }

            $servicios = $query->get();

            $formateados = $servicios->map(function ($s) {
                return [
                    'id' => $s->id,
                    'tenant_id' => $s->tenant_id ?: ($s->property ? $s->property->tenant_id : null),
                    'property_id' => $s->property_id,
                    'title' => $s->title,
                    'priority' => $s->priority,
                    'status' => $s->status,
                    'assigned_to' => $s->assigned_to,
                    'tecnico_id' => $s->technician ? $s->technician->id : $s->assigned_to,
                    'tecnico_nombre' => $s->technician
                        ? ($s->technician->first_name . ' ' . $s->technician->last_name)
                        : '⚠️ Por Asignar',

                    'propiedad_nombre' => $s->property ? $s->property->property_name : 'N/A',
                    'propiedad_tipo' => $s->property ? $s->property->type : 'N/A',
                    'curp' => $s->property ? $s->property->custom_curp : 'S/N',
                    'cliente_nombre' => ($s->property && $s->property->client) ? $s->property->client->name : 'Usuario',
                    'cliente_telefono' => ($s->property && $s->property->client) ? $s->property->client->phone : '',
                    'cliente_email' => ($s->property && $s->property->client) ? $s->property->client->email : '',
                    'direccion' => $s->property ? $s->property->address : 'N/A',
                    'fecha_programada' => $s->scheduled_start,
                    'fecha_preferida' => $s->preferred_start ?? null,
                    'foto_fachada' => $s->property ? $s->property->facade_photo_path : null,
                    'supervisor_name' => $s->supervisor_name,
                    'description' => $s->description,
                    'prioridad' => $s->priority,
                ];
            });

            return response()->json($formateados, 200);

        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function assignTechnician(Request $request, $id)
    {
        try {
            $servicio = Service::with('property.client')->find($id);

            if (!$servicio) {
                return response()->json(['success' => false, 'message' => 'Servicio no encontrado'], 404);
            }

            $cleanTechId = $request->filled('tecnico_id') ? (int) str_replace('u_', '', (string)$request->tecnico_id) : null;
            if ($cleanTechId === 0) $cleanTechId = null;
            $servicio->assigned_to = $cleanTechId;
            $servicio->scheduled_start = $request->scheduled_start;
            $servicio->arrival_status = 'PENDIENTE';
            $servicio->arrived_at = null;
            $servicio->arrived_latitude = null;
            $servicio->arrived_longitude = null;
            $servicio->status = 'Programado';
            $servicio->save();

            if ($servicio->property && $servicio->property->client && $servicio->property->client->user_id) {
                $clienteUser = User::find($servicio->property->client->user_id);

                if ($clienteUser) {
                    Notification::send(\App\Services\AccesoPropiedad::conInvitados($clienteUser, $servicio->property_id), new \App\Notifications\VisitRescheduled($servicio));
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Técnico asignado y visita programada correctamente.'
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error en la asignación: ' . $e->getMessage()
            ], 500);
        }
    }

    public function assignWorkOrder(Request $request, $id)
    {
        try {
            $servicio = Service::find($id);

            if (!$servicio) {
                return response()->json(['success' => false, 'message' => 'Servicio no encontrado'], 404);
            }

            if ($request->has('tecnicos_ids') && is_array($request->tecnicos_ids)) {
                $cleanedIds = array_map(function($id) {
                    return (int) str_replace('u_', '', (string)$id);
                }, $request->tecnicos_ids);
                $servicio->technicians()->sync($cleanedIds);
                if (count($cleanedIds) > 0) {
                    $servicio->assigned_to = $cleanedIds[0]; // backward compatibility
                } else {
                    $servicio->assigned_to = null;
                }
            } else if ($request->has('tecnico_id')) {
                $cleanTech = $request->tecnico_id ? (int) str_replace('u_', '', (string)$request->tecnico_id) : null;
                if ($cleanTech === 0) $cleanTech = null;
                $servicio->assigned_to = $cleanTech;
                if ($cleanTech) {
                    $servicio->technicians()->sync([$cleanTech]);
                }
            }

            if ($request->has('scheduled_start')) {
                $servicio->scheduled_start = $request->scheduled_start;
            }
            if ($request->has('custom_checklist')) {
                $servicio->custom_checklist = $request->custom_checklist;
            }

            // Reset arrival status if the job is rescheduled or reassigned
            if ($request->has('scheduled_start') || $request->has('tecnicos_ids') || $request->has('tecnico_id')) {
                $servicio->arrival_status = 'PENDIENTE';
                $servicio->arrived_at = null;
                $servicio->arrived_latitude = null;
                $servicio->arrived_longitude = null;
            }

            $servicio->status = 'Programado';
            $servicio->save();

            $techIdsToNotify = [];
            if ($request->has('tecnicos_ids')) {
                $techIdsToNotify = $request->tecnicos_ids;
            } else if ($request->has('tecnico_id')) {
                $techIdsToNotify = [$request->tecnico_id];
            }

            foreach ($techIdsToNotify as $tId) {
                $tecnicoUser = User::find($tId);
                if ($tecnicoUser) {
                    \Illuminate\Support\Facades\Notification::send($tecnicoUser, new \App\Notifications\WorkAssigned($servicio));
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Trabajo y Checklist asignados correctamente al equipo.'
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error en la asignación: ' . $e->getMessage()
            ], 500);
        }
    }

    public function show($identifier)
    {
        try {
            $parsed = $this->parseCompositeId($identifier);
            $realId = $parsed['realId'];
            $model = null;
            $isWorkOrder = false;

            if ($parsed['isWorkOrder']) {
                $model = WorkOrder::withoutGlobalScopes()->with(['property.client', 'tecnico', 'technicians', 'networkQuotes.technician'])->find($realId);
                if ($model) {
                    $isWorkOrder = true;
                } else {
                    $model = Service::withoutGlobalScopes()->with(['property.client', 'technician', 'technicians'])->find($realId);
                }
            } elseif ($parsed['isService']) {
                $model = Service::withoutGlobalScopes()->with(['property.client', 'technician', 'technicians'])->find($realId);
                if (!$model) {
                    $model = WorkOrder::withoutGlobalScopes()->with(['property.client', 'tecnico', 'technicians', 'networkQuotes.technician'])->find($realId);
                    if ($model) {
                        $isWorkOrder = true;
                    }
                }
            } else {
                // Fallback: Buscar en WorkOrder primero si es numérico, luego en Service
                $model = WorkOrder::withoutGlobalScopes()->with(['property.client', 'tecnico', 'technicians', 'networkQuotes.technician'])->find($realId);
                if ($model) {
                    $isWorkOrder = true;
                } else {
                    $model = Service::withoutGlobalScopes()->with(['property.client', 'technician', 'technicians'])->find($realId);
                }
            }

            if (!$model) {
                return response()->json(['error' => 'Registro no encontrado'], 404);
            }

            $property = \App\Models\Property::withoutGlobalScopes()
                ->with(['client' => function ($q) {
                    $q->withoutGlobalScopes(); }])
                ->find($model->property_id);
            $client = $property ? $property->client : null;

            $secciones = $this->getFormattedSecciones($model->property_id);

            // Map the team
            $team = [];
            if ($model->technicians && $model->technicians->count() > 0) {
                foreach ($model->technicians as $t) {
                    $team[] = [
                        'id' => $t->id,
                        'name' => $t->first_name . ' ' . $t->last_name,
                        'picture' => $t->profile_picture,
                        'email' => $t->email,
                        'phone_number' => $t->phone_number,
                        'role' => 'TÉCNICO'
                    ];
                }
            } else if ($isWorkOrder && $model->tecnico) {
                $team[] = [
                    'id' => $model->tecnico->id,
                    'name' => $model->tecnico->first_name . ' ' . $model->tecnico->last_name,
                    'picture' => $model->tecnico->profile_picture,
                    'email' => $model->tecnico->email,
                    'phone_number' => $model->tecnico->phone_number,
                    'role' => 'TÉCNICO'
                ];
            } else if (!$isWorkOrder && $model->technician) {
                $team[] = [
                    'id' => $model->technician->id,
                    'name' => $model->technician->first_name . ' ' . $model->technician->last_name,
                    'picture' => $model->technician->profile_picture,
                    'email' => $model->technician->email,
                    'phone_number' => $model->technician->phone_number,
                    'role' => 'TÉCNICO'
                ];
            }

            if ($isWorkOrder) {
                return response()->json([
                    'id' => $model->id,
                    'tipo_registro' => 'work_order',
                    'titulo' => ($model->type ?? 'Trabajo') . ' - ' . ($model->zone ?? 'General'),
                    'estado' => $model->status,
                    'prioridad' => $model->priority,
                    'identificador_curp' => $property ? $property->custom_curp : 'S/N',
                    'propietario' => $client ? $client->name : 'Sin Propietario',
                    'telefono_cliente' => $client ? $client->phone : null,
                    'direccion' => $property ? $property->address : 'Dirección no registrada',
                    'coordenadas' => $property ? $property->coordinates : null,
                    'coordinates' => $property ? $property->coordinates : null,
                    'tipoPropiedad' => $property ? strtoupper($property->type) : 'N/A',
                    'propiedad_nombre' => $property ? $property->property_name : 'Propiedad Sin Nombre',
                    'foto_fachada' => $property ? $property->facade_photo_path : null,
                    'cliente_email' => $client ? $client->email : null,
                    'tecnico' => $model->tecnico ? ($model->tecnico->first_name . ' ' . $model->tecnico->last_name) : 'Sin Asignar',
                    'tecnico_email' => $model->tecnico ? $model->tecnico->email : null,
                    'tecnico_celular' => $model->tecnico ? $model->tecnico->phone_number : null,
                    'technicians' => $team,
                    'fecha_programada' => $model->scheduled_at ? $model->scheduled_at->format('Y-m-d H:i:s') : null,
                    'descripcion' => $model->description,
                    'equipment' => $model->equipment,
                    'equipo_afectado' => $model->equipment,
                    'custom_checklist' => $model->custom_checklist,
                    'property_id' => $model->property_id,
                    'evidencias' => array_values(array_filter([$model->evidence_path, $model->evidence_path_2])),
                    'secciones' => $secciones,
                    'zone' => $model->zone,
                    'is_from_network' => (bool) ($model->is_from_network || ($model->networkQuotes && $model->networkQuotes->count() > 0)),
                    'network_quotes' => $model->networkQuotes
                ], 200);
            } else {
                return response()->json([
                    'id' => $model->id,
                    'tipo_registro' => 'servicio',
                    'titulo' => $model->title,
                    'estado' => $model->status,
                    'prioridad' => $model->priority,
                    'identificador_curp' => $property ? $property->custom_curp : 'S/N',
                    'propietario' => $client ? $client->name : 'Sin Propietario',
                    'telefono_cliente' => $client ? $client->phone : null,
                    'direccion' => $property ? $property->address : 'Dirección no registrada',
                    'coordenadas' => $property ? $property->coordinates : null,
                    'coordinates' => $property ? $property->coordinates : null,
                    'tipoPropiedad' => $property ? strtoupper($property->type) : 'N/A',
                    'propiedad_nombre' => $property ? $property->property_name : 'Propiedad Sin Nombre',
                    'foto_fachada' => $property ? $property->facade_photo_path : null,
                    'cliente_email' => $client ? $client->email : null,
                    'tecnico' => $model->technician ? ($model->technician->first_name . ' ' . $model->technician->last_name) : 'Sin Asignar',
                    'tecnico_email' => $model->technician ? $model->technician->email : null,
                    'tecnico_celular' => $model->technician ? $model->technician->phone_number : null,
                    'technicians' => $team,
                    'fecha_programada' => $model->scheduled_start,
                    'descripcion' => $model->description,
                    'equipment' => $model->equipment ?? null,
                    'equipo_afectado' => $model->equipment ?? null,
                    'property_id' => $model->property_id,
                    'evidencias' => [],
                    'secciones' => $secciones,
                    'zone' => $model->area ? $model->area->name : 'General'
                ], 200);
            }

        } catch (\Exception $e) {
            return response()->json(['error' => 'Error al cargar el detalle: ' . $e->getMessage()], 500);
        }
    }


    // ... (rest of the methods confirmedCitaCliente, solicitarReprogramacion, getTecnicoServicios, update remain unchanged)

    public function confirmarCitaCliente($id)
    {
        try {
            $servicio = Service::find($id);

            if (!$servicio) {
                return response()->json(['success' => false, 'message' => 'Servicio no encontrado'], 404);
            }

            $servicio->status = 'Visita Confirmada';
            $servicio->save();

            $admins = User::where('role_id', 0)->get();

            Notification::send($admins, new \App\Notifications\VisitConfirmed($servicio));

            // Enviar notificación al Técnico asignado
            if ($servicio->assigned_to) {
                $tecnico = User::find($servicio->assigned_to);
                if ($tecnico) {
                    Notification::send($tecnico, new \App\Notifications\VisitConfirmed($servicio));
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Cita confirmada correctamente por el cliente.'
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al confirmar la cita: ' . $e->getMessage()
            ], 500);
        }
    }

    public function solicitarReprogramacion(Request $request, $id)
    {
        try {
            $servicio = Service::find($id);

            if (!$servicio) {
                return response()->json(['success' => false, 'message' => 'Servicio no encontrado'], 404);
            }

            $request->validate([
                'fecha_sugerida' => 'required',
                'motivo' => 'nullable|string'
            ]);

            $notaReprogramacion = "\n[ALERTA DE REPROGRAMACIÓN]: El cliente solicita cambiar la visita al: " .
                $request->fecha_sugerida . ". Motivo: " .
                ($request->motivo ?? 'Sin motivo especificado.');

            $servicio->status = 'Reprogramación Solicitada';

            $servicio->description = $servicio->description . $notaReprogramacion;

            $servicio->save();

            $admins = User::where('role_id', 0)->get();

            Notification::send($admins, new \App\Notifications\RescheduleRequested($servicio, $request->fecha_sugerida));

            return response()->json([
                'success' => true,
                'message' => 'Solicitud de reprogramación enviada.'
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al solicitar reprogramación: ' . $e->getMessage()
            ], 500);
        }
    }

    public function getTecnicoServicios($idTecnico)
    {
        try {
            // 1. Servicios (con columnas seguras)
            $servicios = DB::table('services')
                ->join('properties', 'services.property_id', '=', 'properties.id')
                ->leftJoin('clients', 'properties.client_id', '=', 'clients.id')
                ->leftJoin('service_technician', 'services.id', '=', 'service_technician.service_id')
                ->select(
                    'services.id',
                    'services.title',
                    'services.description',
                    'services.status',
                    'services.assigned_to',
                    'services.scheduled_start',
                    'services.scheduled_end',
                    'services.real_start',
                    'services.real_end',
                    'services.arrival_status',
                    'services.arrived_at',
                    'services.property_id',
                    'services.priority',
                    'services.supervisor_name',
                    'services.created_at',
                    'services.updated_at',
                    'properties.property_name',
                    'properties.address',
                    'properties.coordinates',
                    'properties.custom_curp',
                    'properties.levantamiento_realizado',
                    'properties.facade_photo_path as facade_photo',
                    'clients.name as client_name',
                    'clients.phone as client_phone'
                )
                ->where(function ($query) use ($idTecnico) {
                    $query->where('services.assigned_to', $idTecnico)
                        ->orWhere('service_technician.technician_id', $idTecnico);
                })
                ->distinct('services.id')
                ->get();

            // 2. Work Orders (con columnas seguras)
            $workOrders = DB::table('work_orders')
                ->join('properties', 'work_orders.property_id', '=', 'properties.id')
                ->leftJoin('clients', 'properties.client_id', '=', 'clients.id')
                ->leftJoin('work_order_technician', 'work_orders.id', '=', 'work_order_technician.work_order_id')
                ->select(
                    'work_orders.id',
                    'work_orders.type',
                    'work_orders.zone',
                    'work_orders.description',
                    'work_orders.status',
                    'work_orders.tecnico_id',
                    'work_orders.batch_id',
                    'work_orders.scheduled_at',
                    'work_orders.arrival_status',
                    'work_orders.arrived_at',
                    'work_orders.property_id',
                    'work_orders.priority',
                    'work_orders.created_at',
                    'work_orders.updated_at',
                    'properties.property_name',
                    'properties.address',
                    'properties.coordinates',
                    'properties.custom_curp',
                    'properties.levantamiento_realizado',
                    'properties.facade_photo_path as facade_photo',
                    'clients.name as client_name',
                    'clients.phone as client_phone'
                )
                ->where(function ($query) use ($idTecnico) {
                    $query->where('work_orders.tecnico_id', $idTecnico)
                        ->orWhere('work_order_technician.technician_id', $idTecnico);
                })
                ->distinct('work_orders.id')
                ->get();

            // Levantamiento: el título/tipo dice "levantamiento" (misma regla que al finalizarlo).
            // La propiedad "ya tiene levantamiento" si tiene zonas registradas o está marcada como realizado.
            $propertyIds = $servicios->pluck('property_id')->concat($workOrders->pluck('property_id'))->filter()->unique()->values();
            $areasPorPropiedad = $propertyIds->isEmpty() ? collect() : DB::table('property_areas')
                ->whereIn('property_id', $propertyIds)
                ->groupBy('property_id')
                ->select('property_id', DB::raw('COUNT(*) as total'))
                ->pluck('total', 'property_id');
            $marcarLevantamiento = function ($item, $texto) use ($areasPorPropiedad) {
                $zonas = (int) ($areasPorPropiedad[$item->property_id] ?? 0);
                $item->es_levantamiento = str_contains(mb_strtolower((string) $texto), 'levantamiento');
                $item->zonas_registradas = $zonas;
                $item->tiene_levantamiento = $zonas > 0 || (bool) ($item->levantamiento_realizado ?? false);
                return $item;
            };
            $servicios = $servicios->map(fn ($s) => $marcarLevantamiento($s, $s->title));
            $workOrders = $workOrders->map(fn ($w) => $marcarLevantamiento($w, $w->type ?? ''));

            // Tamaño del equipo de cada servicio (técnicos en service_technician + responsable)
            $equipos = $servicios->isEmpty() ? collect() : DB::table('service_technician')
                ->whereIn('service_id', $servicios->pluck('id'))
                ->get(['service_id', 'technician_id'])
                ->groupBy('service_id');
            $servicios = $servicios->map(function ($s) use ($equipos) {
                $s->equipo_count = ($equipos[$s->id] ?? collect())->pluck('technician_id')
                    ->push($s->assigned_to)->filter()->unique()->count();
                return $s;
            });

            // Un solo levantamiento por propiedad: si hay registros repetidos (históricos), se entrega
            // el abierto más reciente; si todos están cerrados, el finalizado más reciente.
            $cerrados = ['completed', 'Finalizado', 'Listo'];
            [$levantamientos, $otros] = $servicios->partition(fn ($s) => $s->es_levantamiento);
            $levantamientos = $levantamientos->groupBy('property_id')->map(function ($grupo) use ($cerrados) {
                $abiertos = $grupo->reject(fn ($s) => in_array($s->status, $cerrados, true));
                $elegido = ($abiertos->isNotEmpty() ? $abiertos : $grupo)->sortByDesc('id')->first();
                $elegido->equipo_count = max($grupo->max('equipo_count'), $elegido->equipo_count);
                return $elegido;
            })->values();
            $servicios = $otros->values()->concat($levantamientos);

            // Ícono de QR de acceso en la tarjeta (solo la bandera, nunca la imagen)
            try {
                \App\Services\AccesoQr::marcarListado($workOrders, $servicios);
            } catch (\Throwable $e) {
                Log::warning('No se pudo marcar QR de acceso en la lista del técnico: ' . $e->getMessage());
            }

            // 3. Unificar normalizando campos para el frontend
            $unificados = $servicios->map(function ($s) {
                $s->composite_id = "servicio-{$s->id}";
                $s->tipo_registro = 'servicio';
                $s->coordenadas = $s->coordinates;
                return $s;
            })->concat($workOrders->map(function ($w) {
                $w->composite_id = "work_order-{$w->id}";
                $w->tipo_registro = 'work_order';
                $w->assigned_to = $w->tecnico_id;
                $w->scheduled_start = $w->scheduled_at;
                $w->coordenadas = $w->coordinates;
                // Generar título si no existe
                $w->title = ($w->type ?? 'Trabajo') . ' - ' . ($w->zone ?? 'General');
                return $w;
            }));

            return response()->json($unificados->values());

        } catch (\Exception $e) {
            Log::error("Error en getTecnicoServicios: " . $e->getMessage());
            return response()->json([
                'error' => 'Error interno del servidor',
                'details' => $e->getMessage()
            ], 500);
        }
    }

    public function update(Request $request, $id)
    {
        try {
            $servicio = Service::find($id);
            // Levantamiento de una casa de la Red asignado a un técnico interno (otra empresa)
            if (!$servicio) {
                $candidato = Service::withoutGlobalScopes()->find($id);
                if ($candidato && \App\Services\PropiedadRed::tecnicoAsignado(auth('sanctum')->user(), $candidato->property_id)) {
                    $servicio = $candidato;
                }
            }

            if (!$servicio) {
                $workOrder = WorkOrder::find($id);
                if ($workOrder) {
                    if ($request->has('status')) {
                        $workOrder->status = $request->status;
                    }
                    if ($request->has('custom_checklist')) {
                        $workOrder->custom_checklist = $request->custom_checklist;
                    }
                    $workOrder->save();
                    return response()->json(['success' => true, 'message' => 'Orden de Trabajo actualizada', 'work_order' => $workOrder], 200);
                }
                return response()->json(['success' => false, 'message' => 'No encontrado'], 404);
            }

            // Solo los administradores pueden finalizar un levantamiento (los técnicos pueden editarlo siempre)
            $esCierre = in_array($request->status, ['completed', 'Finalizado', 'Listo'], true);
            $actor = auth('sanctum')->user();
            if ($esCierre && str_contains(mb_strtolower((string) $servicio->title), 'levantamiento')
                && (!$actor || !in_array((int) $actor->role_id, [0, 1], true))) {
                return response()->json(['success' => false, 'message' => 'Solo un administrador puede finalizar el levantamiento.'], 403);
            }

            if ($request->has('status')) {
                $servicio->status = $request->status;
                if ($request->status === 'completed' || $request->status === 'Finalizado' || $request->status === 'Listo') {
                    $servicio->real_end = now();

                    // Si el servicio es un levantamiento, marcamos la propiedad como realizada
                    if (str_contains(strtolower($servicio->title), 'levantamiento')) {
                        $propiedad = \App\Models\Property::find($servicio->property_id);
                        if ($propiedad) {
                            $propiedad->levantamiento_realizado = true;
                            $propiedad->save();
                            \Log::info("Propiedad {$propiedad->id} marcada como LEVANTAMIENTO REALIZADO por término de servicio.");

                            // NOTIFICAR A LOS ADMINS
                            try {
                                $admins = \App\Models\User::whereIn('role_id', [0, 1])->get();
                                $notification = new \App\Notifications\ClientSurveyCompletedNotification($propiedad);
                                foreach ($admins as $admin) {
                                    $admin->notify($notification);
                                }
                            } catch (\Exception $e) {
                                \Log::error("Error notificando término de levantamiento técnico: " . $e->getMessage());
                            }
                        }
                    }
                }
            }

            $servicio->save();

            return response()->json([
                'success' => true,
                'message' => 'Servicio actualizado correctamente.',
                'service' => $servicio
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al actualizar servicio: ' . $e->getMessage()
            ], 500);
        }
    }
    private function getFormattedSecciones($propertyId)
    {
        if (!$propertyId)
            return [];

        // Obtener solo las áreas que no son huérfanas
        $areas = DB::table('property_areas as a')
            ->where('a.property_id', $propertyId)
            ->where(function ($q) {
                $q->whereNull('a.parent_id')
                    ->orWhereExists(function ($sub) {
                        $sub->select(DB::raw(1))
                            ->from('property_areas as p')
                            ->whereColumn('p.id', 'a.parent_id');
                    });
            })
            ->get();

        if ($areas->isEmpty())
            return [];

        return $areas->map(function ($area) {
            // Buscar si tiene un parent para la agrupación en el frontend
            $parent = null;
            if ($area->parent_id) {
                $parent = DB::table('property_areas')->where('id', $area->parent_id)->first();
            }

            // Obtener los componentes (inventario) de esta área específica
            $components = DB::table('property_components')
                ->where('property_area_id', $area->id)
                ->get();

            // Obtener categorías explícitas guardadas para el área
            $explicitCategories = DB::table('property_maintenance_categories')
                ->where('property_area_id', $area->id)
                ->get();

            // Agrupar componentes por su categoría
            $groupedComponents = $components->groupBy('category');

            // Asegurar que las categorías explícitas existan en el grupo, aunque estén vacías
            foreach ($explicitCategories as $cat) {
                if (!$groupedComponents->has($cat->name)) {
                    $groupedComponents->put($cat->name, collect([]));
                }
            }

            // Mapear para formar las 'subSecciones' que espera React
            $subSecciones = $groupedComponents->map(function ($items, $catName) use ($explicitCategories) {
                $catRecord = $explicitCategories->firstWhere('name', $catName);
                return [
                    'id' => $catRecord ? $catRecord->id : null,
                    'nombre' => $catName ?: 'General',
                    'inventario' => $items->map(function ($item) {
                        // Mapear campos para que el frontend (React) los detecte correctamente
                        return [
                            'id' => $item->id,
                            'nombre' => $item->sub_category,
                            'categoria' => $item->category,
                            'marca' => $item->brand,
                            'modelo' => $item->model_or_color,
                            'estado' => $item->status,
                            'cantidad' => $item->quantity,
                            'observaciones' => $item->observations,
                            'foto' => $item->image_path,
                            'foto_secundaria' => $item->image_path_secondary,
                            'serial_number' => $item->serial_number,
                            'property_area_id' => $item->property_area_id,
                            // Alias para compatibilidad con el modal de edición que usa nombres de BD
                            'sub_category' => $item->sub_category,
                            'brand' => $item->brand,
                            'model_or_color' => $item->model_or_color,
                            'status' => $item->status,
                            'quantity' => $item->quantity,
                            'observations' => $item->observations,
                            'image_path' => $item->image_path,
                            'image_path_secondary' => $item->image_path_secondary,
                            // Incluir la galería de imágenes de cada componente
                            'galleries' => DB::table('component_galleries')
                                ->where('property_component_id', $item->id)
                                ->get()
                        ];
                    })->values()
                ];
            })->values();

            return [
                'id' => $area->id,
                'titulo' => $area->name,
                'foto' => $area->image_path,
                'subSecciones' => $subSecciones,
                'parent' => $parent
            ];
        });
    }

    public function updateTechnicianLocation(Request $request)
    {
        try {
            $user = auth('sanctum')->user();
            if (!$user) {
                return response()->json(['error' => 'No autenticado'], 401);
            }

            $request->validate([
                'latitude' => 'required|numeric',
                'longitude' => 'required|numeric',
            ]);

            \App\Models\TechnicianLocation::updateOrCreate(
                ['user_id' => $user->id],
                [
                    'latitude' => $request->latitude,
                    'longitude' => $request->longitude,
                    'updated_at' => now()
                ]
            );

            return response()->json(['success' => true, 'message' => 'Ubicación actualizada correctamente']);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Error al actualizar ubicación: ' . $e->getMessage()], 500);
        }
    }

    public function confirmArrival(Request $request, $id)
    {
        try {
            $user = auth('sanctum')->user();
            $parsed = $this->parseCompositeId($id);
            $realId = $parsed['realId'];
            $isWorkOrder = $parsed['isWorkOrder'];

            $lat = $request->latitude ?? null;
            $lng = $request->longitude ?? null;
            $now = now()->setTimezone('America/Merida');

            if ($isWorkOrder) {
                $item = WorkOrder::withoutGlobalScopes()->find($realId);
                if (!$item) {
                    $item = Service::withoutGlobalScopes()->find($realId);
                }
            } else {
                $item = Service::withoutGlobalScopes()->find($realId);
                if (!$item) {
                    $item = WorkOrder::withoutGlobalScopes()->find($realId);
                }
            }

            if (!$item) {
                return response()->json(['error' => 'Trabajo no encontrado'], 404);
            }

            // Red (técnicos 6, 7, 8): la hora de llegada se registra una sola vez; si ya llegó,
            // se conserva la primera y no se vuelve a notificar. Agente Solutions conserva su flujo.
            $esTecnicoRed = $user && \App\Services\RolesRed::esTecnico($user->role_id);
            $yaHabiaLlegado = $esTecnicoRed && !empty($item->arrived_at);
            if (!$yaHabiaLlegado) {
                $item->arrived_at = $now->format('Y-m-d H:i:s');
                $item->arrived_latitude = $lat;
                $item->arrived_longitude = $lng;
                $item->arrival_status = 'EN_SITIO';
                $item->save();
            }
            $llegada = \Carbon\Carbon::parse($item->arrived_at)->format('Y-m-d H:i:s');

            // Guardar o actualizar ubicación en vivo del técnico
            if ($user && $lat && $lng) {
                DB::table('technician_locations')->updateOrInsert(
                    ['user_id' => $user->id],
                    [
                        'latitude' => $lat,
                        'longitude' => $lng,
                        'updated_at' => $now
                    ]
                );
            }

            if ($yaHabiaLlegado) {
                return response()->json([
                    'success' => true,
                    'message' => 'La llegada ya estaba registrada.',
                    'arrived_at' => $llegada,
                    'arrival_status' => 'EN_SITIO'
                ]);
            }

            // Notificar la llegada del técnico
            try {
                $property = \App\Models\Property::withoutGlobalScopes()->find($item->property_id);
                $propName = $property ? ($property->property_name ?: $property->address) : 'la propiedad';
                $notif = new \App\Notifications\TechnicianArrivedNotification($user, $item, $propName, $esTecnicoRed && $item instanceof WorkOrder);

                // Red: solo se avisa al dueño de la propiedad y a sus invitados, no a Root ni a los Admin
                if ($esTecnicoRed && $item instanceof WorkOrder) {
                    foreach (\App\Services\AccesoPropiedad::interesadosDeOrden($item->id, (int) $user->id) as $duenoId) {
                        User::withoutGlobalScopes()->find($duenoId)?->notify($notif);
                    }
                    return response()->json([
                        'success' => true,
                        'message' => 'Llegada confirmada con éxito.',
                        'arrived_at' => $llegada,
                        'arrival_status' => 'EN_SITIO'
                    ]);
                }

                // Agente Solutions: Root, Admins y el cliente de la propiedad
                // (withoutGlobalScopes para que Root y Admin la reciban sin importar el tenant_id)
                $admins = User::withoutGlobalScopes()->whereIn('role_id', [0, 1])->get();
                foreach ($admins as $admin) {
                    $admin->notify($notif);
                }

                if ($property && $property->client_id) {
                    $clientRecord = DB::table('clients')->where('id', $property->client_id)->first();
                    if ($clientRecord && $clientRecord->user_id) {
                        $clientUser = User::withoutGlobalScopes()->find($clientRecord->user_id);
                        if ($clientUser) {
                            // Dueño e invitados de la propiedad compartida
                            Notification::send(\App\Services\AccesoPropiedad::conInvitados($clientUser, $property->id), $notif);
                        }
                    }
                }
            } catch (\Exception $notifErr) {
                Log::warning("No se pudo enviar la notificación de llegada: " . $notifErr->getMessage());
            }

            return response()->json([
                'success' => true,
                'message' => 'Llegada confirmada con éxito.',
                'arrived_at' => $llegada,
                'arrival_status' => 'EN_SITIO'
            ]);

        } catch (\Exception $e) {
            return response()->json(['error' => 'Error al confirmar llegada: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Red: el dueño de la propiedad confirma que el técnico ya llegó y autoriza el inicio del trabajo.
     * Requiere que el técnico haya marcado su llegada (arrived_at). Solo se registra una vez.
     */
    public function clientConfirmArrival(Request $request, $id)
    {
        try {
            $user = auth('sanctum')->user();
            if (!$user) {
                return response()->json(['error' => 'No autenticado'], 401);
            }

            $parsed = $this->parseCompositeId($id);
            $orden = $parsed['realId'] ? WorkOrder::withoutGlobalScopes()->find($parsed['realId']) : null;
            if (!$orden) {
                return response()->json(['error' => 'Trabajo no encontrado'], 404);
            }

            // Solo el dueño de la propiedad, sus invitados (propiedad compartida) o Root/Admin
            $duenoId = \App\Http\Controllers\MisClientesController::duenoDeOrden((int) $orden->id);
            $esDueno = ($duenoId && (int) $duenoId === (int) $user->id)
                || \App\Services\AccesoPropiedad::esInvitado($user, $orden->property_id);
            if (!$esDueno && !in_array((int) $user->role_id, [0, 1], true)) {
                return response()->json(['error' => 'Solo el dueño de la propiedad puede confirmar la llegada'], 403);
            }

            if (empty($orden->arrived_at)) {
                return response()->json(['error' => 'El técnico todavía no ha marcado su llegada'], 422);
            }

            if (empty($orden->arrival_confirmed_at)) {
                $orden->arrival_confirmed_at = now()->setTimezone('America/Merida')->format('Y-m-d H:i:s');
                $orden->save();

                // Avisar al técnico: el asignado o el de la cotización aceptada
                try {
                    $tecnicoId = $orden->tecnico_id ?: DB::table('network_quotes')
                        ->where('work_order_id', $orden->id)
                        ->where('status', 'accepted')
                        ->value('technician_id');
                    $tecnico = $tecnicoId ? User::withoutGlobalScopes()->find($tecnicoId) : null;
                    if ($tecnico) {
                        $nombre = trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) ?: ($user->name ?? 'El cliente');
                        $tecnico->notify(new \App\Notifications\LlegadaConfirmadaClienteNotification($orden, $nombre));
                    }
                } catch (\Exception $notifErr) {
                    Log::warning("No se pudo avisar al técnico de la llegada confirmada: " . $notifErr->getMessage());
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Llegada confirmada. El técnico ya puede comenzar.',
                'arrived_at' => \Carbon\Carbon::parse($orden->arrived_at)->format('Y-m-d H:i:s'),
                'arrival_confirmed_at' => \Carbon\Carbon::parse($orden->arrival_confirmed_at)->format('Y-m-d H:i:s'),
            ]);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Error al confirmar la llegada: ' . $e->getMessage()], 500);
        }
    }

    public function getRootTechniciansLiveMap()
    {
        try {
            $user = auth('sanctum')->user();
            if (!$user || !in_array((int) $user->role_id, [0, 1])) {
                return response()->json(['error' => 'Acceso denegado. Exclusivo para Usuario Root.'], 403);
            }

            // 1. Obtener técnicos de technician_locations
            $locations = DB::table('technician_locations')
                ->join('users', 'technician_locations.user_id', '=', 'users.id')
                ->select(
                    'technician_locations.id as location_id',
                    'technician_locations.user_id',
                    'technician_locations.latitude',
                    'technician_locations.longitude',
                    'technician_locations.updated_at as last_gps_update',
                    'users.first_name',
                    'users.last_name',
                    'users.email',
                    'users.phone_number',
                    'users.profile_picture'
                )
                ->get()
                ->keyBy('user_id');

            // 2. Incluir técnicos con trabajos asignados o arribo confirmado incluso si no han enviado GPS continuo
            $techsAssigned = DB::table('users')
                ->whereIn('role_id', [2, 4, 5, 7])
                ->select('id as user_id', 'first_name', 'last_name', 'email', 'phone_number', 'profile_picture')
                ->get();

            \Log::info("Techs assigned count: " . $techsAssigned->count());

            foreach ($techsAssigned as $t) {
                if (!$locations->has($t->user_id)) {
                    // Si no tiene GPS activo, buscar un trabajo activo asignado para usar las coordenadas de la propiedad
                    $activeJob = DB::table('work_orders')
                        ->join('properties', 'work_orders.property_id', '=', 'properties.id')
                        ->leftJoin('work_order_technician', 'work_orders.id', '=', 'work_order_technician.work_order_id')
                        ->where(function ($q) use ($t) {
                            $q->where('work_orders.tecnico_id', $t->user_id)
                                ->orWhere('work_order_technician.technician_id', $t->user_id);
                        })
                        ->whereNotIn('work_orders.status', ['Listo', 'Finalizado', 'Rechazado', 'Cancelado'])
                        ->select('work_orders.arrived_latitude', 'work_orders.arrived_longitude', 'work_orders.arrived_at', 'properties.coordinates')
                        ->latest('work_orders.updated_at')
                        ->first();

                    if (!$activeJob) {
                        $activeJob = DB::table('services')
                            ->join('properties', 'services.property_id', '=', 'properties.id')
                            ->leftJoin('service_technician', 'services.id', '=', 'service_technician.service_id')
                            ->where(function ($q) use ($t) {
                                $q->where('services.assigned_to', $t->user_id)
                                    ->orWhere('service_technician.technician_id', $t->user_id);
                            })
                            ->whereNotIn('services.status', ['Listo', 'Finalizado', 'Rechazado', 'Cancelado'])
                            ->select('services.arrived_latitude', 'services.arrived_longitude', 'services.arrived_at', 'properties.coordinates')
                            ->latest('services.updated_at')
                            ->first();
                    }

                    \Log::info("Tech ID {$t->user_id} activeJob: " . ($activeJob ? "FOUND" : "NOT FOUND"));

                    if ($activeJob) {
                        // Si ya llegó, usar arrived_latitude, de lo contrario intentar usar las coordenadas de la propiedad
                        $t->latitude = $activeJob->arrived_latitude ?? null;
                        $t->longitude = $activeJob->arrived_longitude ?? null;

                        // Si properties.coordinates tiene "lat,lng" pero latitud está nula, extraemos de ahí
                        if (!$t->latitude && $activeJob->coordinates) {
                            $parts = explode(',', $activeJob->coordinates);
                            if (count($parts) >= 2) {
                                $t->latitude = (float) trim($parts[0]);
                                $t->longitude = (float) trim($parts[1]);
                            }
                        }

                        $t->last_gps_update = $activeJob->arrived_at ?? null;
                        $t->location_id = null;
                        if ($t->latitude && $t->longitude) {
                            $locations->put($t->user_id, $t);
                        }
                    }
                }
            }

            $result = $locations->values()->map(function ($tech) {
                $workOrders = DB::table('work_orders')
                    ->join('properties', 'work_orders.property_id', '=', 'properties.id')
                    ->leftJoin('clients', 'properties.client_id', '=', 'clients.id')
                    ->leftJoin('work_order_technician', 'work_orders.id', '=', 'work_order_technician.work_order_id')
                    ->select(
                        'work_orders.id',
                        'work_orders.type',
                        'work_orders.zone',
                        'work_orders.description',
                        'work_orders.status',
                        'work_orders.arrival_status',
                        'work_orders.arrived_at',
                        'work_orders.arrived_latitude',
                        'work_orders.arrived_longitude',
                        'work_orders.scheduled_at as scheduled_time',
                        'properties.id as property_id',
                        'properties.property_name',
                        'properties.address',
                        'properties.coordinates as property_coordinates',
                        'clients.name as client_name',
                        'clients.phone as client_phone'
                    )
                    ->where(function ($q) use ($tech) {
                        $q->where('work_orders.tecnico_id', $tech->user_id)
                            ->orWhere('work_order_technician.technician_id', $tech->user_id);
                    })
                    ->whereNotIn('work_orders.status', ['Listo', 'Finalizado', 'Rechazado', 'Cancelado'])
                    ->get()
                    ->map(function ($wo) {
                        $wo->composite_id = "work_order-{$wo->id}";
                        $wo->tipo_registro = 'work_order';
                        $wo->title = ($wo->type ?? 'Trabajo') . ' - ' . ($wo->zone ?? 'General');

                        $wo->property_latitude = null;
                        $wo->property_longitude = null;
                        if (!empty($wo->property_coordinates)) {
                            $parts = explode(',', $wo->property_coordinates);
                            if (count($parts) >= 2) {
                                $wo->property_latitude = (float) trim($parts[0]);
                                $wo->property_longitude = (float) trim($parts[1]);
                            }
                        }
                        return $wo;
                    });

                $servicios = DB::table('services')
                    ->join('properties', 'services.property_id', '=', 'properties.id')
                    ->leftJoin('clients', 'properties.client_id', '=', 'clients.id')
                    ->leftJoin('service_technician', 'services.id', '=', 'service_technician.service_id')
                    ->select(
                        'services.id',
                        'services.title',
                        'services.description',
                        'services.status',
                        'services.arrival_status',
                        'services.arrived_at',
                        'services.arrived_latitude',
                        'services.arrived_longitude',
                        'services.scheduled_start as scheduled_time',
                        'properties.id as property_id',
                        'properties.property_name',
                        'properties.address',
                        'properties.coordinates as property_coordinates',
                        'clients.name as client_name',
                        'clients.phone as client_phone'
                    )
                    ->where(function ($q) use ($tech) {
                        $q->where('services.assigned_to', $tech->user_id)
                            ->orWhere('service_technician.technician_id', $tech->user_id);
                    })
                    ->whereNotIn('services.status', ['Listo', 'Finalizado', 'Rechazado', 'Cancelado'])
                    ->get()
                    ->map(function ($s) {
                        $s->composite_id = "servicio-{$s->id}";
                        $s->tipo_registro = 'servicio';

                        $s->property_latitude = null;
                        $s->property_longitude = null;
                        if (!empty($s->property_coordinates)) {
                            $parts = explode(',', $s->property_coordinates);
                            if (count($parts) >= 2) {
                                $s->property_latitude = (float) trim($parts[0]);
                                $s->property_longitude = (float) trim($parts[1]);
                            }
                        }
                        return $s;
                    });

                $tech->assigned_jobs = $workOrders->concat($servicios)->values();
                return $tech;
            });

            return response()->json([
                'success' => true,
                'data' => $result
            ], 200);

        } catch (\Exception $e) {
            Log::error("Error en getRootTechniciansLiveMap: " . $e->getMessage());
            return response()->json(['error' => 'Error al obtener mapa de técnicos: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Técnico solicita 2da visita para un trabajo no concluido.
     */
    public function solicitarSegundaVisita(Request $request, $id)
    {
        try {
            $parsed = $this->parseCompositeId($id);
            $realId = $parsed['realId'];
            $isWorkOrder = $parsed['isWorkOrder'];

            $request->validate([
                'fecha_propuesta' => 'required|string',
                'motivo' => 'nullable|string'
            ]);

            $model = null;
            if ($isWorkOrder) {
                $model = WorkOrder::withoutGlobalScopes()->find($realId) ?? Service::withoutGlobalScopes()->find($realId);
            } else {
                $model = Service::withoutGlobalScopes()->find($realId) ?? WorkOrder::withoutGlobalScopes()->find($realId);
            }

            if (!$model) {
                return response()->json(['success' => false, 'message' => 'Trabajo no encontrado'], 404);
            }

            $user = $request->user();
            $techName = $user ? trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) : 'Técnico';
            if (empty($techName))
                $techName = $user->name ?? 'Técnico';

            $nota = "\n[SOLICITUD 2DA VISITA]: Técnico {$techName} propone la fecha: {$request->fecha_propuesta}. Motivo: " . ($request->motivo ?? 'Sin motivo especificado.');

            $model->status = 'Segunda Visita Solicitada';

            // Si la descripción fue contaminada con anteriores notas repetidas de prueba, la limpiamos primero
            $cleanedDesc = $model->description ?? '';
            if ($cleanedDesc) {
                $cleanedDesc = preg_replace('/\n?\[(SOLICITUD 2DA VISITA|RESPUESTA CLIENTE 2DA VISITA|PROGRAMACIÓN DIRECTA 2DA VISITA POR ADMIN)\].*/s', '', $cleanedDesc);
                $cleanedDesc = trim($cleanedDesc);
            }
            // Adjuntamos la nota fresca para que el frontend pueda extraer la fecha y motivo
            $model->description = $cleanedDesc . $nota;

            // Las propiedades ahora existen en la base de datos gracias a la migración
            $model->second_visit_proposed_date = $request->fecha_propuesta;
            $model->second_visit_reason = $request->motivo;

            $model->save();

            // Cargar cliente del inmueble si existe
            $property = null;
            if (method_exists($model, 'property') && $model->property) {
                $property = $model->property;
            } else if (isset($model->property_id)) {
                $property = \App\Models\Property::withoutGlobalScopes()->find($model->property_id);
            }

            // 1. Notificar a Admins / Root
            $admins = User::withoutGlobalScopes()->whereIn('role_id', [0, 1])->get();
            if ($admins->count() > 0) {
                Notification::send($admins, new \App\Notifications\SecondVisitRequested($model, $request->fecha_propuesta, $request->motivo, $techName));
            }

            // 2. Notificar al cliente dueño de la propiedad (su usuario, por user_id o por correo) y a sus invitados.
            // Antes también se avisaba a TODOS los clientes (rol 3) y se usaba el id del cliente como id de usuario.
            $clientUsers = collect();
            foreach (array_filter([$property->client_id ?? null, $model->client_id ?? null]) as $clienteId) {
                $clientObj = \App\Models\Client::withoutGlobalScopes()->find($clienteId);
                if (!$clientObj) continue;
                $u = $clientObj->user_id ? User::withoutGlobalScopes()->find($clientObj->user_id) : null;
                if (!$u && !empty($clientObj->email)) {
                    $u = User::withoutGlobalScopes()->where('email', $clientObj->email)->first();
                }
                if ($u) $clientUsers->push($u);
            }

            // Invitados de la propiedad compartida
            if ($property) {
                $clientUsers = $clientUsers->merge(\App\Services\AccesoPropiedad::conInvitados(null, $property->id));
            }

            $clientUsers = $clientUsers->unique('id');
            if ($clientUsers->count() > 0) {
                Notification::send($clientUsers, new \App\Notifications\SecondVisitRequested($model, $request->fecha_propuesta, $request->motivo, $techName));
            }

            return response()->json([
                'success' => true,
                'message' => 'Solicitud de 2da visita registrada correctamente.',
                'data' => $model
            ], 200);

        } catch (\Exception $e) {
            Log::error("Error en solicitarSegundaVisita: " . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Error al solicitar 2da visita: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Cliente responde a la solicitud de 2da visita (Aceptar o Reprogramar).
     */
    public function responderSegundaVisita(Request $request, $id)
    {
        try {
            $parsed = $this->parseCompositeId($id);
            $realId = $parsed['realId'];
            $isWorkOrder = $parsed['isWorkOrder'];

            $request->validate([
                'accion' => 'required|in:aceptar,reprogramar',
                'fecha_confirmada' => 'required|string'
            ]);

            $model = null;
            if ($isWorkOrder) {
                $model = WorkOrder::withoutGlobalScopes()->find($realId) ?? Service::withoutGlobalScopes()->find($realId);
            } else {
                $model = Service::withoutGlobalScopes()->find($realId) ?? WorkOrder::withoutGlobalScopes()->find($realId);
            }

            if (!$model) {
                return response()->json(['success' => false, 'message' => 'Trabajo no encontrado'], 404);
            }

            $isAceptar = ($request->accion === 'aceptar');

            if ($isAceptar) {
                $model->status = 'Segunda Visita Programada';
                try {
                    if (isset($model->scheduled_at)) {
                        $model->scheduled_at = $request->fecha_confirmada;
                    }
                    if (isset($model->scheduled_start)) {
                        $model->scheduled_start = $request->fecha_confirmada;
                    }
                } catch (\Exception $e) {
                }
                $nota = "\n[RESPUESTA 2DA VISITA]: Cita ACEPTADA para la fecha: " . $request->fecha_confirmada;
            } else {
                // Si propone una nueva fecha (reprogramar), se mantiene como Solicitada / Reprogramada
                $model->status = 'Segunda Visita Solicitada';
                $model->second_visit_proposed_date = $request->fecha_confirmada;
                $nota = "\n[ALERTA DE REPROGRAMACIÓN 2DA VISITA]: Nueva fecha propuesta: " . $request->fecha_confirmada;
            }

            $model->description = ($model->description ?? '') . $nota;
            $model->save();

            // Notificar a Root y Administradores (rol 0 y 1)
            $admins = User::withoutGlobalScopes()->whereIn('role_id', [0, 1])->get();
            if ($admins->count() > 0) {
                Notification::send($admins, new \App\Notifications\SecondVisitAgreed($model, $request->fecha_confirmada, $request->accion));
            }

            // Notificar al Técnico Asignado (revisando asignaciones de WorkOrder y Service)
            $techId = $model->tecnico_id ?? $model->assigned_to ?? $model->technician_id ?? null;
            if ($techId) {
                $techUser = User::withoutGlobalScopes()->find($techId);
                if ($techUser) {
                    Notification::send($techUser, new \App\Notifications\SecondVisitAgreed($model, $request->fecha_confirmada, $request->accion));
                }
            }

            // Notificar al Cliente si fue aceptada/reprogramada por técnico o admin
            // Dueño de la propiedad (usuario de su cliente) e invitados. Antes se buscaba properties.user_id,
            // que no existe, y el dueño nunca recibía el aviso.
            if (isset($model->property_id) && $model->property_id) {
                $destinatarios = \App\Services\AccesoPropiedad::duenoEInvitados($model->property_id, (int) $request->user()?->id);
                if ($destinatarios->isNotEmpty()) {
                    Notification::send($destinatarios, new \App\Notifications\SecondVisitAgreed($model, $request->fecha_confirmada, $request->accion));
                }
            }

            return response()->json([
                'success' => true,
                'message' => $isAceptar ? 'Segunda visita programada con éxito.' : 'Nueva fecha propuesta registrada.',
                'data' => $model
            ], 200);

        } catch (\Exception $e) {
            Log::error("Error en responderSegundaVisita: " . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Error al procesar respuesta: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Root / Admin programa directamente una 2da visita (a solicitud del cliente).
     */
    public function adminProgramarSegundaVisita(Request $request, $id)
    {
        try {
            $parsed = $this->parseCompositeId($id);
            $realId = $parsed['realId'];
            $isWorkOrder = $parsed['isWorkOrder'];

            $request->validate([
                'fecha_programada' => 'required|string',
                'tecnico_id' => 'nullable|integer',
                'observaciones' => 'nullable|string'
            ]);

            $model = null;
            if ($isWorkOrder) {
                $model = WorkOrder::withoutGlobalScopes()->find($realId) ?? Service::withoutGlobalScopes()->find($realId);
            } else {
                $model = Service::withoutGlobalScopes()->find($realId) ?? WorkOrder::withoutGlobalScopes()->find($realId);
            }

            if (!$model) {
                return response()->json(['success' => false, 'message' => 'Trabajo no encontrado'], 404);
            }

            if (!empty($request->tecnico_id)) {
                $model->assigned_to = $request->tecnico_id;
            }

            $nota = "\n[PROGRAMACIÓN DIRECTA 2DA VISITA POR ADMIN]: Fecha: " . $request->fecha_programada . ($request->observaciones ? ". Observaciones: " . $request->observaciones : '');

            $model->status = 'Segunda Visita Programada';
            try {
                if (isset($model->scheduled_at)) {
                    $model->scheduled_at = $request->fecha_programada;
                }
            } catch (\Exception $e) {
            }
            $model->description = ($model->description ?? '') . $nota;
            $model->save();

            // Notificar a Cliente y al Técnico
            $property = null;
            if (method_exists($model, 'property') && $model->property) {
                $property = $model->property;
            } else if (isset($model->property_id)) {
                $property = \App\Models\Property::withoutGlobalScopes()->find($model->property_id);
            }

            // Dueño de la propiedad (usuario de su cliente) e invitados. Antes se usaba el id del cliente
            // como si fuera id de usuario, y el aviso podía llegarle a otra persona.
            if ($property) {
                $destinatarios = \App\Services\AccesoPropiedad::duenoEInvitados($property->id);
                if ($destinatarios->isNotEmpty()) {
                    Notification::send($destinatarios, new \App\Notifications\SecondVisitAdminScheduled($model, $request->fecha_programada, $request->observaciones));
                }
            }

            if (!empty($model->assigned_to)) {
                $techUser = User::withoutGlobalScopes()->find($model->assigned_to);
                if ($techUser) {
                    Notification::send($techUser, new \App\Notifications\SecondVisitAdminScheduled($model, $request->fecha_programada, $request->observaciones));
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Segunda visita programada directamente por el Administrador.',
                'data' => $model
            ], 200);

        } catch (\Exception $e) {
            Log::error("Error en adminProgramarSegundaVisita: " . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Error al programar 2da visita por Admin: ' . $e->getMessage()], 500);
        }
    }
}
