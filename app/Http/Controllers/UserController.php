<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\User;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Notification;

class UserController extends Controller
{

    public function updateProfile(Request $request)
    {
        try {
            // ✅ CORRECCIÓN: Detectamos si llega el ID limpio ('user_id') o el viejo ('id' con prefijo)
            $idWithPrefix = $request->input('id');
            $cleanUserId = $request->input('user_id');

            $profilePicturePath = null;

            if ($request->hasFile('profile_picture')) {
                $profilePicturePath = $request->file('profile_picture')->store('profile_pictures', 'public');
            }

            // ---------------------------------------------------------
            // 1. MANEJO PARA CLIENTES (Tabla 'clients')
            // ---------------------------------------------------------
            if ($idWithPrefix && str_starts_with($idWithPrefix, 'c_')) {
                $realId = str_replace('c_', '', $idWithPrefix);
                $cliente = DB::table('clients')->where('id', $realId)->first();

                if (!$cliente) {
                    return response()->json(['success' => false, 'message' => 'Cliente no encontrado'], 404);
                }

                $emailExists = DB::table('users')->where('email', $request->input('email'))->where('id', '!=', $cliente->user_id)->exists();
                if ($emailExists) {
                    return response()->json(['success' => false, 'message' => 'Este correo electrónico ya está registrado en otra cuenta.'], 422);
                }
                
                $phone = $request->input('phone_number');
                if (!empty($phone)) {
                    $phoneExists = DB::table('users')->where('phone_number', $phone)->where('id', '!=', $cliente->user_id)->exists();
                    if ($phoneExists) {
                        return response()->json(['success' => false, 'message' => 'Este número de teléfono ya está registrado en otra cuenta.'], 422);
                    }
                }

                $fullName = trim($request->input('first_name', '') . ' ' . $request->input('last_name', ''));
                $isActiveClient = $request->has('is_active') && $request->input('is_active') !== null ? $request->input('is_active') : ($cliente->is_active ?? 1);

                $updateData = [
                    'name' => !empty($fullName) ? $fullName : $cliente->name,
                    'email' => $request->input('email', $cliente->email),
                    'phone' => $phone !== null ? $phone : $cliente->phone,
                    'is_active' => $isActiveClient,
                    'updated_at' => now(),
                ];

                if ($cliente->user_id) {
                    $userDb = DB::table('users')->where('id', $cliente->user_id)->first();
                    $isActiveUser = $request->has('is_active') && $request->input('is_active') !== null ? $request->input('is_active') : ($userDb->is_active ?? 1);
                    DB::table('users')->where('id', $cliente->user_id)->update([
                        'first_name' => $request->input('first_name', $userDb->first_name ?? ''),
                        'last_name' => $request->input('last_name', $userDb->last_name ?? ''),
                        'email' => $request->input('email', $userDb->email ?? ''),
                        'phone_number' => $phone !== null ? $phone : ($userDb->phone_number ?? ''),
                        'is_active' => $isActiveUser,
                        'updated_at' => now(),
                    ]);
                }

                if ($profilePicturePath) {
                    $updateData['profile_picture'] = $profilePicturePath;
                    if ($cliente->profile_picture && !str_starts_with($cliente->profile_picture, 'http')) {
                        Storage::disk('public')->delete($cliente->profile_picture);
                    }
                }

                DB::table('clients')->where('id', $realId)->update($updateData);

                $clienteActualizado = DB::table('clients')->where('id', $realId)->first();
                $fotoUrl = $clienteActualizado->profile_picture
                    ? (str_starts_with($clienteActualizado->profile_picture, 'http') ? $clienteActualizado->profile_picture : asset('storage/' . $clienteActualizado->profile_picture))
                    : null;

                return response()->json([
                    'success' => true,
                    'message' => 'Expediente del cliente actualizado.',
                    'new_picture_url' => $fotoUrl
                ], 200);
            }

            // ---------------------------------------------------------
            // 2. MANEJO PARA USUARIOS (Tabla 'users')
            // ---------------------------------------------------------

            // 1ro. ASIGNACIÓN DINÁMICA DEL ID
            $realId = $cleanUserId ? $cleanUserId : str_replace('u_', '', $idWithPrefix);

            $user = User::find($realId);

            if (!$user) {
                return response()->json(['success' => false, 'message' => 'Usuario no encontrado en la base de datos'], 404);
            }

            $emailExists = User::where('email', $request->input('email'))->where('id', '!=', $realId)->exists();
            if ($emailExists) {
                return response()->json(['success' => false, 'message' => 'Este correo electrónico ya está en uso por otro usuario.'], 422);
            }

            $phone = $request->input('phone_number');
            if (!empty($phone)) {
                $phoneExists = User::where('phone_number', $phone)->where('id', '!=', $realId)->exists();
                if ($phoneExists) {
                    return response()->json(['success' => false, 'message' => 'Este número de teléfono ya está registrado por otro usuario.'], 422);
                }
            }

            if ($request->has('first_name') && $request->input('first_name') !== null) {
                $user->first_name = $request->input('first_name');
            }
            if ($request->has('last_name') && $request->input('last_name') !== null) {
                $user->last_name = $request->input('last_name');
            }
            if ($request->has('email') && $request->input('email') !== null) {
                $user->email = $request->input('email');
            }
            if ($phone !== null) {
                $user->phone_number = $phone;
            }
            if ($request->has('is_active') && $request->input('is_active') !== null) {
                $user->is_active = $request->input('is_active');
            }
            if ($request->has('birth_date')) {
                $user->birth_date = $request->input('birth_date') ?: null;
            }

            if ($profilePicturePath) {
                if ($user->profile_picture && !str_starts_with($user->profile_picture, 'http')) {
                    Storage::disk('public')->delete($user->profile_picture);
                }
                $user->profile_picture = $profilePicturePath;
            }

            $user->save();
            $user->load(['tenant', 'specialties']);

            $fotoUrl = $user->profile_picture
                ? (str_starts_with($user->profile_picture, 'http') ? $user->profile_picture : asset('storage/' . $user->profile_picture))
                : null;

            return response()->json([
                'success' => true,
                'message' => 'Perfil de usuario actualizado con éxito.',
                'new_picture_url' => $fotoUrl,
                'user' => $user
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al actualizar: ' . $e->getMessage()
            ], 500);
        }
    }


