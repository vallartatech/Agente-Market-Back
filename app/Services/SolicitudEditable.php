<?php

namespace App\Services;

use App\Models\WorkOrder;
use Illuminate\Support\Facades\DB;

/**
 * Solicitud del cliente que todavía se puede editar o borrar: nadie la ha tomado.
 * En cuanto el cliente acepta una cotización (o hay técnico, visita, cotización formal o reporte),
 * la información queda fija porque ya hay un trabajo en curso.
 */
class SolicitudEditable
{
    // Etiqueta del equipo dentro de la descripción (la agregan los formularios de solicitud)
    private const ETIQUETA_EQUIPO = '[EQUIPO AFECTADO]:';

    /** Ids (de entre $ids) que ya tienen algo que las bloquea. */
    public static function bloqueadas(array $ids): array
    {
        if (!$ids) return [];

        $bloqueadas = DB::table('network_quotes')->whereIn('work_order_id', $ids)
            ->where('status', 'accepted')->pluck('work_order_id')
            ->merge(DB::table('quotes')->whereIn('work_order_id', $ids)->pluck('work_order_id'))
            ->merge(DB::table('work_reports')->whereIn('work_order_id', $ids)->pluck('work_order_id'))
            ->merge(DB::table('work_order_technician')->whereIn('work_order_id', $ids)->pluck('work_order_id'));

        return $bloqueadas->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /** Lo que se ve en la propia orden (sin consultas). */
    public static function ordenLibre($orden): bool
    {
        return $orden->status === 'Por Hacer'
            && empty($orden->tecnico_id)
            && empty($orden->arrived_at)
            && empty($orden->scheduled_at);
    }

    public static function editable(WorkOrder $orden): bool
    {
        return self::ordenLibre($orden) && !in_array((int) $orden->id, self::bloqueadas([(int) $orden->id]), true);
    }

    /**
     * Parte la descripción guardada en [prefijo de lote, texto del cliente, etiquetas].
     * Ej.: "[LOTE-AB12] (1/2)\nNo enfría\n\n[EQUIPO AFECTADO]: Minisplit\n\n[URGENCIA]: ..."
     */
    public static function partir(?string $descripcion): array
    {
        $d = str_replace("\r\n", "\n", (string) $descripcion);

        $prefijo = '';
        if (preg_match('/^\[LOTE-[A-Z0-9]+\]\s*(\(\d+\/\d+\))?[ \t]*\n?/i', $d, $m)) {
            $prefijo = $m[0];
            $d = substr($d, strlen($m[0]));
        }

        $etiquetas = [];
        if (preg_match('/\n\n\[[A-ZÁÉÍÓÚÑ \/]+\]:/u', $d, $m, PREG_OFFSET_CAPTURE)) {
            $etiquetas = array_values(array_filter(explode("\n\n", substr($d, $m[0][1] + 2)), fn ($e) => trim($e) !== ''));
            $d = substr($d, 0, $m[0][1]);
        }

        return [$prefijo, trim($d), $etiquetas];
    }

    /** Texto que escribió el cliente, sin lote ni etiquetas. */
    public static function textoCliente(?string $descripcion): string
    {
        return self::partir($descripcion)[1];
    }

    /** Vuelve a armar la descripción con el texto y el equipo nuevos; conserva lote y demás etiquetas. */
    public static function rearmar(?string $original, string $texto, ?string $equipo): string
    {
        [$prefijo, , $etiquetas] = self::partir($original);

        $etiquetas = array_values(array_filter($etiquetas, fn ($e) => !str_starts_with(trim($e), self::ETIQUETA_EQUIPO)));
        $equipo = trim((string) $equipo);
        if ($equipo !== '' && !in_array(mb_strtolower($equipo), ['otro', 'ninguno'], true)) {
            array_unshift($etiquetas, self::ETIQUETA_EQUIPO . ' ' . $equipo);
        }

        return $prefijo . implode("\n\n", array_merge([trim($texto)], $etiquetas));
    }
}
