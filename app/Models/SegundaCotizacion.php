<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Agente Market: segunda cotización de un trabajo (hija de la cotización aceptada).
 * Ver App\Services\SegundaCotizacionRed y la migración 2026_12_02_100000.
 */
class SegundaCotizacion extends Model
{
    protected $table = 'segundas_cotizaciones';

    protected $guarded = [];

    protected $casts = [
        'precio' => 'decimal:2',
        'descuento' => 'decimal:2',
        'con_iva' => 'boolean',
        'desglose' => 'array',
        'fotos' => 'array',
        'respondido_at' => 'datetime',
        'reporte_enviado_at' => 'datetime',
        'reporte_confirmado_at' => 'datetime',
    ];

    public function quote()
    {
        return $this->belongsTo(NetworkQuote::class, 'network_quote_id');
    }
}
