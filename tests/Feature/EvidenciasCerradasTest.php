<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// Evidencias de un trabajo: el técnico deja de editarlas al enviarlo a aprobación,
// el admin puede corregirlas hasta validarlo. En la red (Market) el técnico las cierra al enviar
// el reporte al cliente. Solo quien hace el trabajo (o su admin) sube, edita o borra evidencias.
class EvidenciasCerradasTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->fail('Estas pruebas solo corren en SQLite en memoria.');
        }

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('role_id')->default(1);
            $t->unsignedBigInteger('tenant_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->string('password')->nullable();
            $t->boolean('is_active')->default(1);
            $t->timestamps();
        });
        Schema::create('work_orders', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->nullable();
            $t->unsignedBigInteger('property_id')->nullable();
            $t->string('status')->default('En proceso');
            $t->unsignedBigInteger('tecnico_id')->nullable();
            $t->boolean('publish_network')->default(false);
            $t->timestamps();
        });
        Schema::create('network_quotes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('work_order_id');
            $t->unsignedBigInteger('technician_id');
            $t->decimal('price', 10, 2)->default(0);
            $t->string('status')->default('pending');
            $t->timestamps();
        });
        Schema::create('work_order_technician', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('work_order_id');
            $t->unsignedBigInteger('technician_id');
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
            $t->string('email')->nullable();
            $t->timestamps();
        });
        Schema::create('properties', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->nullable();
            $t->unsignedBigInteger('client_id')->nullable();
            $t->timestamps();
        });
        Schema::create('services', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
        Schema::create('work_reports', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('service_id')->nullable();
            $t->unsignedBigInteger('work_order_id')->nullable();
            $t->unsignedBigInteger('work_order_component_id')->nullable();
            $t->unsignedBigInteger('technician_id');
            $t->string('stage')->nullable();
            $t->string('image_url');
            $t->text('description')->nullable();
            $t->timestamps();
        });
    }

    // Empresa de los trabajos internos de estas pruebas
    private const EMPRESA = 7;

    private function usuario(int $rol, ?int $tenant = self::EMPRESA): User
    {
        return User::withoutGlobalScopes()->findOrFail(
            DB::table('users')->insertGetId(['role_id' => $rol, 'tenant_id' => $tenant, 'first_name' => "Rol {$rol}", 'email' => uniqid() . '@test.mx'])
        );
    }

    /** @return array{0:int,1:int} [orden, reporte] */
    private function trabajoConEvidencia(string $estado, array $orden = []): array
    {
        $orden = DB::table('work_orders')->insertGetId(array_merge(['status' => $estado, 'tenant_id' => self::EMPRESA], $orden));
        $reporte = DB::table('work_reports')->insertGetId([
            'work_order_id' => $orden, 'technician_id' => 1, 'stage' => 'antes',
            'image_url' => 'https://x.test/a.jpg', 'description' => '[ANTES] Foto',
        ]);
        return [$orden, $reporte];
    }

    public function test_el_tecnico_edita_mientras_el_trabajo_sigue_en_proceso(): void
    {
        [, $reporte] = $this->trabajoConEvidencia('En proceso');
        Sanctum::actingAs($this->usuario(2));

        $this->deleteJson("/api/reportes/{$reporte}")->assertOk();
    }

    public function test_al_enviarlo_a_aprobacion_el_tecnico_ya_no_puede_tocar_evidencias(): void
    {
        [$orden, $reporte] = $this->trabajoConEvidencia('Por Aprobar');
        Sanctum::actingAs($this->usuario(2));

        $this->deleteJson("/api/reportes/{$reporte}")->assertForbidden();
        $this->putJson("/api/reportes/{$reporte}", ['description' => 'Cambio'])->assertForbidden();
        $this->post("/api/servicios/work_order-{$orden}/reportes", [
            'description' => '[DURANTE] Nueva',
            'image' => UploadedFile::fake()->image('foto.jpg'),
        ], ['Accept' => 'application/json'])->assertForbidden();

        $this->assertDatabaseHas('work_reports', ['id' => $reporte, 'description' => '[ANTES] Foto']);
    }

    public function test_el_admin_corrige_antes_de_validar(): void
    {
        [, $reporte] = $this->trabajoConEvidencia('Por Aprobar');
        Sanctum::actingAs($this->usuario(1));

        $this->putJson("/api/reportes/{$reporte}", ['description' => '[ANTES] Corregida'])->assertOk();
        $this->assertDatabaseHas('work_reports', ['id' => $reporte, 'description' => '[ANTES] Corregida']);
    }

    public function test_validado_nadie_lo_modifica(): void
    {
        foreach (['Listo', 'Finalizado'] as $estado) {
            [, $reporte] = $this->trabajoConEvidencia($estado);
            foreach ([0, 1, 2] as $rol) {
                Sanctum::actingAs($this->usuario($rol));
                $this->deleteJson("/api/reportes/{$reporte}")->assertForbidden();
            }
        }
    }

    public function test_otra_empresa_no_toca_las_evidencias(): void
    {
        [$orden, $reporte] = $this->trabajoConEvidencia('En proceso');
        Sanctum::actingAs($this->usuario(2, 99));

        $this->getJson("/api/servicios/work_order-{$orden}/reportes")->assertForbidden();
        $this->deleteJson("/api/reportes/{$reporte}")->assertForbidden();
        $this->putJson("/api/work-orders/{$orden}/status", ['status' => 'Cancelado'])->assertForbidden();
        $this->assertDatabaseHas('work_reports', ['id' => $reporte]);
        $this->assertSame('En proceso', DB::table('work_orders')->where('id', $orden)->value('status'));
    }

    /** Orden de la red con su técnico titular (cotización aceptada). @return array{0:int,1:int,2:User} */
    private function trabajoDeLaRed(string $estado): array
    {
        $tecnico = $this->usuario(6, null);
        [$orden, $reporte] = $this->trabajoConEvidencia($estado, ['tenant_id' => 15, 'publish_network' => 1]);
        DB::table('network_quotes')->insert(['work_order_id' => $orden, 'technician_id' => $tecnico->id, 'price' => 300, 'status' => 'accepted']);
        return [$orden, $reporte, $tecnico];
    }

    public function test_en_la_red_el_tecnico_titular_edita_mientras_trabaja(): void
    {
        [, $reporte, $tecnico] = $this->trabajoDeLaRed('Asignado');
        Sanctum::actingAs($tecnico);

        $this->putJson("/api/reportes/{$reporte}", ['description' => '[ANTES] Mejor foto'])->assertOk();
        $this->deleteJson("/api/reportes/{$reporte}")->assertOk();
    }

    public function test_en_la_red_otro_tecnico_o_el_cliente_no_tocan_las_evidencias(): void
    {
        [$orden, $reporte] = $this->trabajoDeLaRed('Asignado');

        foreach ([$this->usuario(8, null), $this->usuario(6, null), $this->usuario(4, 15)] as $ajeno) {
            Sanctum::actingAs($ajeno);
            $this->deleteJson("/api/reportes/{$reporte}")->assertForbidden();
            $this->putJson("/api/work-orders/{$orden}/status", ['status' => 'Listo'])->assertForbidden();
        }
        $this->assertDatabaseHas('work_reports', ['id' => $reporte]);
        $this->assertSame('Asignado', DB::table('work_orders')->where('id', $orden)->value('status'));
    }

    public function test_en_la_red_el_reporte_enviado_ya_no_se_modifica(): void
    {
        foreach (['Listo', 'Cancelado_Cliente'] as $estado) {
            [, $reporte, $tecnico] = $this->trabajoDeLaRed($estado);
            Sanctum::actingAs($tecnico);

            $this->deleteJson("/api/reportes/{$reporte}")->assertForbidden();
            $this->putJson("/api/reportes/{$reporte}", ['description' => 'Cambio'])->assertForbidden();
            $this->assertDatabaseHas('work_reports', ['id' => $reporte, 'description' => '[ANTES] Foto']);
        }
    }

    public function test_el_tecnico_de_cuadrilla_sube_evidencias_pero_no_envia_el_reporte(): void
    {
        // Trabajo de la cuadrilla: el contratista (7) es el titular; su técnico (8) va a la casa
        $contratista = $this->usuario(7, 40);
        $miembro = $this->usuario(8, 40);
        [$orden, $reporte] = $this->trabajoConEvidencia('Asignado', ['tenant_id' => 15, 'publish_network' => 1, 'tecnico_id' => $contratista->id]);
        DB::table('network_quotes')->insert(['work_order_id' => $orden, 'technician_id' => $contratista->id, 'price' => 300, 'status' => 'accepted']);
        DB::table('work_order_technician')->insert(['work_order_id' => $orden, 'technician_id' => $miembro->id]);

        Sanctum::actingAs($miembro);
        $this->putJson("/api/reportes/{$reporte}", ['description' => '[ANTES] Foto del miembro'])->assertOk();
        $this->putJson("/api/work-orders/{$orden}/status", ['status' => 'Listo'])->assertForbidden()
            ->assertJsonPath('error', 'El reporte lo envía tu contratista: avísale que ya terminaste.');
        $this->assertSame('Asignado', DB::table('work_orders')->where('id', $orden)->value('status'));

        $this->assertTrue(\App\Services\AccesoOrden::puedeEntregarOrden($contratista, \App\Models\WorkOrder::withoutGlobalScopes()->find($orden)));
    }

    public function test_el_cliente_de_la_red_ve_los_reportes_y_un_extrano_no(): void
    {
        [$orden] = $this->trabajoDeLaRed('Listo');
        $cliente = $this->usuario(4, 15);
        $clienteId = DB::table('clients')->insertGetId(['user_id' => $cliente->id]);
        $propiedad = DB::table('properties')->insertGetId(['tenant_id' => 15, 'client_id' => $clienteId]);
        DB::table('work_orders')->where('id', $orden)->update(['property_id' => $propiedad]);

        Sanctum::actingAs($cliente);
        $this->getJson("/api/servicios/work_order-{$orden}/reportes")->assertOk()->assertJsonCount(1);

        Sanctum::actingAs($this->usuario(4, 33));
        $this->getJson("/api/servicios/work_order-{$orden}/reportes")->assertForbidden();
        $this->getJson("/api/servicios/work_order-{$orden}/final-report")->assertForbidden();
    }
}
