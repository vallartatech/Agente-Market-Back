<?php

namespace Tests\Feature;

use App\Services\Retencion;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

// Registros que crecen solos: accesos al mapa 90 días, notificaciones leídas y sesiones sin usar 60 días
class RetencionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->fail('Estas pruebas solo corren en SQLite en memoria.');
        }

        Schema::create('location_access_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('viewer_id');
            $t->unsignedBigInteger('viewed_user_id')->nullable();
            $t->string('action');
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('notifications', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('type');
            $t->morphs('notifiable');
            $t->text('data');
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
        });
        Schema::create('personal_access_tokens', function (Blueprint $t) {
            $t->id();
            $t->morphs('tokenable');
            $t->string('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
    }

    private function sesion(?int $usadaHaceDias, int $creadaHaceDias): void
    {
        DB::table('personal_access_tokens')->insert([
            'tokenable_type' => 'App\\Models\\User',
            'tokenable_id' => 1,
            'name' => 'AgenteToken',
            'token' => Str::random(64),
            'last_used_at' => $usadaHaceDias === null ? null : now()->subDays($usadaHaceDias),
            'created_at' => now()->subDays($creadaHaceDias),
        ]);
    }

    public function test_borra_las_sesiones_sin_usar_en_mas_de_60_dias(): void
    {
        $this->sesion(61, 300);   // se dejó de usar: se borra
        $this->sesion(10, 300);   // vieja pero en uso: se conserva
        $this->sesion(null, 61);  // nunca se usó y ya pasaron 60 días: se borra
        $this->sesion(null, 5);   // recién creada: se conserva

        $this->assertSame(2, Retencion::sesionesSinUso());
        $this->assertSame(2, DB::table('personal_access_tokens')->count());
    }

    private function acceso(int $diasAtras): void
    {
        DB::table('location_access_logs')->insert(['viewer_id' => 1, 'action' => 'view_team', 'created_at' => now()->subDays($diasAtras)]);
    }

    private function notificacion(?int $leidaHaceDias, int $creadaHaceDias = 200): void
    {
        DB::table('notifications')->insert([
            'id' => (string) Str::uuid(),
            'type' => 'Prueba',
            'notifiable_type' => 'App\\Models\\User',
            'notifiable_id' => 1,
            'data' => '{}',
            'read_at' => $leidaHaceDias === null ? null : now()->subDays($leidaHaceDias),
            'created_at' => now()->subDays($creadaHaceDias),
        ]);
    }

    public function test_borra_los_accesos_al_mapa_de_mas_de_90_dias(): void
    {
        $this->acceso(91);
        $this->acceso(120);
        $this->acceso(89);
        $this->acceso(0);

        $this->assertSame(2, Retencion::accesosMapa());
        $this->assertSame(2, DB::table('location_access_logs')->count());
    }

    public function test_borra_solo_las_notificaciones_leidas_hace_mas_de_60_dias(): void
    {
        $this->notificacion(61);
        $this->notificacion(59);
        $this->notificacion(null);          // sin leer, aunque sea vieja: se conserva
        $this->notificacion(null, 5);

        $this->assertSame(1, Retencion::notificacionesLeidas());
        $this->assertSame(3, DB::table('notifications')->count());
        $this->assertSame(2, DB::table('notifications')->whereNull('read_at')->count());
    }

    public function test_corre_una_sola_vez_al_dia(): void
    {
        $this->acceso(100);
        $this->assertSame(1, Retencion::accesosMapa());

        $this->acceso(100);
        $this->assertSame(0, Retencion::accesosMapa());
        $this->assertSame(1, DB::table('location_access_logs')->count());

        $this->travel(1)->days();
        $this->assertSame(1, Retencion::accesosMapa());
    }

    public function test_si_la_tabla_falla_no_rompe_la_peticion(): void
    {
        Schema::drop('notifications');
        $this->assertSame(0, Retencion::notificacionesLeidas());
    }
}
