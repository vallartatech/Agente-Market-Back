<?php

namespace App\Http\Controllers;

use App\Models\WorkOrder;
use App\Services\SolicitudEditable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * El cliente edita o borra su solicitud mientras nadie la ha tomado.
 * Con una cotización aceptada (trabajo en curso) ya no se puede: responde 409.
 */
class SolicitudClienteController extends Controller
{
    private const TIPOS = ['Mantenimiento', 'Problema', 'Instalacion', 'Inspeccion'];
    private const BLOQUEADA = 'Esta solicitud ya tiene un trabajo en curso, así que ya no se puede editar ni borrar.';

    // PUT /work-orders/{id}/solicitud { type, zone, equipment, description }
    public function actualizar(Request $request, $id)
    {
        $datos = $request->validate([
            'type' => 'required|string|in:' . implode(',', self::TIPOS),
            'zone' => 'required|string|max:150',
            'equipment' => 'nullable|string|max:150',
            'description' => 'required|string|max:5000',
        ], [
            'type.in' => 'Elige un tipo de servicio válido.',
            'description.required' => 'Describe el problema.',
        ]);

        [$orden, $error] = $this->solicitudDelCliente($request, $id);
        if ($error) return $error;

        $orden->update([
            'type' => $datos['type'],
            'zone' => trim($datos['zone']),
            'equipment' => trim((string) ($datos['equipment'] ?? '')) ?: null,
            'description' => SolicitudEditable::rearmar($orden->description, $datos['description'], $datos['equipment'] ?? null),
        ]);

        return response()->json(['success' => true, 'message' => 'Solicitud actualizada.']);
    }

    // DELETE /work-orders/{id}/solicitud
    public function borrar(Request $request, $id)
    {
        [$orden, $error] = $this->solicitudDelCliente($request, $id);
        if ($error) return $error;

        DB::transaction(function () use ($orden) {
            DB::table('network_quotes')->where('work_order_id', $orden->id)->delete();
            $orden->delete();
        });

        return response()->json(['success' => true, 'message' => 'Solicitud eliminada.']);
    }

    /** [orden, null] si es del usuario y sigue libre; [null, respuesta de error] si no. */
    private function solicitudDelCliente(Request $request, $id): array
    {
        $orden = WorkOrder::withoutGlobalScopes()->find($id);
        if (!$orden) {
            return [null, response()->json(['success' => false, 'message' => 'No se encontró la solicitud.'], 404)];
        }
        if (!AjusteCotizacionController::puedeResponderPorDueno($request->user(), $orden)) {
            return [null, response()->json(['success' => false, 'message' => 'Solo el dueño de la solicitud puede cambiarla.'], 403)];
        }
        if (!SolicitudEditable::editable($orden)) {
            return [null, response()->json(['success' => false, 'message' => self::BLOQUEADA], 409)];
        }
        return [$orden, null];
    }
}
