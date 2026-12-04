<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\User;
use App\Models\Tenant;
use App\Models\Specialty;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    // Agente Market: Root y los roles 4-9. Los roles 1-3 son de Agente Solutions (app interna).
    /** Roles que Root puede dar de alta desde el panel (el 9 no: es un 8 que pagó el acceso a la red). */
    private const ROLES_ALTA_ROOT = [4, 5, 6, 7, 8];
    /** Roles que cualquiera puede elegir al registrarse solo (nunca ROOT). */
    private const ROLES_AUTO_REGISTRO = [4, 5, 6, 7, 8];
    /** Roles que pueden dar de alta usuarios desde el panel: Root y el contratista (su cuadrilla). */
    private const ROLES_QUE_DAN_ALTA = [0, 7];

    /**
     * Alta de usuarios desde el panel (sin captcha): requiere sesión y un rol de administración.
     * Reemplaza al antiguo token fijo "from_admin_bypass" que mandaba el frontend.
     */
    public function registroPorAdmin(Request $request)
    {
        $admin = $request->user();
        if (!$admin || !in_array((int) $admin->role_id, self::ROLES_QUE_DAN_ALTA, true)) {
            return response()->json(['message' => 'No tienes permiso para dar de alta usuarios.'], 403);
        }
        $esContratista = (int) $admin->role_id === \App\Services\Cuadrilla::ROL_CONTRATISTA;
        $permitidos = $esContratista ? [\App\Services\Cuadrilla::ROL_CUADRILLA] : self::ROLES_ALTA_ROOT;
        if (!in_array((int) $request->input('role_id'), $permitidos, true)) {
            return response()->json([
                'message' => $esContratista ? 'Solo puedes agregar técnicos a tu cuadrilla.' : 'No puedes crear usuarios con ese rol.',
            ], 403);
        }

        // El contratista agrega técnicos a su propia cuadrilla, mientras tenga cupo
        if ($esContratista) {
            if (empty($admin->tenant_id)) {
                return response()->json(['message' => 'Tu cuenta de contratista no tiene una empresa ligada. Contacta a soporte.'], 422);
            }
            if (\App\Services\Cuadrilla::estaLlena($admin->tenant_id)) {
                return response()->json(['message' => \App\Services\Cuadrilla::mensajeLlena($admin->tenant_id)], 422);
            }
        }

        // Un admin de empresa solo da de alta dentro de su propia empresa
        if ((int) $admin->role_id !== 0) {
            $request->merge(['tenant_id' => $admin->tenant_id, 'company_code' => null]);
        }

        $request->attributes->set('alta_por_admin', true);
        return $this->registro($request);
    }

    public function registro(Request $request)
    {
        // Alta desde el panel: solo llega aquí por registroPorAdmin (con sesión y rol verificados)
        $porAdmin = $request->attributes->get('alta_por_admin') === true;
        // Fuera de producción (local/testing) no se valida el reCAPTCHA
        $sinCaptchaLocal = app()->environment(['local', 'testing']);
        // Registro con Google o Apple: el token sustituye a la contraseña y al reCAPTCHA
        $conSocial = !$porAdmin && $request->filled('social_proveedor');

        // 1. Actualizamos la validación para requerir first_name y last_name
        $request->validate([
            'social_proveedor' => 'nullable|in:google,apple',
            'social_token' => 'required_with:social_proveedor|nullable|string|max:4096',
            // Quien se registra solo debe aceptar el aviso de privacidad; las altas desde el panel no
            'acepta_privacidad' => $porAdmin ? 'nullable' : 'accepted',
            'role_id' => $porAdmin ? 'required|integer' : ['required', 'integer', \Illuminate\Validation\Rule::in(self::ROLES_AUTO_REGISTRO)],
            'first_name' => 'required|string|max:191',
            'last_name' => 'required|string|max:191',
            'email' => 'required|string|email|max:191|unique:users',
            'password' => $conSocial ? 'nullable|string|min:6' : 'required|string|min:6',
            'phone_number' => 'nullable|string|max:20|unique:users,phone_number',
            'company_code' => 'nullable|string',
            'tenant_id' => 'nullable|integer',
            'company_name' => 'nullable|string|max:191',
            'captcha_token' => ($porAdmin || $sinCaptchaLocal || $conSocial) ? 'nullable|string' : 'required|string'
        ], [
            'role_id.in' => 'Tipo de cuenta no válido.',
            'email.unique' => 'Este correo electrónico ya está registrado en otra cuenta.',
            'phone_number.unique' => 'Este número de teléfono ya está registrado en otra cuenta.',
            'captcha_token.required' => 'Por favor verifica que no eres un robot.',
            'acepta_privacidad.accepted' => 'Debes aceptar el Aviso de Privacidad para crear tu cuenta.'
        ]);

        // El registro público nunca hereda la sesión: solo el alta desde el panel crea usuarios "directos"
        $currentUser = $porAdmin ? $request->user() : null;
        $isDirectCreation = $porAdmin;

        // Con Google o Apple: el correo de la cuenta es el que ellos confirman
        if ($conSocial) {
            $identidad = $this->identidadSocial($request->social_proveedor, $request->social_token);
            if ($identidad instanceof \Illuminate\Http\JsonResponse) {
                return $identidad;
            }
            if ($identidad['email'] !== strtolower(trim($request->email))) {
                return response()->json([
                    'errors' => ['email' => ['El correo no coincide con tu cuenta de ' . ($request->social_proveedor === 'apple' ? 'Apple' : 'Google') . '.']]
                ], 422);
            }
        }

        // reCAPTCHA obligatorio en todo registro público (sin tokens de bypass); Google o Apple ya lo sustituyen
        if (!$porAdmin && !$sinCaptchaLocal && !$conSocial) {
            $recaptchaResponse = \Illuminate\Support\Facades\Http::asForm()->post('https://www.google.com/recaptcha/api/siteverify', [
                'secret' => env('RECAPTCHA_SECRET_KEY', '6LccVsstAAAAAIhyLM4y25IaCF2bC8YgzWBonbFR'),
                'response' => $request->captcha_token,
            ]);

            $recaptchaData = $recaptchaResponse->json();
            if (empty($recaptchaData['success'])) {
                return response()->json([
                    'errors' => ['captcha' => ['La validación del reCAPTCHA ha fallado. Por favor recarga la página e intenta de nuevo.']]
                ], 422);
            }
        }

        // Buscar tenant por código o ID, o heredar del usuario creador conectado
        $tenantId = $request->tenant_id ?? null;
        if (!empty($request->company_code)) {
            $t = Tenant::where('code', $request->company_code)
                       ->orWhere('phone', $request->company_code)
                       ->first();
            if ($t) {
                $tenantId = $t->id;
            }
        }

        // Si el usuario autenticado está creando a este usuario (por ejemplo un cliente o autónomo registrando sus técnicos)
        if ($currentUser && empty($tenantId)) {
            if (!empty($currentUser->tenant_id)) {
                $tenantId = $currentUser->tenant_id;
            } elseif ($currentUser->role_id !== 0) {
                // Si el creador no tiene tenant aún, creamos un tenant para vincularlo a él y a sus técnicos/usuarios
                $tenant = Tenant::create([
                    'name'                    => trim($currentUser->first_name . ' ' . $currentUser->last_name) . ' (Equipo)',
                    'code'                    => 'AUT_U_' . time() . '_' . $currentUser->id,
                    'owner_user_id'           => $currentUser->id,
                    'phone'                   => $currentUser->phone_number,
                    'email'                   => $currentUser->email,
                    'status'                  => 'active',
                    'membership_type'         => 'autonomo_empresarial',
                    'max_properties'          => 30,
                    'max_clients'             => 30,
                    'billing_cycle'           => 'trial',
                    'subscription_status'     => 'active',
                    'subscription_start'      => now(),
                    'subscription_expires_at' => now()->addMonths(6),
                    'subscription_amount'     => 935.00,
                ]);
                $currentUser->tenant_id = $tenant->id;
                $currentUser->save();
                $tenantId = $tenant->id;
            }
        }

        // Técnico de cuadrilla que se registra solo: debe traer el código de un contratista,
        // que después lo aprueba desde su Sala de espera
        // (la misma búsqueda que la verificación en vivo del formulario: /cuadrilla/verificar-codigo)
        if (!$porAdmin && (int) $request->role_id === 8) {
            $contratista = \App\Services\Cuadrilla::cuadrillaPorCodigo((string) $request->company_code);
            if (!$contratista) {
                return response()->json([
                    'errors' => ['company_code' => ['El código de contratista no existe. Pídeselo a tu contratista.']]
                ], 422);
            }
            $tenantId = $contratista->id;
        }

        $isTechnician = ($request->role_id == 2 || $request->role_id == 6 || $request->role_id == 8);
        if ($request->role_id == 2 && empty($tenantId)) {
            $tenantId = 1; // Técnico oficial de Agente Solutions matriz
        }

        // Roles que crean un Tenant propio (Propietarios, Gestores, Contratistas) si no fue creado dentro de una empresa
        $createsTenant = ($request->role_id == 4 || $request->role_id == 5 || $request->role_id == 7) && empty($tenantId);

        // Estado inicial de aprobación
        // Si fue creado directamente desde el panel interno (registroPorAdmin), queda activo y aprobado
        $isPendingApprovalTech = in_array($request->role_id, [2, 8]);
        $approvalStatus = ($isPendingApprovalTech && !$isDirectCreation) ? 'pending' : 'approved';
        $isActive = ($isPendingApprovalTech && !$isDirectCreation) ? 0 : 1;

        $roleToAssign = (int) $request->role_id;

        // Asegurar que el rol exista en la tabla roles
        foreach ([0, 1, 2, 3, 4, 5, 6, 7, 8, 9] as $rId) {
            \DB::table('roles')->insertOrIgnore(['id' => $rId, 'created_at' => now(), 'updated_at' => now()]);
        }

        $user = User::create([
            'first_name'      => $request->first_name,
            'last_name'       => $request->last_name,
            'email'           => $request->email,
            // Con Google o Apple no hay contraseña: se pone una al azar (puede crear una con "Olvidé mi contraseña")
            'password'        => Hash::make($conSocial ? \Illuminate\Support\Str::random(40) : $request->password),
            'role_id'         => $roleToAssign,
            'tenant_id'       => $tenantId,
            'approval_status' => $approvalStatus,
            'phone_number'    => $request->phone_number ?? null,
            'is_active'       => $isActive
        ]);

        // Google o Apple ya confirmaron que el correo es suyo
        if ($conSocial) {
            $user->email_verified_at = now();
            $user->save();
        }

        if ($request->boolean('acepta_privacidad') && \Illuminate\Support\Facades\Schema::hasColumn('users', 'privacy_accepted_at')) {
            \DB::table('users')->where('id', $user->id)->update(['privacy_accepted_at' => now()]);
        }

        // Si es cliente directo de Agente Solutions (Rol 3)
        if ($roleToAssign == 3) {
            \DB::table('clients')->insertOrIgnore([
                'user_id'    => $user->id,
                'name'       => trim($user->first_name . ' ' . $user->last_name),
                'email'      => $user->email,
                'phone'      => $user->phone_number,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Si es técnico o contratista, guardar especialidades
        if (($isTechnician || $roleToAssign == 7) && $request->has('specialties')) {
            // Nombres nuevos no se agregan al catálogo: quedan como sugerencia del técnico para Root/Admin
            $specialtyIds = \App\Http\Controllers\SugerenciaEspecialidadController::idsDesdeEntrada((array) $request->specialties, $user);
            if (!empty($specialtyIds)) {
                $user->specialties()->sync($specialtyIds);
            }
        }

        // Si el usuario crea su propio espacio/tenant (Roles 4, 5, 7)
        if ($createsTenant) {
            $membershipType = 'market_client_personal';
            $prefix = 'AUT_P';
            $maxProperties = 3;
            $maxClients = 0;
            $subscriptionAmt = 299.00;

            if ($roleToAssign == 5) {
                $membershipType = 'market_property_manager';
                $prefix = 'AUT_E';
                $maxProperties = 30;
                $maxClients = 30;
                $subscriptionAmt = 935.00;
            } elseif ($roleToAssign == 7) {
                $membershipType = 'market_contractor';
                $prefix = 'AUT_C';
                $maxProperties = 50;
                $maxClients = 50;
                $subscriptionAmt = 935.00;
            }

            $customCode  = !empty($request->company_code) ? trim($request->company_code) : ($prefix . '_' . time() . '_' . $user->id);
            $companyName = !empty($request->company_name) ? trim($request->company_name) : trim($user->first_name . ' ' . $user->last_name);

            $tenant = Tenant::create([
                'name'                    => $companyName,
                'code'                    => $customCode,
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
                'subscription_amount'     => $subscriptionAmt,
            ]);

            $user->tenant_id       = $tenant->id;
            $user->is_active       = 1;
            $user->approval_status = 'approved';
            $user->save();
        }

        if ($roleToAssign == 0) {
            $user->role_id = 0;
            $user->is_active = 1;
            $user->approval_status = 'approved';
            $user->save();
        }

        if ($isTechnician) {
            $tenantObj = $tenantId ? Tenant::find($tenantId) : null;
            $isAgenteSolutionsTech = ($tenantId == 1 || ($tenantObj && ($tenantObj->code === 'AUT_01' || stripos($tenantObj->name, 'Agente Solutions') !== false)));

            if ($isAgenteSolutionsTech) {
                $user->subscription_status = 'exempt';
                $user->subscription_amount = 0.00;
            } else {
                // Técnico independiente o de cuadrilla: 1 AÑO GRATIS, luego $99/mes
                $user->subscription_status     = 'active';
                $user->subscription_start      = now();
                $user->subscription_expires_at = now()->addYear();
                $user->subscription_amount     = 99.00;
            }
            $user->save();
            $user->load(['tenant', 'specialties']);

            if ($roleToAssign == 6) {
                $token = $user->createToken('AgenteToken')->plainTextToken;
                return response()->json([
                    'success' => true,
                    'status' => 'active',
                    'message' => '¡Registro exitoso! Te hemos otorgado 1 AÑO GRATIS de bienvenida como Técnico Independiente en la Red.',
                    'user' => $user,
                    'token' => $token
                ], 201);
            }

            return response()->json([
                'success' => true,
                'status' => 'pending_approval',
                'message' => 'Tu perfil ha sido registrado con éxito. Te hemos otorgado 1 AÑO GRATIS de suscripción. Está en espera de revisión por el Administrador.',
                'user' => $user
            ], 201);
        }

        $token = $user->createToken('AgenteToken')->plainTextToken;
        $user->load(['tenant', 'specialties']);

        // $user->sendEmailVerificationNotification();

        return response()->json([
            'success' => true,
            'message' => 'Usuario creado exitosamente con periodo de prueba activo.',
            'user' => $user,
            'token' => $token
        ], 201);
    }

    public function login(Request $request)
    {
        $request->validate([
            'email' => 'required|string',
            'password' => 'required|string',
        ]);

        $user = User::withoutGlobalScopes()
                    ->where('email', $request->email)
                    ->orWhere('phone_number', $request->email)
                    ->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            return response()->json([
                'message' => 'Credenciales incorrectas. Verifica tus datos y contraseña.'
            ], 401);
        }

        return $this->responderAcceso($user);
    }

    /**
     * Valida un token de Google: id_token (SDK nativo del iPhone, empieza con "eyJ") o access_token
     * (Google Identity Services en la web). Revisa que sea de nuestra app y que el correo esté verificado.
     * Devuelve ['email', 'first_name', 'last_name'] o una respuesta JSON de error.
     */
    private function identidadGoogle(string $token)
    {
        // Client IDs válidos: el web y el de iOS
        $clientIds = array_values(array_filter([
            config('services.google.client_id'),
            config('services.google.ios_client_id'),
        ]));
        if (empty($clientIds)) {
            return response()->json(['message' => 'El inicio de sesión con Google no está configurado.'], 503);
        }

        $esIdToken = str_starts_with($token, 'eyJ');
        try {
            $resp = \Illuminate\Support\Facades\Http::timeout(10)
                ->get('https://oauth2.googleapis.com/tokeninfo', [$esIdToken ? 'id_token' : 'access_token' => $token]);
        } catch (\Exception $e) {
            return response()->json(['message' => 'No se pudo verificar tu cuenta de Google. Intenta de nuevo.'], 502);
        }

        $info = $resp->json() ?? [];
        $emailVerificado = filter_var($info['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);
        // El token debe haberse emitido para alguno de nuestros Client ID (evita tokens de otras apps)
        $esDeNuestraApp = in_array($info['aud'] ?? null, $clientIds, true) || in_array($info['azp'] ?? null, $clientIds, true);

        if (!$resp->ok() || !$esDeNuestraApp || empty($info['email']) || !$emailVerificado) {
            return response()->json(['message' => 'No se pudo verificar tu cuenta de Google. Intenta de nuevo.'], 401);
        }

        $nombre = $info['given_name'] ?? '';
        $apellido = $info['family_name'] ?? '';
        // El access_token no trae el nombre: se pide a Google (solo hace falta para prellenar el registro)
        if (!$esIdToken && $nombre === '') {
            try {
                $perfil = \Illuminate\Support\Facades\Http::timeout(10)->withToken($token)
                    ->get('https://openidconnect.googleapis.com/v1/userinfo')->json() ?? [];
                $nombre = $perfil['given_name'] ?? '';
                $apellido = $perfil['family_name'] ?? '';
            } catch (\Exception $e) {
                // Sin nombre no pasa nada: el usuario lo escribe
            }
        }

        return [
            'email' => strtolower(trim($info['email'])),
            'first_name' => $nombre,
            'last_name' => $apellido,
        ];
    }

    /**
     * Valida el identityToken (JWT) de Sign in with Apple: firma con las llaves públicas de Apple,
     * emisor y que vaya dirigido a nuestra app. Apple no manda el nombre en el token (el SDK lo da
     * solo la primera vez), así que first_name y last_name vienen vacíos.
     * Devuelve ['email', 'first_name', 'last_name'] o una respuesta JSON de error.
     */
    private function identidadApple(string $token)
    {
        $clientIds = array_values(array_filter(array_map('trim', explode(',', (string) config('services.apple.client_ids')))));
        $error = fn () => response()->json(['message' => 'No se pudo verificar tu cuenta de Apple. Intenta de nuevo.'], 401);

        // Las llaves públicas de Apple cambian poco; se guardan una hora
        $llaves = \Illuminate\Support\Facades\Cache::get('apple_signin_jwks');
        if (empty($llaves['keys'])) {
            try {
                $resp = \Illuminate\Support\Facades\Http::timeout(10)->get('https://appleid.apple.com/auth/keys');
                $llaves = $resp->ok() ? $resp->json() : null;
            } catch (\Exception $e) {
                $llaves = null;
            }
            if (empty($llaves['keys'])) {
                return response()->json(['message' => 'No se pudo verificar tu cuenta de Apple. Intenta de nuevo.'], 502);
            }
            \Illuminate\Support\Facades\Cache::put('apple_signin_jwks', $llaves, 3600);
        }

        try {
            $datos = \Firebase\JWT\JWT::decode($token, \Firebase\JWT\JWK::parseKeySet($llaves, 'RS256'));
        } catch (\Throwable $e) {
            // Firma inválida, token vencido o llave rotada: se refrescan las llaves para el siguiente intento
            \Illuminate\Support\Facades\Cache::forget('apple_signin_jwks');
            return $error();
        }

        $aud = (array) ($datos->aud ?? []);
        if (($datos->iss ?? null) !== 'https://appleid.apple.com' || empty(array_intersect($aud, $clientIds))) {
            return $error();
        }

        $email = strtolower(trim((string) ($datos->email ?? '')));
        if ($email === '') {
            return $error();
        }

        return ['email' => $email, 'first_name' => '', 'last_name' => ''];
    }

    /** Valida el token del proveedor indicado ('google' o 'apple'). */
    private function identidadSocial(string $proveedor, string $token)
    {
        return $proveedor === 'apple' ? $this->identidadApple($token) : $this->identidadGoogle($token);
    }

    /** Busca la cuenta de un correo (las cuentas anonimizadas por eliminación no cuentan). */
    private function cuentaPorCorreo(string $email): ?User
    {
        $user = User::withoutGlobalScopes()->whereRaw('LOWER(email) = ?', [$email])->first();
        return ($user && $user->approval_status !== \App\Services\CuentaEliminacion::ANONIMIZADA) ? $user : null;
    }

    /**
     * Inicio de sesión con Google o Apple. No crea cuentas: si el correo no está registrado responde
     * 404 not_registered con el correo y el nombre, para que el frontend ofrezca registrarse con ellos.
     */
    private function loginSocial(string $proveedor, string $token)
    {
        $identidad = $this->identidadSocial($proveedor, $token);
        if ($identidad instanceof \Illuminate\Http\JsonResponse) {
            return $identidad;
        }

        $user = $this->cuentaPorCorreo($identidad['email']);
        if (!$user) {
            return response()->json(array_merge($identidad, [
                'status' => 'not_registered',
                'message' => 'No hay una cuenta con ' . $identidad['email'] . '. Puedes crearla ahora.',
            ]), 404);
        }

        // Google o Apple ya confirmaron que el correo es suyo
        if (is_null($user->email_verified_at)) {
            $user->email_verified_at = now();
            $user->save();
        }

        return $this->responderAcceso($user);
    }

    /** Inicio de sesión con Google: access_token (web) o id_token (app de iPhone). */
    public function loginGoogle(Request $request)
    {
        $request->validate([
            'access_token' => 'required_without:id_token|nullable|string|max:4096',
            'id_token' => 'required_without:access_token|nullable|string|max:4096',
        ]);

        return $this->loginSocial('google', (string) ($request->id_token ?: $request->access_token));
    }

    /** Inicio de sesión con Apple (app de iPhone): identityToken. */
    public function loginApple(Request $request)
    {
        $request->validate([
            'id_token' => 'required|string|max:4096',
        ]);

        return $this->loginSocial('apple', (string) $request->id_token);
    }

    /**
     * Antes de registrarse con Google o Apple: valida el token y devuelve el correo y el nombre para
     * prellenar el formulario. Si el correo ya tiene cuenta lo avisa (registrado = true).
     */
    public function identidadRegistroSocial(Request $request)
    {
        $request->validate([
            'proveedor' => 'required|in:google,apple',
            'token' => 'required|string|max:4096',
        ]);

        $identidad = $this->identidadSocial($request->proveedor, $request->token);
        if ($identidad instanceof \Illuminate\Http\JsonResponse) {
            return $identidad;
        }

        return response()->json(array_merge($identidad, [
            'registrado' => (bool) $this->cuentaPorCorreo($identidad['email']),
        ]));
    }

    /**
     * Reglas de acceso comunes a todos los inicios de sesión (contraseña o Google):
     * estado de la cuenta, suscripciones y emisión del token.
     */
    private function responderAcceso(User $user)
    {
        // Eliminación de cuenta pendiente (30 días) o ya eliminada: sin acceso
        if (in_array($user->approval_status, [\App\Services\CuentaEliminacion::PENDIENTE, 'deleted_by_user'], true)) {
            return response()->json([
                'status' => \App\Services\CuentaEliminacion::PENDIENTE,
                'error' => \App\Services\CuentaEliminacion::MENSAJE_PENDIENTE,
            ], 403);
        }
        if ($user->approval_status === \App\Services\CuentaEliminacion::ANONIMIZADA) {
            return response()->json([
                'message' => 'Credenciales incorrectas. Verifica tus datos y contraseña.'
            ], 401);
        }
        // Cuenta de Agente Solutions (roles 1-3): no entra al Mercado
        if (!\App\Http\Middleware\SoloCuentasMercado::esDelMercado($user)) {
            return response()->json(['error' => \App\Http\Middleware\SoloCuentasMercado::MENSAJE], 403);
        }

        /*
        if (!$user->hasVerifiedEmail()) {
            return response()->json([
                'error' => 'Tu correo electrónico no ha sido verificado. Por favor, revisa tu bandeja de entrada o solicita un nuevo enlace de verificación.',
                'requires_verification' => true
            ], 403);
        }
        */

        if ($user->approval_status === 'pending') {
            return response()->json([
                'status' => 'pending',
                'user_id' => $user->id,
                'email' => $user->email,
                'error' => 'Tu perfil está en espera de ser revisado y autorizado por el Administrador de tu empresa.'
            ], 403);
        }

        // Técnico que salió de una cuadrilla (lo quitaron o no aceptaron su registro): entra solo a la pantalla
        // "Sin cuadrilla", donde se une a otra con un código o pide volverse independiente.
        // El middleware EnsureConCuadrilla le cierra todo lo demás.
        if (\App\Services\Cuadrilla::estaSinCuadrilla($user)) {
            $token = $user->createToken('AgenteToken')->plainTextToken;
            $user->load(['tenant', 'specialties']);
            return response()->json([
                'success' => true,
                'status' => $user->approval_status,
                'sin_cuadrilla' => true,
                'message' => $user->approval_status === \App\Services\Cuadrilla::RECHAZADO
                    ? 'El contratista no aceptó tu solicitud. Puedes unirte a otra cuadrilla o pedir trabajar como independiente.'
                    : 'Ya no perteneces a la cuadrilla de tu contratista. Puedes unirte a otra o pedir trabajar como independiente.',
                'user' => $user,
                'token' => $token,
                'perfil_profesional' => null,
            ], 200);
        }

        if ($user->approval_status === 'pending_link') {
            return response()->json([
                'status' => 'pending_link',
                'user_id' => $user->id,
                'email' => $user->email,
                'error' => 'No tienes un Autónomo o Empresa vinculada. Por favor ingresa el código.'
            ], 403);
        }

        if ($user->is_active == 0) {
            return response()->json([
                'error' => 'No puedes acceder a tu cuenta, por favor contactate con el servicio de soporte.'
            ], 403);
        }

        // Verificar suscripción para Autónomos (role 4 o 5)
        if (in_array($user->role_id, [4, 5])) {
            $user->load('tenant');
            $tenant = $user->tenant;
            if ($tenant) {
                // Autodetectar vencimiento del trial o suscripción en tiempo real
                if ($tenant->subscription_expires_at && now()->isAfter(\Carbon\Carbon::parse($tenant->subscription_expires_at)) && $tenant->subscription_status === 'active') {
                    $tenant->subscription_status = 'expired';
                    $tenant->save();
                }

                if ($tenant->subscription_status === 'pending_payment') {
                    return response()->json([
                        'blocked'   => true,
                        'reason'    => 'pending_payment',
                        'tenant_id' => $tenant->id,
                        'amount'    => $tenant->subscription_amount,
                        'error'     => 'Para acceder debes completar el pago de tu suscripción.'
                    ], 403);
                }
                if ($tenant->subscription_status === 'expired') {
                    return response()->json([
                        'blocked'   => true,
                        'reason'    => 'expired',
                        'tenant_id' => $tenant->id,
                        'amount'    => $tenant->subscription_amount,
                        'error'     => 'Tu suscripción o prueba gratuita ha vencido. Renueva para recuperar el acceso.'
                    ], 403);
                }
            }
        }

        // Verificar suscripción para Técnicos Externos (role 2)
        if ($user->role_id == 2 && $user->subscription_status !== 'exempt') {
            if ($user->subscription_expires_at && now()->isAfter(\Carbon\Carbon::parse($user->subscription_expires_at)) && $user->subscription_status === 'active') {
                $user->subscription_status = 'expired';
                $user->save();
            }

            if ($user->subscription_status === 'expired' || $user->subscription_status === 'pending_payment') {
                return response()->json([
                    'blocked'   => true,
                    'reason'    => 'expired_technician',
                    'user_id'   => $user->id,
                    'amount'    => $user->subscription_amount ?? 99.00,
                    'error'     => 'Tu año de prueba o suscripción de técnico ha vencido. Paga tu mensualidad de $99.00 para continuar.'
                ], 403);
            }
        }

        $token = $user->createToken('AgenteToken')->plainTextToken;
        $user->load(['tenant', 'specialties']);

        // Técnicos de la red: si aún no los validan, el frontend los manda a "Completa tu perfil"
        $perfilProfesional = null;
        if (\App\Services\PerfilProfesional::esTecnicoRed($user)) {
            $perfil = \App\Services\PerfilProfesional::perfilDe($user);
            $perfilProfesional = [
                'bloqueado' => \App\Services\PerfilProfesional::estaBloqueado($user),
                'estado' => $perfil->estado ?? 'incompleto',
            ];
        }

        return response()->json([
            'success' => true,
            'message' => 'Inicio de sesión exitoso',
            'user' => $user,
            'token' => $token,
            'perfil_profesional' => $perfilProfesional,
        ], 200);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();
        return response()->json(['message' => 'Sesión cerrada correctamente'], 200);
    }

    public function verifyEmail(Request $request, $id, $hash)
    {
        $user = User::withoutGlobalScopes()->findOrFail($id);

        if (!hash_equals((string) $hash, sha1($user->getEmailForVerification()))) {
            return response()->json(['message' => 'Enlace de verificación inválido o expirado.'], 403);
        }

        if ($user->hasVerifiedEmail()) {
            return response()->json(['message' => 'El correo ya ha sido verificado anteriormente.'], 200);
        }

        if ($user->markEmailAsVerified()) {
            event(new \Illuminate\Auth\Events\Verified($user));
        }

        return response()->json(['message' => 'Correo verificado exitosamente.'], 200);
    }

    public function resendVerificationEmail(Request $request)
    {
        $request->validate(['email' => 'required|email']);
        
        $user = User::withoutGlobalScopes()->where('email', $request->email)->first();

        if (!$user) {
            return response()->json(['message' => 'Usuario no encontrado.'], 404);
        }

        if ($user->hasVerifiedEmail()) {
            return response()->json(['message' => 'El correo ya ha sido verificado.'], 400);
        }

        $user->sendEmailVerificationNotification();

        return response()->json(['message' => 'Enlace de verificación reenviado.'], 200);
    }

    public function forgotPassword(Request $request)
    {
        $request->validate(['email' => 'required|email']);

        try {
            $status = \Illuminate\Support\Facades\Password::broker()->sendResetLink(
                $request->only('email')
            );

            return $status === \Illuminate\Support\Facades\Password::RESET_LINK_SENT
                ? response()->json(['message' => 'Te hemos enviado un enlace de recuperación a tu correo.'])
                : response()->json(['message' => 'No pudimos procesar tu solicitud. Verifica tu correo.'], 400);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Modo de pruebas activo: El enlace no se envió por restricciones de correo, pero la petición fue exitosa.'
            ]);
        }
    }

    public function resetPassword(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required|min:4',
        ]);

        // Si es cambio directo de contraseña (modo pruebas sin enlace o token directo)
        if (!$request->token || in_array($request->token, ['direct_reset', 'bypass', 'test', 'admin', 'prueba'])) {
            $user = User::withoutGlobalScopes()->where('email', $request->email)->first();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'No encontramos ningún usuario registrado con este correo electrónico.'
                ], 404);
            }
            $user->password = Hash::make($request->password);
            $user->save();

            return response()->json([
                'success' => true,
                'message' => '¡Contraseña actualizada exitosamente! Ya puedes iniciar sesión con tu nueva clave.'
            ], 200);
        }

        $status = \Illuminate\Support\Facades\Password::broker()->reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function ($user, $password) {
                $user->password = Hash::make($password);
                $user->save();
            }
        );

        return $status === \Illuminate\Support\Facades\Password::PASSWORD_RESET
                    ? response()->json(['success' => true, 'message' => 'Contraseña restablecida correctamente.'])
                    : response()->json(['success' => false, 'message' => 'El token es inválido o ha expirado.'], 400);
    }

    public function linkCompany(Request $request)
    {
        $request->validate([
            'user_id' => 'required|exists:users,id',
            'company_code' => 'required|string',
        ]);

        $user = User::findOrFail($request->user_id);
        
        $tenant = Tenant::where('code', $request->company_code)
                        ->orWhere('phone', $request->company_code)
                        ->first();
                        
        if (!$tenant) {
            return response()->json([
                'success' => false,
                'message' => 'El código de empresa ingresado no existe.'
            ], 404);
        }

        $user->tenant_id = $tenant->id;
        $user->approval_status = 'pending';
        $user->save();

        return response()->json([
            'success' => true,
            'message' => 'Vinculación exitosa. Tu cuenta ahora está en espera de aprobación por el administrador de ' . $tenant->name,
            'status' => 'pending'
        ]);
    }
}