    // =========================================================================
    // OTRAS FUNCIONES (Rol, Listar, Eliminar, Bloquear)
    // =========================================================================
    public function updateRole(Request $request, $id)
    {
        // Solo Root o un Admin cambian roles; el Admin, solo dentro de su empresa
        $actual = auth('sanctum')->user();
        if (!$actual || !in_array((int) $actual->role_id, [0, 1], true)) {
            return response()->json(['success' => false, 'message' => 'Solo Root o un Administrador pueden cambiar roles.'], 403);
        }
        $esRoot = (int) $actual->role_id === 0;
        $deOtraEmpresa = fn ($tenantId) => !$esRoot
            && (empty($actual->tenant_id) || (int) $tenantId !== (int) $actual->tenant_id);

        $realId = str_replace('u_', '', $id);

        // Roles asignables en Agente Market (los 1-3 son de Agente Solutions): 4 Cliente particular, 5 Gestor inmobiliario,
        // 6 Técnico independiente, 7 Contratista, 8 Técnico de cuadrilla, 9 Técnico de cuadrilla con acceso a la red
        $request->validate([
            'role_id' => 'required|numeric|in:0,4,5,6,7,8,9'
        ]);

        // SEGURIDAD: Nadie puede ser ascendido a ROOT desde la interfaz
        if ((int)$request->role_id === 0) {
            return response()->json(['success' => false, 'message' => 'Por seguridad, el rol ROOT MASTER no puede ser asignado desde aquí.'], 403);
        }

        $user = null;
        if (str_starts_with($id, 'c_')) {
            $realClientId = str_replace('c_', '', $id);
            $clientObj = DB::table('clients')->where('id', $realClientId)->first();
            if ($clientObj && $deOtraEmpresa($clientObj->tenant_id)) {
                return response()->json(['success' => false, 'message' => 'No puedes cambiar el rol de usuarios de otra empresa.'], 403);
            }
            if ($clientObj && $clientObj->user_id) {
                $user = User::withoutGlobalScopes()->find($clientObj->user_id);
            } elseif ($clientObj && $clientObj->email) {
                $user = User::withoutGlobalScopes()->where('email', $clientObj->email)->first();
            }

            // Si el cliente aún no tiene fila en la tabla users, crearla automáticamente
            if (!$user && $clientObj) {
                $nameParts = explode(' ', trim($clientObj->name ?? 'Cliente'));
                $firstName = $nameParts[0] ?? 'Cliente';
                $lastName = count($nameParts) > 1 ? implode(' ', array_slice($nameParts, 1)) : '';
                $email = $clientObj->email ?: ('cliente_' . $realClientId . '@agentesolutions.com');

                $user = User::create([
                    'first_name' => $firstName,
                    'last_name' => $lastName,
                    'email' => $email,
                    'phone_number' => $clientObj->phone ?? null,
                    'password' => bcrypt('password123'),
                    'role_id' => (int)$request->role_id,
                    'is_active' => $clientObj->is_active ?? 1,
                    'tenant_id' => $clientObj->tenant_id ?? null,
                    'profile_picture' => $clientObj->profile_picture ?? null,
                ]);

                DB::table('clients')->where('id', $realClientId)->update(['user_id' => $user->id]);
            }
        } else {
            $user = User::withoutGlobalScopes()->find($realId);
        }

        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Usuario no encontrado'], 404);
        }

