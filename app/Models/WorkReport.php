<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WorkReport extends Model
{
    protected $fillable = [
        'service_id',
        'work_order_id',
        'technician_id',
        'work_order_component_id',
        'stage', // antes | durante | despues | extra | ticket
        'fase',  // 1 = reporte de la cotización 1; 2 = de la segunda cotización (Agente Market)
        'image_url',
        'description',
    ];

    public function service()
    {
        return $this->belongsTo(Service::class);
    }

    public function technician()
    {
        return $this->belongsTo(User::class, 'technician_id');
    }

    public function workOrder()
    {
        return $this->belongsTo(WorkOrder::class);
    }
}
