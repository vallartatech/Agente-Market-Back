<?php

namespace App\Services;

use App\Http\Controllers\AjusteCotizacionController;
use App\Models\Service;
use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Quién puede trabajar (cambiar el estado, subir o borrar evidencias) y quién puede ver
 * los reportes de una orden de trabajo o de un servicio, en los dos entornos.
 *
 * Trabajar:
 *  - Root (0): todo.
 *  - Quien hace el trabajo: el técnico asignado, el titular de la cotización aceptada de la red
 *    o un técnico de su equipo (work_order_technician). En servicios: assigned_to.
 * Ver: además de lo anterior, el dueño de la orden y sus invitados, y lo que el usuario
 *  ya ve por su empresa (TenantScope, que incluye las propiedades que le compartieron).
 */
final class AccesoOrden
{
    private static function mismaEmpresa(User $user, $tenantId): bool
    {
        return $user->tenant_id !== null && $tenantId !== null && (int) $user->tenant_id === (int) $tenantId;
    }

    /**
     * Ver por ser de la misma empresa. El tenant 1 es el general (venía de Agente Solutions):
     * un usuario del Mercado con tenant 1 no ve las órdenes de los demás.
     */
    private static function veComoEmpresa(User $user, $tenantId): bool
    {
        return self::mismaEmpresa($user, $tenantId) && (int) $tenantId !== 1;
    }

    /** Técnico de la cotización aceptada de la red, o null (sin la tabla, en pruebas viejas, no hay). */
    private static function titularDeLaRed(WorkOrder $orden): ?int
    {
        $attrs = request()->attributes;
        if (!$attrs->has('acceso_orden.cotizaciones_red')) {
            $attrs->set('acceso_orden.cotizaciones_red', Schema::hasTable('network_quotes'));
        }
        if (!$attrs->get('acceso_orden.cotizaciones_red')) return null;
        $id = DB::table('network_quotes')->where('work_order_id', $orden->id)
            ->where('status', 'accepted')->value('technician_id');
        return $id ? (int) $id : null;
    }

    private static function esDeLaRed(WorkOrder $orden): bool
    {
        return !empty($orden->publish_network) || self::titularDeLaRed($orden) !== null;
    }

    /** Técnico asignado, titular de la cotización aceptada o parte del equipo que va a la casa. */
    public static function esDelTrabajo(User $user, WorkOrder $orden): bool
    {
        if ((int) $orden->tecnico_id === (int) $user->id) return true;

        if (self::titularDeLaRed($orden) === (int) $user->id) return true;

        return Schema::hasTable('work_order_technician')
            && DB::table('work_order_technician')->where('work_order_id', $orden->id)
                ->where('technician_id', $user->id)->exists();
    }

    public static function puedeTrabajarOrden(?User $user, ?WorkOrder $orden): bool
    {
        if (!$user || !$orden) return false;
        $rol = (int) $user->role_id;
        if ($rol === 0) return true;
        return self::esDelTrabajo($user, $orden);
    }

    /**
     * Entregar el trabajo (enviar el reporte al cliente: estado "Listo" / "Por Aprobar").
     * En la red solo el titular (el contratista en los trabajos de su cuadrilla) o Root;
     * los técnicos de su cuadrilla suben evidencias, pero no entregan. Fuera de la red, como trabajar.
     */
    public static function puedeEntregarOrden(?User $user, ?WorkOrder $orden): bool
    {
        if (!$user || !$orden) return false;
        $rol = (int) $user->role_id;
        if ($rol === 0) return true;
        $esTitular = Cuadrilla::titularDe($orden) === (int) $user->id;
        // Técnico de cuadrilla (8/9): solo entrega lo que es suyo, no lo de su contratista
        if (Cuadrilla::esRolMiembro($rol)) return $esTitular;
        if (!self::esDeLaRed($orden)) return self::puedeTrabajarOrden($user, $orden);
        return $esTitular;
    }

    public static function puedeVerOrden(?User $user, ?WorkOrder $orden): bool
    {
        if (!$user || !$orden) return false;
        if (self::puedeTrabajarOrden($user, $orden)) return true;
        if (AjusteCotizacionController::puedeResponderPorDueno($user, $orden)) return true;
        if (AccesoPropiedad::esInvitado($user, $orden->property_id)) return true;
        return self::veComoEmpresa($user, $orden->tenant_id);
    }

    public static function puedeTrabajarServicio(?User $user, ?Service $servicio): bool
    {
        if (!$user || !$servicio) return false;
        $rol = (int) $user->role_id;
        if ($rol === 0) return true;
        return (int) $servicio->assigned_to === (int) $user->id;
    }

    public static function puedeVerServicio(?User $user, ?Service $servicio): bool
    {
        if (!$user || !$servicio) return false;
        if (self::puedeTrabajarServicio($user, $servicio)) return true;
        if (AccesoPropiedad::esInvitado($user, $servicio->property_id)) return true;
        return self::veComoEmpresa($user, $servicio->tenant_id);
    }

    /** Por columna: 'work_order_id' o 'service_id'. */
    public static function puedeTrabajar(?User $user, string $columna, $id): bool
    {
        return $columna === 'work_order_id'
            ? self::puedeTrabajarOrden($user, $id ? WorkOrder::withoutGlobalScopes()->find($id) : null)
            : self::puedeTrabajarServicio($user, $id ? Service::withoutGlobalScopes()->find($id) : null);
    }

    public static function puedeVer(?User $user, string $columna, $id): bool
    {
        return $columna === 'work_order_id'
            ? self::puedeVerOrden($user, $id ? WorkOrder::withoutGlobalScopes()->find($id) : null)
            : self::puedeVerServicio($user, $id ? Service::withoutGlobalScopes()->find($id) : null);
    }
}