        // SEGURIDAD: Nunca quitarle el rol de ROOT a un usuario Root
        if ((int)$user->role_id === 0) {
            return response()->json(['success' => false, 'message' => 'Por seguridad, la cuenta ROOT MASTER está protegida y su rol no puede ser modificado.'], 403);
        }
        if ($deOtraEmpresa($user->tenant_id)) {
            return response()->json(['success' => false, 'message' => 'No puedes cambiar el rol de usuarios de otra empresa.'], 403);
        }

        // Cuadrilla (mientras los cobros estén en pausa, Root hace estos cambios a mano):
        // - 9: un técnico de cuadrilla que pagó el acceso a la red; sigue con su contratista.
        // - 6: el técnico de cuadrilla que se vuelve independiente sale de su cuadrilla.
        $rolAnterior = (int) $user->role_id;
        $rolNuevo = (int) $request->role_id;
        $contratista = \App\Services\Cuadrilla::contratistaDe($user);
        if ($rolNuevo === \App\Services\Cuadrilla::ROL_CUADRILLA_CON_RED
            && (!\App\Services\Cuadrilla::esRolMiembro($rolAnterior) || !$contratista || \App\Services\Cuadrilla::estaSinCuadrilla($user))) {
            return response()->json(['success' => false, 'message' => 'El rol 9 es para técnicos que están en la cuadrilla de un contratista.'], 422);
        }
        if ($rolNuevo === \App\Services\Cuadrilla::ROL_INDEPENDIENTE && \App\Services\Cuadrilla::esRolMiembro($rolAnterior)) {
            $sigueEnCuadrilla = $contratista && !\App\Services\Cuadrilla::estaSinCuadrilla($user);
            if ($sigueEnCuadrilla && ($enCurso = \App\Services\Cuadrilla::trabajosEnCurso($user, $contratista->id)) > 0) {
                return response()->json(['success' => false, 'message' => "Tiene {$enCurso} trabajo(s) en curso con su contratista. Que los termine o los reasigne antes."], 422);
            }
            \App\Services\Cuadrilla::hacerIndependiente($user);
            if ($sigueEnCuadrilla) {
                \App\Services\Cuadrilla::avisar((int) $contratista->id, 'Cambio en tu cuadrilla',
                    trim("{$user->first_name} {$user->last_name}") . ' dejó tu cuadrilla: ahora trabaja como técnico independiente.', '/mi-cuadrilla', 'cuadrilla_salida', 0);
            }
            return response()->json(['success' => true, 'message' => 'Ahora es técnico independiente. Conserva su perfil y sus calificaciones.', 'user' => User::withoutGlobalScopes()->find($user->id)], 200);
        }

        // A PRUEBA DE BALAS: Asegurar que el rol exista en la tabla roles
        DB::table('roles')->insertOrIgnore(['id' => (int)$request->role_id, 'created_at' => now(), 'updated_at' => now()]);

        $user->role_id = (int)$request->role_id;

