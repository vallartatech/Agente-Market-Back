<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SolicitudEditable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// El cliente edita o borra su solicitud solo mientras nadie la ha tomado (sin cotización aceptada).
class SolicitudEditableTest extends TestCase
{
    private User $cliente;
    private User $otro;
    private User $tecnico;
    private int $orden;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->fail('Estas pruebas solo corren en SQLite en memoria.');
        }

        $this->crearEsquema();

        $this->cliente = $this->usuario(4, 'cliente@red.mx');
        $this->otro = $this->usuario(4, 'otro@red.mx');
        $this->tecnico = $this->usuario(6, 'tecnico@red.mx');

        $clienteId = DB::table('clients')->insertGetId(['user_id' => $this->cliente->id, 'email' => 'cliente@red.mx']);
        $propiedad = DB::table('properties')->insertGetId(['property_name' => 'Casa', 'client_id' => $clienteId]);
        $this->orden = DB::table('work_orders')->insertGetId([
            'property_id' => $propiedad, 'type' => 'Mantenimiento', 'zone' => 'Sala', 'equipment' => 'Minisplit',
            'description' => "[LOTE-AB12] (1/2)\nNo enfría\n\n[EQUIPO AFECTADO]: Minisplit\n\n[URGENCIA]: ⚡ Atención Urgente - Hoy Mismo",
            'status' => 'Por Hacer', 'publish_network' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('network_quotes')->insert(['work_order_id' => $this->orden, 'technician_id' => $this->tecnico->id, 'price' => 500, 'status' => 'pending']);
    }

    private function crearEsquema(): void
    {
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('role_id')->default(1);
            $t->unsignedBigInteger('tenant_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('name')->nullable();
            $t->string('email')->nullable();
            $t->string('password')->nullable();
            $t->timestamps();
        });
        Schema::create('tenants', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('owner_user_id')->nullable();
            $t->timestamps();
        });
        Schema::create('clients', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('tenant_id')->nullable();
            $t->string('email')->nullable();
            $t->timestamps();
        });
        Schema::create('properties', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->nullable();
            $t->unsignedBigInteger('client_id')->nullable();
            $t->string('property_name')->nullable();
            $t->timestamps();
        });
        Schema::create('work_orders', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->nullable();
            $t->unsignedBigInteger('property_id');
            $t->string('type')->nullable();
            $t->string('zone')->nullable();
            $t->string('equipment')->nullable();
            $t->text('description')->nullable();
            $t->string('status')->default('Por Hacer');
            $t->boolean('publish_network')->default(0);
            $t->string('batch_id')->nullable();
            $t->unsignedBigInteger('tecnico_id')->nullable();
            $t->timestamp('scheduled_at')->nullable();
            $t->timestamp('arrived_at')->nullable();
            $t->timestamps();
        });
        Schema::create('network_quotes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('work_order_id');
            $t->unsignedBigInteger('technician_id');
            $t->decimal('price', 10, 2);
            $t->string('status')->default('pending');
            $t->timestamps();
        });
        Schema::create('quotes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('work_order_id')->nullable();
            $t->timestamps();
        });
        Schema::create('work_reports', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('work_order_id')->nullable();
            $t->timestamps();
        });
        Schema::create('work_order_technician', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('work_order_id');
            $t->unsignedBigInteger('technician_id');
        });
    }

    private function usuario(int $rol, string $email): User
    {
        $id = DB::table('users')->insertGetId(['role_id' => $rol, 'email' => $email]);
        return User::withoutGlobalScopes()->find($id);
    }

    private function editar(array $datos = [])
    {
        return $this->putJson("/api/work-orders/{$this->orden}/solicitud", $datos + [
            'type' => 'Problema', 'zone' => 'Cocina', 'equipment' => 'Refrigerador', 'description' => 'Hace ruido',
        ]);
    }

    public function test_el_dueno_edita_y_se_conservan_lote_y_etiquetas(): void
    {
        Sanctum::actingAs($this->cliente);
        $this->editar()->assertOk()->assertJsonPath('success', true);

        $orden = DB::table('work_orders')->find($this->orden);
        $this->assertSame('Problema', $orden->type);
        $this->assertSame('Cocina', $orden->zone);
        $this->assertSame('Refrigerador', $orden->equipment);
        $this->assertSame(
            "[LOTE-AB12] (1/2)\nHace ruido\n\n[EQUIPO AFECTADO]: Refrigerador\n\n[URGENCIA]: ⚡ Atención Urgente - Hoy Mismo",
            $orden->description
        );
    }

    public function test_sin_equipo_se_quita_la_etiqueta(): void
    {
        Sanctum::actingAs($this->cliente);
        $this->editar(['equipment' => ''])->assertOk();

        $orden = DB::table('work_orders')->find($this->orden);
        $this->assertNull($orden->equipment);
        $this->assertSame("[LOTE-AB12] (1/2)\nHace ruido\n\n[URGENCIA]: ⚡ Atención Urgente - Hoy Mismo", $orden->description);
    }

    public function test_otro_usuario_no_puede(): void
    {
        Sanctum::actingAs($this->otro);
        $this->editar()->assertForbidden();
        $this->deleteJson("/api/work-orders/{$this->orden}/solicitud")->assertForbidden();
        $this->assertDatabaseHas('work_orders', ['id' => $this->orden, 'type' => 'Mantenimiento']);
    }

    public function test_con_cotizacion_aceptada_ya_no_se_edita_ni_borra(): void
    {
        DB::table('network_quotes')->update(['status' => 'accepted']);
        Sanctum::actingAs($this->cliente);

        $this->editar()->assertStatus(409);
        $this->deleteJson("/api/work-orders/{$this->orden}/solicitud")->assertStatus(409);
        $this->assertDatabaseHas('work_orders', ['id' => $this->orden, 'type' => 'Mantenimiento']);
    }

    public function test_con_tecnico_asignado_ya_no_se_edita(): void
    {
        DB::table('work_orders')->update(['tecnico_id' => $this->tecnico->id, 'status' => 'Asignado']);
        Sanctum::actingAs($this->cliente);
        $this->editar()->assertStatus(409);
    }

    public function test_el_dueno_borra_la_solicitud_y_sus_ofertas(): void
    {
        Sanctum::actingAs($this->cliente);
        $this->deleteJson("/api/work-orders/{$this->orden}/solicitud")->assertOk();

        $this->assertDatabaseMissing('work_orders', ['id' => $this->orden]);
        $this->assertDatabaseMissing('network_quotes', ['work_order_id' => $this->orden]);
    }

    public function test_texto_del_cliente_sin_lote_ni_etiquetas(): void
    {
        $this->assertSame('No enfría', SolicitudEditable::textoCliente(DB::table('work_orders')->value('description')));
        $this->assertSame('Solo texto', SolicitudEditable::textoCliente('Solo texto'));
    }
}
