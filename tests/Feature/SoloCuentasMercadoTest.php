<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// Agente Market: solo Root y las cuentas del Mercado (roles 4-9). Las de Agente Solutions (1-3)
// no inician sesión ni usan la API, aunque traigan un token de cuando compartían base.
class SoloCuentasMercadoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->fail('Estas pruebas solo corren en SQLite en memoria.');
        }

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('role_id')->default(4);
            $t->unsignedBigInteger('tenant_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->string('phone_number')->nullable();
            $t->string('password')->nullable();
            $t->string('approval_status')->nullable();
            $t->boolean('is_active')->default(1);
            $t->string('subscription_status')->nullable();
            $t->timestamps();
        });

        Route::middleware(['api', 'auth:sanctum'])->get('/api/prueba-cuentas-mercado', fn () => response()->json(['ok' => true]));
    }

    private function usuario(int $rol, ?int $tenant = null): User
    {
        return User::withoutGlobalScopes()->findOrFail(DB::table('users')->insertGetId([
            'role_id' => $rol,
            'tenant_id' => $tenant,
            'first_name' => "Rol {$rol}",
            'email' => "rol{$rol}-" . ($tenant ?? 'x') . '@test.mx',
            'password' => Hash::make('secreto123'),
            'approval_status' => 'approved',
        ]));
    }

    public function test_una_cuenta_interna_no_inicia_sesion(): void
    {
        foreach ([1, 2, 3] as $rol) {
            $this->usuario($rol);
            $this->postJson('/api/login', ['email' => "rol{$rol}-x@test.mx", 'password' => 'secreto123'])
                ->assertForbidden()
                ->assertJsonMissingPath('token');
        }
    }

    // Los datos internos están en varias empresas (no solo la 1): lo que cuenta es el rol
    public function test_una_cuenta_interna_con_token_no_usa_la_api_sea_de_la_empresa_que_sea(): void
    {
        foreach ([[1, 15], [2, 1], [2, 8], [2, null], [3, 1], [3, null], [5, null]] as [$rol, $tenant]) {
            Sanctum::actingAs($this->usuario($rol, $tenant));
            $this->getJson('/api/prueba-cuentas-mercado')->assertForbidden()->assertJsonPath('reason', 'cuenta_interna');
        }
    }

    public function test_root_y_las_cuentas_del_mercado_si_usan_la_api(): void
    {
        foreach ([0, 4, 6, 7, 8, 9] as $rol) {
            Sanctum::actingAs($this->usuario($rol));
            $this->getJson('/api/prueba-cuentas-mercado')->assertOk();
        }
    }

    public function test_root_no_da_de_alta_cuentas_internas(): void
    {
        Sanctum::actingAs($this->usuario(0));
        foreach ([1, 2, 3] as $rol) {
            $this->postJson('/api/admin/usuarios', [
                'first_name' => 'Nuevo', 'last_name' => 'Interno', 'email' => "nuevo{$rol}@test.mx",
                'password' => 'secreto123', 'role_id' => $rol,
            ])->assertForbidden();
        }
        $this->assertDatabaseMissing('users', ['email' => 'nuevo1@test.mx']);
    }

    public function test_nadie_se_registra_solo_con_un_rol_interno(): void
    {
        foreach ([1, 2, 3] as $rol) {
            $this->postJson('/api/registro-usuario', [
                'first_name' => 'Solo', 'last_name' => 'Interno', 'email' => "solo{$rol}@test.mx",
                'password' => 'secreto123', 'password_confirmation' => 'secreto123', 'role_id' => $rol,
            ])->assertStatus(422)->assertJsonValidationErrors('role_id');
        }
    }
}
