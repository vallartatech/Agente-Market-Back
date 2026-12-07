<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Specialty;
use App\Models\User;

class SpecialtyController extends Controller
{
    /**
     * Obtener todas las especialidades disponibles
     */
    public function index()
    {
        $specialties = Specialty::orderBy('name')->get();
        return response()->json($specialties, 200);
    }

    /**
     * Crear una nueva especialidad
     */
    public function store(Request $request)
    {
        // El catálogo es fijo: los técnicos sugieren (SugerenciaEspecialidadController) y Root/Admin aprueban
        if (!SugerenciaEspecialidadController::esRevisor($request->user())) {
            return response()->json(['success' => false, 'message' => 'Solo Root y Admin agregan habilidades al catálogo. Puedes sugerirla desde tu perfil.'], 403);
        }

        $request->validate([
            'name' => 'required|string|max:191|unique:specialties',
            'icon' => 'nullable|string|max:50',
            'category' => 'nullable|string|max:191'
        ]);

        $spec = Specialty::create([
            'name' => trim($request->name),
            'icon' => $request->icon ?? '🔧',
            'category' => $request->category ?? 'General'
        ]);

        return response()->json(['success' => true, 'specialty' => $spec], 201);
    }

    /**
     * Actualizar las especialidades de un técnico
     */
    public function syncUserSpecialties(Request $request, $userId)
    {
        $realId = str_replace('u_', '', $userId);
        $user = User::find($realId);

        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Usuario no encontrado'], 404);
        }

        // Solo el propio técnico, Root, o un cliente/contratista de la misma empresa
        $actor = $request->user();
        $mismoTenant = !empty($actor?->tenant_id) && (int) $actor->tenant_id === (int) $user->tenant_id
            && in_array((int) $actor->role_id, [4, 7], true);
        $esAdmin = $actor && (int) $actor->role_id === 0;
        if (!$actor || ((int) $actor->id !== (int) $user->id && !$esAdmin && !$mismoTenant)) {
            return response()->json(['success' => false, 'message' => 'No tienes permiso para cambiar las especialidades de este usuario.'], 403);
        }

        // Nombres nuevos: solo Root/Admin los agregan al catálogo; de los demás quedan como sugerencia
        $specialtyIds = SugerenciaEspecialidadController::idsDesdeEntrada((array) $request->input('specialties', []), $user, $actor);

        $user->specialties()->sync($specialtyIds);

        return response()->json([
            'success' => true,
            'message' => 'Especialidades actualizadas correctamente.',
            'specialties' => $user->specialties
        ], 200);
    }

    /**
     * Obtener las especialidades actuales de un usuario
     */
    public function getUserSpecialties($userId)
    {
        $realId = str_replace('u_', '', $userId);
        $user = User::find($realId);

        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Usuario no encontrado'], 404);
        }

        return response()->json([
            'success' => true,
            'specialties' => $user->specialties
        ], 200);
    }
}