        // Si se cambia a Autónomo Empresarial (4) o Personal (5), crear/activar Tenant
        if (in_array((int)$request->role_id, [4, 5])) {
            $isPersonal     = ((int)$request->role_id === 5);
            $membershipType = $request->membership_type ?? ($isPersonal ? 'autonomo_personal' : 'autonomo_empresarial');
            
            if ($membershipType === 'autonomo_fundador') {
                $subAmount     = 659.00;
                $maxProperties = 9999;
                $maxClients    = 9999;
                $codePrefix    = 'AUT_F_';
            } elseif ($isPersonal) {
                $subAmount     = 299.00;
                $maxProperties = 3;
                $maxClients    = 0;
                $codePrefix    = 'AUT_P_';
            } else {
                $subAmount     = 935.00;
                $maxProperties = 30;
                $maxClients    = 30;
                $codePrefix    = 'AUT_E_';
            }

            $tenant = Tenant::where('owner_user_id', $user->id)->orWhere('email', $user->email)->first();
            if (!$tenant) {
                $nextId = (Tenant::max('id') ?? 0) + 1;
                $code   = $codePrefix . str_pad($nextId, 3, '0', STR_PAD_LEFT);
                $tenant = Tenant::create([
                    'name'                    => trim($user->first_name . ' ' . $user->last_name),
                    'code'                    => $code,
                    'owner_user_id'           => $user->id,
                    'phone'                   => $user->phone_number,
                    'email'                   => $user->email,
                    'status'                  => 'active',
                    'membership_type'         => $membershipType,
                    'max_properties'          => $maxProperties,
                    'max_clients'             => $maxClients,
                    'billing_cycle'           => 'trial',
                    'subscription_status'     => 'active',
                    'subscription_start'      => now(),
                    'subscription_expires_at' => now()->addMonths(6),
                    'subscription_amount'     => $subAmount,
                ]);
            } else {
                $tenant->update([
                    'status'                  => 'active',
                    'membership_type'         => $membershipType,
                    'max_properties'          => $maxProperties,
                    'max_clients'             => $maxClients,
                    'billing_cycle'           => 'trial',
                    'subscription_status'     => 'active',
                    'subscription_start'      => now(),
                    'subscription_expires_at' => now()->addMonths(6),
                    'subscription_amount'     => $subAmount,
                ]);
            }
            $user->tenant_id  = $tenant->id;
            $user->is_active  = 1;

            // Vincular automáticamente el expediente de cliente y propiedades previas al nuevo tenant
            DB::table('clients')
                ->where('user_id', $user->id)
                ->orWhere('email', $user->email)
                ->update(['tenant_id' => $tenant->id, 'user_id' => $user->id]);

            $clientIds = DB::table('clients')
                ->where('user_id', $user->id)
                ->orWhere('email', $user->email)
                ->orWhere('tenant_id', $tenant->id)
                ->pluck('id');

            if ($clientIds->isNotEmpty()) {
                DB::table('properties')
                    ->whereIn('client_id', $clientIds)
                    ->whereNull('tenant_id')
                    ->update(['tenant_id' => $tenant->id]);
            }
        } elseif (((int)$request->role_id === 2 || (int)$request->role_id === 8) && !\App\Services\Cuadrilla::esRolMiembro($rolAnterior)) {
            // Técnico: si es externo de Agente Solutions, tiene 1 año gratis, luego $99/mes
            // (un 9 que regresa a 8 conserva su suscripción)
            $tenantObj = $user->tenant_id ? Tenant::find($user->tenant_id) : null;
            $isAgenteSolutionsTech = ($user->tenant_id == 1 || ($tenantObj && ($tenantObj->code === 'AUT_01' || stripos($tenantObj->name, 'Agente Solutions') !== false)));

            if ($isAgenteSolutionsTech) {
                $user->subscription_status = 'exempt';
                $user->subscription_amount = 0.00;
            } else {
                $user->subscription_status     = 'active';
                $user->subscription_start      = now();
                $user->subscription_expires_at = now()->addYear();
                $user->subscription_amount     = 99.00;
            }
        }

        $user->save();

        if ($rolNuevo !== $rolAnterior
            && (\App\Services\RolesRed::esTecnico($rolNuevo) || \App\Services\RolesRed::esTecnico($rolAnterior))) {
            // Que vuelva a iniciar sesión para ver las opciones de su nuevo rol
            $user->tokens()->delete();
        }
        $nombre = trim("{$user->first_name} {$user->last_name}");
        if ($rolNuevo === \App\Services\Cuadrilla::ROL_CUADRILLA_CON_RED && $rolAnterior === \App\Services\Cuadrilla::ROL_CUADRILLA) {
            // El contratista no autoriza nada: solo se entera
            \App\Services\Cuadrilla::avisar((int) $contratista->id, 'Cambio en tu cuadrilla',
                "{$nombre} ya tiene acceso a la red: sigue en tu cuadrilla y además puede tomar trabajos por su cuenta.", '/mi-cuadrilla', 'cuadrilla_con_red', 0);
            \App\Services\Cuadrilla::avisar((int) $user->id, '🌐 Ya tienes acceso a la red',
                'Además de los trabajos de tu contratista, ya puedes ver el Mercado y cotizar por tu cuenta. Antes completa tus datos de cobro en tu perfil.', '/mi-perfil', 'cuadrilla_con_red', 0);
        }
        if ($rolNuevo === \App\Services\Cuadrilla::ROL_CUADRILLA && $rolAnterior === \App\Services\Cuadrilla::ROL_CUADRILLA_CON_RED) {
            \App\Services\Cuadrilla::avisar((int) $user->id, 'Tu acceso a la red terminó',
                'Sigues en tu cuadrilla y recibes los trabajos de tu contratista. Para volver a la red, renueva tu acceso.', '/mercado-trabajos', 'cuadrilla_sin_red', 0);
        }

