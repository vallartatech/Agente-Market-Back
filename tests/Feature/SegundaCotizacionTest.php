<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// Agente Market: segunda cotización (hija de la aceptada) tras confirmar el reporte 1, y su reporte 2.
// Esquema mínimo en SQLite en memoria + la migración nueva, como el resto de pruebas.
class SegundaCotizacionTest extends TestCase
{
    private User $cliente;
    private User $tecnico;
    private User $otroTecnico;
    private User $extrano;
    private int $orden;
    private int $cotizacion;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->fail('Estas pruebas solo corren en SQLite en memoria.');
        }

        Notification::fake();
        config(['services.onesignal.app_id' => null, 'services.onesignal.rest_api_key' => null]);
        \Closure::bind(fn () => \App\Services\PerfilProfesional::$tablaLista = null, null, \App\Services\PerfilProfesional::class)();
        $this->crearEsquema();
        (require database_path('migrations/2026_12_02_100000_create_segundas_cotizaciones_table.php'))->up();

        $this->cliente = $this->usuario(4, 15, 'cliente@red.mx');
        $this->tecnico = $this->usuario(6, null, 'tecnico@red.mx');
        $this->otroTecnico = $this->usuario(6, null, 'otro@red.mx');
        $this->extrano = $this->usuario(4, 33, 'extrano@red.mx');

        $clienteId = DB::table('clients')->insertGetId(['user_id' => $this->cliente->id, 'email' => 'cliente@red.mx']);
        $propiedad = DB::table('properties')->insertGetId(['tenant_id' => 15, 'property_name' => 'Casa', 'address' => 'Centro', 'client_id' => $clienteId]);
        // Trabajo de la red ya entregado: reporte 1 enviado (aún sin confirmar)
        $this->orden = DB::table('work_orders')->insertGetId([
            'tenant_id' => 15, 'property_id' => $propiedad, 'type' => 'Mantenimiento', 'equipment' => 'Aire',
            'status' => 'Listo', 'publish_network' => 1, 'tecnico_id' => $this->tecnico->id,
            'report_sent_at' => now()->subHour(), 'updated_at' => now(),
        ]);
        $this->cotizacion = DB::table('network_quotes')->insertGetId([
            'work_order_id' => $this->orden, 'technician_id' => $this->tecnico->id, 'price' => 300, 'status' => 'accepted',
        ]);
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
            $t->string('profile_picture')->nullable();
            $t->boolean('is_active')->default(1);
            $t->decimal('rating_stars_avg', 3, 2)->default(5);
            $t->decimal('rating_time_avg', 3, 2)->default(5);
            $t->unsignedInteger('total_reviews_count')->default(0);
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
            $t->string('address')->nullable();
            $t->timestamps();
        });
        Schema::create('work_orders', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->nullable();
            $t->unsignedBigInteger('property_id');
            $t->string('type')->nullable();
            $t->string('equipment')->nullable();
            $t->string('status')->default('Por Hacer');
            $t->boolean('publish_network')->default(0);
            $t->unsignedBigInteger('tecnico_id')->nullable();
            $t->timestamp('scheduled_at')->nullable();
            $t->timestamp('arrived_at')->nullable();
            $t->timestamp('report_sent_at')->nullable();
            $t->timestamp('client_confirmed_at')->nullable();
            $t->unsignedBigInteger('client_confirmed_by')->nullable();
            $t->timestamps();
        });
        Schema::create('network_quotes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('work_order_id');
            $t->unsignedBigInteger('technician_id');
            $t->decimal('price', 10, 2);
            $t->string('status')->default('pending');
            $t->json('chat_history')->nullable();
            $t->timestamps();
        });
        Schema::create('work_order_technician', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('work_order_id');
            $t->unsignedBigInteger('technician_id');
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
        Schema::create('technician_reviews', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('technician_id');
            $t->unsignedBigInteger('client_id');
            $t->unsignedBigInteger('work_order_id')->nullable();
            $t->unsignedBigInteger('service_id')->nullable();
            $t->decimal('rating_stars', 2, 1)->default(5);
            $t->decimal('rating_time', 2, 1)->default(5);
            $t->text('comment')->nullable();
            $t->timestamp('scheduled_at')->nullable();
            $t->timestamp('arrived_at')->nullable();
            $t->integer('delay_minutes')->nullable();
            $t->timestamps();
        });
        Schema::create('technician_cancellations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('work_order_id')->nullable();
            $t->boolean('rated')->default(false);
            $t->timestamps();
        });
    }

    private function usuario(int $rol, ?int $tenant, string $email): User
    {
        $id = DB::table('users')->insertGetId(['role_id' => $rol, 'tenant_id' => $tenant, 'email' => $email, 'first_name' => 'U' . $rol]);
        return User::withoutGlobalScopes()->find($id);
    }

    private function confirmarReporteUno(): void
    {
        DB::table('work_orders')->where('id', $this->orden)->update(['client_confirmed_at' => now(), 'client_confirmed_by' => $this->cliente->id]);
    }

    // Lo acordado en persona: $1,600 de trabajo menos los $300 de la primera
    private function enviar(array $datos = [])
    {
        Sanctum::actingAs($this->tecnico);
        return $this->postJson("/api/mercado-trabajos/{$this->orden}/segunda-cotizacion", array_merge([
            'descripcion' => 'Cambio de compresor y recarga de gas.',
            'descuento' => 300,
            'desglose' => json_encode(['servicios' => [['descripcion' => 'Cambio de compresor', 'cantidad' => 1, 'precio' => 1600]], 'materiales' => []]),
        ], $datos));
    }

    private function segundaId(): int
    {
        return (int) DB::table('segundas_cotizaciones')->orderByDesc('id')->value('id');
    }

    private function responder(string $accion, array $extra = [])
    {
        Sanctum::actingAs($this->cliente);
        return $this->postJson('/api/segundas-cotizaciones/' . $this->segundaId() . '/responder', array_merge(['accion' => $accion], $extra));
    }

    private function fotoFaseDos(string $etapa): int
    {
        return DB::table('work_reports')->insertGetId([
            'work_order_id' => $this->orden, 'technician_id' => $this->tecnico->id, 'stage' => $etapa,
            'fase' => 2, 'image_url' => 'https://x.test/f.jpg', 'description' => "[{$etapa}] Foto",
        ]);
    }

    public function test_se_habilita_hasta_que_el_cliente_confirma_el_reporte_uno(): void
    {
        $this->enviar()->assertStatus(422)
            ->assertJsonPath('message', 'Podrás enviar la segunda cotización cuando el cliente confirme el primer reporte.');

        $this->confirmarReporteUno();
        $this->enviar()->assertOk()
            ->assertJsonPath('pendiente.precio', 1300)
            ->assertJsonPath('pendiente.descuento', 300)
            ->assertJsonPath('puede_enviar', false);
    }

    public function test_solo_el_tecnico_titular_la_envia_y_solo_el_dueno_la_responde(): void
    {
        $this->confirmarReporteUno();

        Sanctum::actingAs($this->otroTecnico);
        $this->postJson("/api/mercado-trabajos/{$this->orden}/segunda-cotizacion", ['descripcion' => 'Quiero cobrar más'])->assertForbidden();

        $this->enviar()->assertOk();
        $id = $this->segundaId();

        // Ni el propio técnico ni un extraño responden
        foreach ([$this->tecnico, $this->extrano] as $quien) {
            Sanctum::actingAs($quien);
            $this->postJson("/api/segundas-cotizaciones/{$id}/responder", ['accion' => 'aceptar'])->assertForbidden();
        }
        Sanctum::actingAs($this->extrano);
        $this->getJson("/api/mercado-trabajos/{$this->orden}/segunda-cotizacion")->assertForbidden();
        $this->assertSame('pending', DB::table('segundas_cotizaciones')->value('status'));
    }

    public function test_rechazada_el_tecnico_la_corrige_y_la_reenvia(): void
    {
        $this->confirmarReporteUno();
        $this->enviar()->assertOk();
        $this->responder('rechazar', ['motivo' => 'Quedamos en 1,200'])->assertOk();

        Sanctum::actingAs($this->tecnico);
        $this->getJson("/api/mercado-trabajos/{$this->orden}/segunda-cotizacion")
            ->assertJsonPath('puede_enviar', true)
            ->assertJsonPath('versiones.0.motivo_rechazo', 'Quedamos en 1,200');

        $this->enviar(['descuento' => 400])->assertOk()
            ->assertJsonPath('pendiente.version', 2)
            ->assertJsonPath('pendiente.precio', 1200);
    }

    public function test_aceptada_suma_el_total_y_ya_no_se_envia_otra(): void
    {
        $this->confirmarReporteUno();
        $this->enviar()->assertOk();
        $this->responder('aceptar')->assertOk()
            ->assertJsonPath('total', 1600)
            ->assertJsonPath('aceptada.precio', 1300)
            ->assertJsonPath('reporte.abierto', true);

        $this->assertEquals(300, (float) DB::table('network_quotes')->value('price')); // la primera no cambia
        $this->enviar()->assertStatus(422);
    }

    public function test_el_tecnico_retira_la_pendiente(): void
    {
        $this->confirmarReporteUno();
        $this->enviar()->assertOk();

        $this->postJson('/api/segundas-cotizaciones/' . $this->segundaId() . '/retirar')->assertOk()
            ->assertJsonPath('pendiente', null)
            ->assertJsonPath('puede_enviar', true);
    }

    public function test_el_total_con_descuento_debe_ser_mayor_a_cero(): void
    {
        $this->confirmarReporteUno();
        $this->enviar(['descuento' => 1600])->assertStatus(422);
        $this->enviar(['desglose' => null])->assertStatus(422);
    }

    public function test_reporte_dos_fotos_envio_y_confirmacion(): void
    {
        $this->confirmarReporteUno();
        $this->enviar()->assertOk();
        $foto = $this->fotoFaseDos('antes');

        // Sin aceptar, las fotos de fase 2 no se tocan
        Sanctum::actingAs($this->tecnico);
        $this->putJson("/api/reportes/{$foto}", ['description' => '[ANTES] Otra'])->assertForbidden();

        $this->responder('aceptar')->assertOk();

        // Aceptada: la orden sigue "Listo" pero el reporte 2 está abierto
        Sanctum::actingAs($this->tecnico);
        $this->putJson("/api/reportes/{$foto}", ['description' => '[ANTES] Otra'])->assertOk();
        // Las fotos del reporte 1 siguen cerradas
        $fotoUno = DB::table('work_reports')->insertGetId(['work_order_id' => $this->orden, 'technician_id' => $this->tecnico->id, 'stage' => 'antes', 'image_url' => 'u', 'description' => 'x']);
        $this->deleteJson("/api/reportes/{$fotoUno}")->assertForbidden();

        // Falta el después
        $this->postJson("/api/mercado-trabajos/{$this->orden}/segunda-cotizacion/enviar-reporte")->assertStatus(422);
        $this->fotoFaseDos('despues');
        $this->postJson("/api/mercado-trabajos/{$this->orden}/segunda-cotizacion/enviar-reporte")->assertOk()
            ->assertJsonPath('reporte.abierto', false);

        // Enviado: ya no se modifica
        $this->deleteJson("/api/reportes/{$foto}")->assertForbidden();

        Sanctum::actingAs($this->extrano);
        $this->postJson("/api/mercado-trabajos/{$this->orden}/segunda-cotizacion/confirmar-reporte")->assertForbidden();

        Sanctum::actingAs($this->cliente);
        $this->getJson('/api/red/calificaciones-tecnico/pendientes')->assertJsonCount(1, 'segunda_por_confirmar');
        $this->postJson("/api/mercado-trabajos/{$this->orden}/segunda-cotizacion/confirmar-reporte")->assertOk();
        $this->assertNotNull(DB::table('segundas_cotizaciones')->value('reporte_confirmado_at'));
        $this->getJson('/api/red/calificaciones-tecnico/pendientes')->assertJsonCount(0, 'segunda_por_confirmar');
    }

    public function test_solo_el_dueno_confirma_el_reporte_dos_no_otro_de_su_empresa(): void
    {
        $this->confirmarReporteUno();
        $this->enviar()->assertOk();
        $this->responder('aceptar')->assertOk();
        $this->fotoFaseDos('antes');
        $this->fotoFaseDos('despues');
        Sanctum::actingAs($this->tecnico);
        $this->postJson("/api/mercado-trabajos/{$this->orden}/segunda-cotizacion/enviar-reporte")->assertOk();

        // Otro cliente de la misma empresa: lo ve, pero no lo confirma ni se le pide
        $companero = $this->usuario(4, 15, 'companero@red.mx');
        Sanctum::actingAs($companero);
        $this->getJson("/api/mercado-trabajos/{$this->orden}/segunda-cotizacion")->assertOk()->assertJsonPath('puede_confirmar', false);
        $this->getJson('/api/red/calificaciones-tecnico/pendientes')->assertJsonCount(0, 'segunda_por_confirmar');
        $this->postJson("/api/mercado-trabajos/{$this->orden}/segunda-cotizacion/confirmar-reporte")->assertForbidden();
        $this->assertNull(DB::table('segundas_cotizaciones')->value('reporte_confirmado_at'));

        Sanctum::actingAs($this->cliente);
        $this->getJson("/api/mercado-trabajos/{$this->orden}/segunda-cotizacion")->assertJsonPath('puede_confirmar', true);
        $this->postJson("/api/mercado-trabajos/{$this->orden}/segunda-cotizacion/confirmar-reporte")->assertOk();
    }

    public function test_el_reporte_dos_se_confirma_solo_a_las_48_horas(): void
    {
        $this->confirmarReporteUno();
        $this->enviar()->assertOk();
        $this->responder('aceptar')->assertOk();
        DB::table('segundas_cotizaciones')->update(['reporte_enviado_at' => now()->subHours(49)]);

        Sanctum::actingAs($this->cliente);
        $this->getJson('/api/red/calificaciones-tecnico/pendientes')->assertJsonCount(0, 'segunda_por_confirmar');
        $fila = DB::table('segundas_cotizaciones')->first();
        $this->assertNotNull($fila->reporte_confirmado_at);
        $this->assertNull($fila->reporte_confirmado_por);
    }

    public function test_con_el_reporte_dos_confirmado_el_cliente_actualiza_su_calificacion(): void
    {
        $this->confirmarReporteUno();
        // Calificó tras el reporte 1
        DB::table('technician_reviews')->insert([
            'technician_id' => $this->tecnico->id, 'client_id' => $this->cliente->id, 'work_order_id' => $this->orden,
            'rating_stars' => 3, 'rating_time' => 4, 'created_at' => now()->subDay(), 'updated_at' => now()->subDay(),
        ]);
        $this->enviar()->assertOk();
        $this->responder('aceptar')->assertOk();
        $this->fotoFaseDos('antes');
        $this->fotoFaseDos('despues');
        Sanctum::actingAs($this->tecnico);
        $this->postJson("/api/mercado-trabajos/{$this->orden}/segunda-cotizacion/enviar-reporte")->assertOk();

        Sanctum::actingAs($this->cliente);
        $this->getJson('/api/red/calificaciones-tecnico/pendientes')->assertJsonCount(0, 'actualizar_calificacion');
        $this->postJson("/api/mercado-trabajos/{$this->orden}/segunda-cotizacion/confirmar-reporte")->assertOk();
        $this->getJson('/api/red/calificaciones-tecnico/pendientes')
            ->assertJsonCount(1, 'actualizar_calificacion')
            ->assertJsonPath('actualizar_calificacion.0.calificacion_actual.rating_stars', 3);

        // Al actualizarla (misma reseña) deja de pedirse
        $this->travel(1)->seconds();
        DB::table('technician_reviews')->update(['rating_stars' => 5, 'updated_at' => now()]);
        $this->getJson('/api/red/calificaciones-tecnico/pendientes')->assertJsonCount(0, 'actualizar_calificacion');
        $this->assertSame(1, DB::table('technician_reviews')->count());
    }

    public function test_calificar_exige_sesion_y_ser_el_cliente_del_tecnico_que_atendio(): void
    {
        $datos = ['technician_id' => $this->tecnico->id, 'work_order_id' => $this->orden, 'rating_stars' => 2, 'rating_time' => 2];

        // Sin sesión
        $this->postJson('/api/technician-reviews', $datos)->assertUnauthorized();

        // Un extraño, el propio técnico, o calificar a un técnico que no atendió el trabajo
        Sanctum::actingAs($this->extrano);
        $this->postJson('/api/technician-reviews', $datos)->assertForbidden();
        Sanctum::actingAs($this->tecnico);
        $this->postJson('/api/technician-reviews', $datos)->assertForbidden();
        Sanctum::actingAs($this->cliente);
        $this->postJson('/api/technician-reviews', array_merge($datos, ['technician_id' => $this->otroTecnico->id]))->assertForbidden();
        $this->assertSame(0, DB::table('technician_reviews')->count());

        // El cliente califica y luego actualiza la misma reseña
        $this->postJson('/api/technician-reviews', $datos)->assertCreated();
        $this->postJson('/api/technician-reviews', array_merge($datos, ['rating_stars' => 5]))->assertCreated();
        $this->assertSame(1, DB::table('technician_reviews')->count());
        $this->assertEquals(5, (float) DB::table('technician_reviews')->value('rating_stars'));
        $this->assertSame($this->cliente->id, (int) DB::table('technician_reviews')->value('client_id'));
    }
}
