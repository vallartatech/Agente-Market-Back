<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Índices para la limpieza diaria de App\Services\Retencion: sin ellos, cada borrado
 * por fecha recorre toda la tabla.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('location_access_logs') && !Schema::hasIndex('location_access_logs', 'location_access_logs_created_at_index')) {
            Schema::table('location_access_logs', fn (Blueprint $t) => $t->index('created_at'));
        }
        if (Schema::hasTable('notifications') && !Schema::hasIndex('notifications', 'notifications_read_at_index')) {
            Schema::table('notifications', fn (Blueprint $t) => $t->index('read_at'));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('location_access_logs', 'location_access_logs_created_at_index')) {
            Schema::table('location_access_logs', fn (Blueprint $t) => $t->dropIndex(['created_at']));
        }
        if (Schema::hasIndex('notifications', 'notifications_read_at_index')) {
            Schema::table('notifications', fn (Blueprint $t) => $t->dropIndex(['read_at']));
        }
    }
};