        return response()->json([
            'success' => true,
            'message' => 'Rol actualizado correctamente.',
            'user'    => $user
        ], 200);
    }

    public function getUsuarios()
    {
        try {
            $currentUser = auth('sanctum')->user();

            $usersQuery = \App\Models\User::withoutGlobalScopes()
                ->with('specialties')
                ->select(
                    'id', 'first_name', 'last_name', 'email', 'role_id', 'is_active', 
                    'approval_status', 'profile_picture', 'phone_number', 'tenant_id',
                    'rating_stars_avg', 'rating_time_avg', 'total_reviews_count', 'valida_trabajos'
                );
            
            if ($currentUser && $currentUser->role_id === 0) {
                // ROOT: Visión global completa de todos los usuarios
            } elseif ($currentUser && $currentUser->role_id === 1) {
                // ADMIN (Rol 1): Exclusivo de su propia administración/tenant.
                // No se mezcla con ROOT ni con otros administradores/tenants ni la red pública.
                $usersQuery->where(function($q) use ($currentUser) {
                    if (!empty($currentUser->tenant_id)) {
                        $q->where('tenant_id', $currentUser->tenant_id);
                    } else {
                        $q->where('id', $currentUser->id);
                    }
                })->where('role_id', '!=', 0);
            } elseif ($currentUser && in_array($currentUser->role_id, [3, 4, 5])) {
                // CLIENTE (de la Red / Particular / Autónomo): ve técnicos propios y todos los técnicos (2, 6, 7 y 8)
                $usersQuery->where(function($q) use ($currentUser) {
                    $q->where('id', $currentUser->id)
                      ->orWhere(function($sub) use ($currentUser) {
                          if (!empty($currentUser->tenant_id)) {
                              $sub->where('tenant_id', $currentUser->tenant_id)->whereIn('role_id', \App\Services\RolesRed::TODOS_LOS_TECNICOS);
                          } else {
                              $sub->whereIn('role_id', \App\Services\RolesRed::TODOS_LOS_TECNICOS);
                          }
                      })
                      ->orWhereIn('role_id', \App\Services\RolesRed::TODOS_LOS_TECNICOS);
                })->where('role_id', '!=', 0);
            } elseif (\App\Services\Cuadrilla::esContratista($currentUser)) {
                // CONTRATISTA (Rol 7): él y su cuadrilla (incluye a quienes quitó, para su historial)
                $usersQuery->where('tenant_id', $currentUser->tenant_id)->where('role_id', '!=', 0);
            } elseif ($currentUser && !empty($currentUser->tenant_id)) {
                // Usuario con Tenant (Autónomo, Gestor, etc.):
                $usersQuery->where(function($q) use ($currentUser) {
                    $q->where('tenant_id', $currentUser->tenant_id)
                      ->orWhere('id', $currentUser->id)
                      ->orWhere('role_id', 8);
                })->where('role_id', '!=', 0);
            } elseif ($currentUser) {
                // Usuario sin tenant: se ve a sí mismo y a técnicos disponibles
                $usersQuery->where(function($q) use ($currentUser) {
                    $q->where('id', $currentUser->id)
                      ->orWhereIn('role_id', [2, 8]);
                })->where('role_id', '!=', 0);
            }

            // Cuentas eliminadas definitivamente: ya no son usuarios (la fila solo se conserva por integridad)
            $usersQuery->where('approval_status', '!=', \App\Services\CuentaEliminacion::ANONIMIZADA);

            $usuariosQuery = $usersQuery->get();

            $usuarios = $usuariosQuery->map(function ($u) use ($currentUser) {
                $fotoUrl = $u->profile_picture ? (str_starts_with($u->profile_picture, 'http') ? $u->profile_picture : asset('storage/' . $u->profile_picture)) : null;

                $myReview = null;
                $jobsCount = 0;
                if ($currentUser && \App\Services\RolesRed::esCualquierTecnico($u->role_id)) {
                    try {
                        $reviewDb = \App\Models\TechnicianReview::where('technician_id', $u->id)
                            ->where('client_id', $currentUser->id)
                            ->orderBy('created_at', 'desc')
                            ->first();
                        if ($reviewDb) {
                            $myReview = [
                                'rating_stars' => (float)$reviewDb->rating_stars,
                                'rating_time'  => (float)$reviewDb->rating_time,
                                'comment'      => $reviewDb->comment,
                                'created_at'   => $reviewDb->created_at ? $reviewDb->created_at->format('d/m/Y H:i') : null,
                            ];
                        }

                        $jobsQuery = \App\Models\WorkOrder::withoutGlobalScopes()->where('tecnico_id', $u->id);
                        if (!empty($currentUser->tenant_id)) {
                            $jobsQuery->where('tenant_id', $currentUser->tenant_id);
                        } else {
                            $jobsQuery->whereHas('property', function($pq) use ($currentUser) {
                                $pq->withoutGlobalScopes()->where('client_id', $currentUser->id);
                            });
                        }
                        $jobsCount = $jobsQuery->count();
                    } catch (\Throwable $e) {
                        \Log::warning("Error calculando jobsCount/review para tecnico {$u->id}: " . $e->getMessage());
                    }
                }

                return [
                    'id' => 'u_' . $u->id,
                    'first_name' => $u->first_name,
                    'last_name' => $u->last_name,
                    'email' => $u->email,
                    'role_id' => $u->role_id,
                    'is_active' => $u->is_active,
                    'approval_status' => $u->approval_status,
                    'profile_picture_url' => $fotoUrl,
                    'phone_number' => $u->phone_number,
                    'address' => 'No aplica',
                    'specialties' => $u->specialties ?? [],
                    'rating_stars_avg' => round((float)($u->rating_stars_avg ?? 5.0), 1),
                    'rating_time_avg' => round((float)($u->rating_time_avg ?? 5.0), 1),
                    'total_reviews_count' => (int)($u->total_reviews_count ?? 0),
                    'my_review' => $myReview,
                    'jobs_count' => $jobsCount,
                    'valida_trabajos' => (bool) ($u->valida_trabajos ?? false),
                ];
            });

            // Si es un cliente, no incluimos la tabla clients externa ya que solo le interesan sus técnicos
            if ($currentUser && in_array($currentUser->role_id, [3, 4, 5])) {
                return response()->json($usuarios->values(), 200);
            }

            // Evitar duplicados con la tabla clients para admins/root
            $userEmails = $usuariosQuery->pluck('email')->filter()->map(fn($e) => strtolower(trim($e)))->toArray();
            $userIds = $usuariosQuery->pluck('id')->toArray();

            $clientesDbQuery = DB::table('clients')
                ->select('id', 'user_id', 'name', 'email', 'phone', 'profile_picture', 'is_active', 'tenant_id')
                ->where('email', 'not like', 'eliminado-c%@eliminado.invalid');

            if ($currentUser && $currentUser->role_id === 0) {
                // ROOT ve todos los clientes
            } elseif ($currentUser && !empty($currentUser->tenant_id)) {
                $clientesDbQuery->where('tenant_id', $currentUser->tenant_id);
            } else {
                $clientesDbQuery->where('id', 0);
            }

            $clientesQuery = $clientesDbQuery->get()->filter(function ($c) use ($userEmails, $userIds) {
                if ($c->user_id && in_array($c->user_id, $userIds)) return false;
                if ($c->email && in_array(strtolower(trim($c->email)), $userEmails)) return false;
                return true;
            });

            $clientes = $clientesQuery->map(function ($c) {
                $fotoUrl = $c->profile_picture ? (str_starts_with($c->profile_picture, 'http') ? $c->profile_picture : asset('storage/' . $c->profile_picture)) : null;
                return [
                    'id' => 'c_' . $c->id,
                    'first_name' => $c->name,
                    'last_name' => '',
                    'email' => $c->email,
                    'role_id' => 3,
                    'is_active' => $c->is_active,
                    'profile_picture_url' => $fotoUrl,
                    'phone_number' => $c->phone,
                    'address' => 'No registrada',
                    'rating_stars_avg' => 5.0,
                    'rating_time_avg' => 5.0,
                    'total_reviews_count' => 0,
                    'my_review' => null,
                    'jobs_count' => 0,
                ];
            });

            $todosLosRegistros = $usuarios->concat($clientes)->values();
            return response()->json($todosLosRegistros, 200);

        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * "Eliminar definitivamente" (Admin/Root), p. ej. por una solicitud recibida por correo.
     * NUNCA borra la fila de users/clients (la cascada se llevaría propiedades, órdenes y pagos):
     * anonimiza al instante con CuentaEliminacion.
     */
    public function eliminarUsuario(Request $request, $id)
    {
        $actual = auth('sanctum')->user();
        // El contratista no borra cuentas: "Quitar" saca al técnico de su cuadrilla y conserva su historial
        if ($actual && \App\Services\Cuadrilla::esContratista($actual)) {
            return response()->json(['error' => 'Para sacar a un técnico de tu cuadrilla usa "Quitar"; así se conserva el historial de sus trabajos.'], 403);
        }
        if (!$actual || !in_array((int) $actual->role_id, [0, 1, 4, 5], true)) {
            return response()->json(['error' => 'Acceso Denegado.'], 403);
        }
        $esRoot = (int) $actual->role_id === 0;

        try {
            // Cliente sin cuenta de acceso (o con ella): se anonimiza igual
            if (str_starts_with((string) $id, 'c_')) {
                $cliente = DB::table('clients')->where('id', (int) substr($id, 2))->first();
                if (!$cliente) {
                    return response()->json(['error' => 'Cliente no encontrado'], 404);
                }
                if (!$esRoot && (int) $cliente->tenant_id !== (int) $actual->tenant_id) {
                    return response()->json(['error' => 'Acceso Denegado.'], 403);
                }
                if ($cliente->user_id) {
                    $id = 'u_' . $cliente->user_id;
                } else {
                    \App\Services\CuentaEliminacion::anonimizarCliente((int) $cliente->id);
                    return response()->json(['message' => 'Datos del cliente eliminados definitivamente.'], 200);
                }
            }

            $usuario = User::withoutGlobalScopes()->find((int) str_replace('u_', '', (string) $id));
            if (!$usuario) {
                return response()->json(['error' => 'Usuario no encontrado'], 404);
            }
            if ((int) $usuario->role_id === 0) {
                return response()->json(['error' => 'Acceso Denegado: No se puede eliminar al ROOT'], 403);
            }
            if ((int) $usuario->id === (int) $actual->id) {
                return response()->json(['error' => 'Para eliminar tu propia cuenta usa "Eliminar mi Cuenta" en tu perfil.'], 422);
            }
            if (!$esRoot && (int) $usuario->tenant_id !== (int) $actual->tenant_id) {
                return response()->json(['error' => 'Acceso Denegado.'], 403);
            }
            if ((int) $usuario->role_id === 4 && !$esRoot) {
                return response()->json(['error' => 'Acceso Denegado: Solo el ROOT puede eliminar usuarios Autónomos.'], 403);
            }
            if ($usuario->approval_status === \App\Services\CuentaEliminacion::ANONIMIZADA) {
                return response()->json(['message' => 'Esta cuenta ya estaba eliminada.'], 200);
            }

            \App\Services\CuentaEliminacion::anonimizar((int) $usuario->id);
            return response()->json(['message' => 'Cuenta eliminada definitivamente. Sus datos personales fueron borrados.'], 200);

        } catch (\Throwable $e) {
            \Log::error('[CuentaEliminacion] falló la eliminación inmediata', ['id' => (string) $id, 'error' => class_basename($e)]);
            return response()->json(['error' => 'No se pudo eliminar la cuenta. Intenta de nuevo o contacta a soporte.'], 500);
        }
    }

    /** Soporte reactiva una cuenta en eliminación pendiente (dentro de los 30 días). */
    public function cancelarEliminacion($id)
    {
        $actual = auth('sanctum')->user();
        if (!$actual || !in_array((int) $actual->role_id, [0, 1], true)) {
            return response()->json(['error' => 'Acceso Denegado.'], 403);
        }

        $usuario = User::withoutGlobalScopes()->find((int) str_replace('u_', '', (string) $id));
        if (!$usuario) {
            return response()->json(['error' => 'Usuario no encontrado'], 404);
        }
        if ((int) $actual->role_id !== 0 && (int) $usuario->tenant_id !== (int) $actual->tenant_id) {
            return response()->json(['error' => 'Acceso Denegado.'], 403);
        }

        if (!\App\Services\CuentaEliminacion::cancelar($usuario)) {
            return response()->json(['error' => 'Esta cuenta no tiene una eliminación pendiente (o ya fue eliminada definitivamente).'], 422);
        }
        return response()->json(['message' => 'Eliminación cancelada. La cuenta vuelve a estar activa.'], 200);
    }

    /** "Eliminar mi Cuenta": eliminación pendiente 30 días, sin acceso; luego se anonimiza. */
    public function deleteMyAccount(Request $request)
    {
        try {
            $user = auth('sanctum')->user();
            if (!$user) {
                return response()->json(['error' => 'Usuario no autenticado'], 401);
            }

            if ((int)$user->role_id === 0) {
                return response()->json(['error' => 'Acceso Denegado: El administrador ROOT no puede auto-eliminar su cuenta.'], 403);
            }

            \App\Services\CuentaEliminacion::solicitar($user);

            return response()->json([
                'message' => \App\Services\CuentaEliminacion::MENSAJE_PENDIENTE,
                'status' => \App\Services\CuentaEliminacion::PENDIENTE,
                'dias' => \App\Services\CuentaEliminacion::DIAS_GRACIA,
            ], 200);

        } catch (\Throwable $e) {
            \Log::error('[CuentaEliminacion] falló la solicitud', ['error' => class_basename($e)]);
            return response()->json(['error' => 'No se pudo procesar la eliminación. Por favor contacta a soporte.'], 500);
        }
    }

    public function toggleBloqueo($id)
    {
        // Bloquean Root, Admin y los dueños de empresa de la red, cada uno dentro de su empresa;
        // el contratista, solo a los técnicos de su cuadrilla
        $actual = auth('sanctum')->user();
        if (!$actual || !in_array((int) $actual->role_id, [0, 1, 4, 5, 7], true)) {
            return response()->json(['error' => 'Acceso Denegado.'], 403);
        }
        $esRoot = (int) $actual->role_id === 0;
        $esContratista = \App\Services\Cuadrilla::esContratista($actual);
        $deOtraEmpresa = fn ($tenantId) => !$esRoot
            && (empty($actual->tenant_id) || (int) $tenantId !== (int) $actual->tenant_id);

        try {
            if (str_starts_with($id, 'c_')) {
                $realId = str_replace('c_', '', $id);
                $cliente = DB::table('clients')->where('id', $realId)->first();

                if (!$cliente) {
                    return response()->json(['error' => 'Cliente no encontrado'], 404);
                }
                if ($esContratista || $deOtraEmpresa($cliente->tenant_id)) {
                    return response()->json(['error' => 'Acceso Denegado.'], 403);
                }

                $nuevoEstado = $cliente->is_active ? 0 : 1;
                DB::table('clients')->where('id', $realId)->update(['is_active' => $nuevoEstado]);

                $mensaje = $nuevoEstado ? 'Cliente desbloqueado con éxito' : 'Cliente bloqueado con éxito';
                return response()->json(['message' => $mensaje, 'is_active' => $nuevoEstado], 200);
            }

            $realId = str_replace('u_', '', $id);
            $usuario = \App\Models\User::withoutGlobalScopes()->find($realId);

            if (!$usuario) {
                return response()->json(['error' => 'Usuario no encontrado'], 404);
            }

            if ((int) $usuario->role_id === 0) {
                return response()->json(['error' => 'Acceso Denegado.'], 403);
            }
            if ((int) $usuario->id === (int) $actual->id) {
                return response()->json(['error' => 'No puedes bloquear tu propia cuenta.'], 422);
            }
            if ($deOtraEmpresa($usuario->tenant_id)
                || ($esContratista && !\App\Services\Cuadrilla::esDeSuCuadrilla($actual, $usuario))) {
                return response()->json(['error' => 'Acceso Denegado.'], 403);
            }
            // Fuera de la cuadrilla se vuelve a activar uniéndose a otra, no desbloqueando
            if ($usuario->approval_status === \App\Services\Cuadrilla::SIN_CUADRILLA && !$esRoot) {
                return response()->json(['error' => 'Este técnico ya no está en tu cuadrilla.'], 422);
            }
            if (!$usuario->is_active && $esContratista && \App\Services\Cuadrilla::estaLlena($actual->tenant_id)) {
                return response()->json(['error' => \App\Services\Cuadrilla::mensajeLlena($actual->tenant_id)], 422);
            }

            $usuario->is_active = !$usuario->is_active;
            $usuario->save();

            $mensaje = $usuario->is_active ? 'Usuario desbloqueado con éxito' : 'Usuario bloqueado con éxito';
            return response()->json(['message' => $mensaje, 'is_active' => $usuario->is_active], 200);

        } catch (\Exception $e) {
            return response()->json(['error' => 'Error al cambiar estado: ' . $e->getMessage()], 500);
        }
    }

    public function getTecnicos(Request $request)
    {
        $currentUser = auth('sanctum')->user();
        // ?con_admins=1 → también los admins (rol 1), para asignar trabajos a cualquiera del equipo
        $roles = $request->boolean('con_admins') ? [1, 2, 8] : [2, 8];
        $query = User::withoutGlobalScopes()->with('specialties')->whereIn('role_id', $roles);
        
        if ($currentUser && $currentUser->role_id === 0) {
            // ROOT ve todos los técnicos
        } elseif ($currentUser && !empty($currentUser->tenant_id)) {
            $query->where('tenant_id', $currentUser->tenant_id);
        }

        $tecnicos = $query->get(['id', 'first_name', 'last_name', 'profile_picture', 'role_id', 'tenant_id', 'is_active', 'approval_status']);
        
        $formatted = $tecnicos->map(function ($u) {
            $fotoUrl = $u->profile_picture ? (str_starts_with($u->profile_picture, 'http') ? $u->profile_picture : asset('storage/' . $u->profile_picture)) : null;
            return [
                'id' => $u->id,
                'first_name' => $u->first_name,
                'last_name' => $u->last_name,
                'profile_picture_url' => $fotoUrl,
                'role_id' => $u->role_id,
                'specialties' => $u->specialties ?? [],
                'tenant_id' => $u->tenant_id,
                'is_active' => $u->is_active,
                'approval_status' => $u->approval_status
            ];
        });

        return response()->json($formatted);
    }
}