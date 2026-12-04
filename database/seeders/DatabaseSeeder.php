<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Solo para una base local vacía. En producción no hace nada: el despliegue puede correr
     * los seeders y no debe crear cuentas. El Root local recibe una contraseña al azar
     * (se imprime en la consola) o la de SEED_ROOT_PASSWORD.
     */
    public function run(): void
    {
        if (app()->environment('production')) {
            $this->command?->warn('DatabaseSeeder: en producción no se siembra nada.');
            return;
        }

        DB::table('roles')->insertOrIgnore([
            ['id' => 0, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'created_at' => now(), 'updated_at' => now()],
        ]);

        if (User::withoutGlobalScopes()->where('email', 'root@agente.local')->exists()) {
            return;
        }

        $password = env('SEED_ROOT_PASSWORD') ?: Str::random(20);
        User::create([
            'first_name' => 'Root',
            'last_name' => 'Local',
            'email' => 'root@agente.local',
            'password' => Hash::make($password),
            'role_id' => 0,
            'is_active' => 1,
        ]);
        $this->command?->info("Root local: root@agente.local / {$password}");
    }
}
