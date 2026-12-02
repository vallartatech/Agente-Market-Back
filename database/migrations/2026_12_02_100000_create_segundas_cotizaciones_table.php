<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agente Market: segunda cotización de un trabajo (hija de la cotización aceptada).
 * Se habilita cuando el cliente confirma el reporte 1; técnico y cliente ya la acordaron en persona.
 * Cada reenvío tras un rechazo es una versión nueva; solo una puede quedar aceptada.
 * Aceptada, abre el reporte 2 (fotos con work_reports.fase = 2), que el cliente confirma aparte.
 * Solo agrega una tabla y una columna con valor por defecto; no cambia datos existentes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('segundas_cotizaciones')) {
            Schema::create('segundas_cotizaciones', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('network_quote_id')->index();     // cotización 1 (la madre)
                $table->unsignedBigInteger('work_order_id')->index();
                $table->unsignedBigInteger('technician_id')->index();
                $table->unsignedSmallInteger('version')->default(1);         // 1, 2… cada reenvío tras un rechazo
                $table->decimal('precio', 10, 2);                            // total que paga el cliente por la segunda
                $table->decimal('descuento', 10, 2)->default(0);             // p. ej. lo que ya pagó en la primera
                $table->boolean('con_iva')->default(false);
                $table->text('descripcion');                                  // qué se va a hacer
                $table->json('desglose')->nullable();                         // {servicios:[…], materiales:[…]}
                $table->json('fotos')->nullable();
                $table->string('archivo_url', 500)->nullable();
                $table->string('archivo_nombre', 191)->nullable();
                $table->string('status', 20)->default('pending');             // pending | accepted | rejected | retirado
                $table->text('motivo_rechazo')->nullable();
                $table->unsignedBigInteger('respondido_por')->nullable();
                $table->timestamp('respondido_at')->nullable();
                // Reporte 2 (solo en la aceptada)
                $table->timestamp('reporte_enviado_at')->nullable();
                $table->timestamp('reporte_confirmado_at')->nullable();
                $table->unsignedBigInteger('reporte_confirmado_por')->nullable(); // null = se confirmó solo (48 h)
                $table->timestamps();
            });
        }

        if (Schema::hasTable('work_reports') && !Schema::hasColumn('work_reports', 'fase')) {
            Schema::table('work_reports', function (Blueprint $table) {
                $table->unsignedTinyInteger('fase')->default(1); // 1 = reporte de la cotización 1; 2 = de la segunda
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('segundas_cotizaciones');
        if (Schema::hasTable('work_reports') && Schema::hasColumn('work_reports', 'fase')) {
            Schema::table('work_reports', function (Blueprint $table) {
                $table->dropColumn('fase');
            });
        }
    }
};
