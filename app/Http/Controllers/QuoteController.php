<?php

namespace App\Http\Controllers;
use Cloudinary\Cloudinary;
use Illuminate\Http\Request;
use App\Models\Quote;
use App\Models\User;
use App\Models\Service; // Asegúrate de importar el modelo Service
use App\Models\WorkOrder;
use App\Notifications\QuoteStatusUpdated;
use App\Notifications\QuotePaymentReceived;
use App\Notifications\QuotePaymentValidated;
use App\Notifications\QuoteRequoteRequestedNotification;
use App\Notifications\QuoteRecotizadaNotification;

class QuoteController extends Controller
{
    public function store(Request $request)
    {
        try {
            // Normalización inteligente de work_order_id y service_id (soporte para batch_ y reasignación cruzada)
            if ($request->filled('work_order_id')) {
                $val = $request->input('work_order_id');
                if (is_string($val) && str_starts_with($val, 'batch_')) {
                    $batchId = str_replace('batch_', '', $val);
                    $firstOrder = \App\Models\WorkOrder::where('batch_id', $batchId)->first();
                    if ($firstOrder) {
                        $allIds = \App\Models\WorkOrder::where('batch_id', $batchId)->pluck('id')->toArray();
                        $request->merge([
                            'work_order_id' => $firstOrder->id,
                            'related_service_ids' => $request->has('related_service_ids') ? $request->related_service_ids : $allIds,
                            'is_unified_batch' => true
                        ]);
                    } else {
                        $request->merge(['work_order_id' => null]);
                    }
                } elseif (!\App\Models\WorkOrder::where('id', $val)->exists()) {
                    if (\App\Models\Service::where('id', $val)->exists() && !$request->filled('service_id')) {
                        $request->merge([
                            'service_id' => $val,
                            'work_order_id' => null
                        ]);
                    } else {
                        $request->merge(['work_order_id' => null]);
                    }
                }
            }
            if ($request->filled('service_id')) {
                $valServ = $request->input('service_id');
                if (!\App\Models\Service::where('id', $valServ)->exists()) {
                    if (\App\Models\WorkOrder::where('id', $valServ)->exists() && !$request->filled('work_order_id')) {
                        $request->merge([
                            'work_order_id' => $valServ,
                            'service_id' => null
                        ]);
                    } else {
                        $request->merge(['service_id' => null]);
                    }
                }
            }

            // Validamos lo básico
            $request->validate([
                'service_id' => 'nullable|exists:services,id',
                'work_order_id' => 'nullable|exists:work_orders,id',
                'type' => 'required|in:manual,archivo',
            ]);

            $user = auth('sanctum')->user() ?: auth()->user();
            $quote = new Quote();
            $quote->service_id = $request->service_id;
            $quote->work_order_id = $request->work_order_id;
            $quote->type = $request->type;

            // Orden con varios equipos: cada cotización es de un equipo. La que se genera
            // sobre otra (cotización final del admin, recotización) hereda el equipo de la original.
            if ($quote->work_order_id) {
                $componenteId = $request->input('work_order_component_id');
                if (!$componenteId && $request->parent_id) {
                    $componenteId = optional(Quote::withoutGlobalScopes()->find($request->parent_id))->work_order_component_id;
                }
                if ($componenteId) {
                    $elemento = \App\Models\WorkOrderComponent::where('work_order_id', $quote->work_order_id)->find((int) $componenteId);
                    if (!$elemento) {
                        return response()->json(['error' => 'El equipo no pertenece a este trabajo.'], 422);
                    }
                    if ($elemento->estado === 'no_aceptado') {
                        return response()->json(['error' => 'El cliente no contrató este equipo; ya no se puede cotizar.'], 422);
                    }
                    // La cotización para el cliente (la genera el admin) solo de los equipos marcados en el carrito
                    if ($user && (int) $user->role_id === 0
                        && \App\Models\WorkOrderComponent::where('work_order_id', $quote->work_order_id)->count() >= 2
                        && $elemento->estado !== 'aceptado') {
                        return response()->json(['error' => 'Primero marca este equipo en el carrito del trabajo; después se genera su cotización para el cliente.'], 422);
                    }
                    $quote->work_order_component_id = $elemento->id;
                }
            }

            if ($request->has('related_service_ids')) {
                $relatedIds = is_string($request->related_service_ids) ? json_decode($request->related_service_ids, true) : $request->related_service_ids;
                $quote->related_service_ids = is_array($relatedIds) ? $relatedIds : null;
            }
            if ($request->has('is_unified_batch')) {
                $quote->is_unified_batch = filter_var($request->is_unified_batch, FILTER_VALIDATE_BOOLEAN);
            }

            $quote->status = 'Pendiente';
            $quote->created_by_role = 'Admin';

            // Si es manual, guardamos los textos
            if ($request->type === 'manual') {
                $quote->concept = is_string($request->concept) ? json_decode($request->concept, true) : $request->concept;
                $quote->estimated_amount = $request->estimated_amount;
                $quote->validity_days = $request->validity_days ?? 15;
                $quote->observations = $request->observations;
                $quote->internal_observations = $request->internal_observations;

                if ($request->hasFile('evidence_photo')) {
                    $cloudinary = new Cloudinary(env('CLOUDINARY_URL') ?: config('cloudinary.cloud_url'));
                    $respuestaNube = $cloudinary->uploadApi()->upload($request->file('evidence_photo')->getRealPath(), [
                        'folder' => 'cotizaciones_evidence'
                    ]);
                    $quote->evidence_photo_path = $respuestaNube['secure_url'];
                }
            }
            // Si es archivo, subimos el documento
            else {
                if ($request->hasFile('file')) {
                    $cloudinary = new Cloudinary(env('CLOUDINARY_URL') ?: config('cloudinary.cloud_url'));

                    $respuestaNube = $cloudinary->uploadApi()->upload($request->file('file')->getRealPath(), [
                        'folder' => 'cotizaciones_pdf',
                        'resource_type' => 'raw'
                    ]);

                    $quote->file_path = $respuestaNube['secure_url'];
                } else {
                    return response()->json(['error' => 'No se adjuntó ningún archivo'], 400);
                }
            }

            $quote->save();

            // Si se está basando en otra cotización (parent_id), marcamos la original como Recotizada / Procesada
            if ($request->parent_id) {
                $quote->parent_id = $request->parent_id;
                $parent = Quote::find($request->parent_id);
                if ($parent) {
                    $parent->status = 'Recotizada';
                    $parent->save();
                    if (!$quote->tenant_id && $parent->tenant_id) {
                        $quote->tenant_id = $parent->tenant_id;
                    }
                }
            }

            // Solo notificar al cliente si la crea Root
            if ($user && (int) $user->role_id === 0) {
                // Intentamos obtener el usuario del cliente desde Servicio o desde Orden de Trabajo
                $quote->load(['service.property.client', 'workOrder.property.client']);

                $cliente = $quote->service->property->client ?? $quote->workOrder->property->client ?? null;

                if ($cliente && $cliente->user_id) {
                    $clienteUser = User::find($cliente->user_id);
                    if ($clienteUser) {
                        if ($request->parent_id) {
                            \Illuminate\Support\Facades\Notification::send(\App\Services\AccesoPropiedad::conInvitados($clienteUser, \App\Services\AccesoPropiedad::propiedadDeCotizacion($quote)), new \App\Notifications\QuoteRecotizadaNotification($quote));
                        } else {
                            \Illuminate\Support\Facades\Notification::send(\App\Services\AccesoPropiedad::conInvitados($clienteUser, \App\Services\AccesoPropiedad::propiedadDeCotizacion($quote)), new \App\Notifications\NewQuoteAvailable($quote));
                        }
                    }
                }
            }

            return response()->json(['message' => 'Cotización guardada exitosamente', 'quote' => $quote], 201);

        } catch (\Exception $e) {
            return response()->json(['error' => 'Error al guardar: ' . $e->getMessage()], 500);
        }
    }

    public function update(Request $request, $id)
    {
        try {
            $originalQuote = Quote::findOrFail($id);
            $user = auth('sanctum')->user() ?: auth()->user();
            $isAdmin = $user && (int) $user->role_id === 0;

            // Si es un Admin editando la cotización de un técnico (y la original no es ya un borrador),
            // creamos una nueva cotización y vinculamos la original como 'Borrador Técnico'.
            if ($isAdmin && $originalQuote->created_by_role === 'Técnico' && $originalQuote->status !== 'Borrador Técnico') {
                $quote = new Quote();
                $quote->parent_id = $originalQuote->id;
                $quote->service_id = $originalQuote->service_id;
                $quote->work_order_id = $originalQuote->work_order_id;
                $quote->created_by_role = 'Admin';
                $quote->status = 'Pendiente'; // Lista para el cliente

                $originalQuote->status = 'Borrador Técnico';
                $originalQuote->save();
            } else {
                $quote = $originalQuote;
                $quote->status = 'Pendiente';
            }

            $quote->type = $request->type;

            if ($request->type === 'manual') {
                $quote->concept = is_string($request->concept) ? json_decode($request->concept, true) : $request->concept;
                $quote->estimated_amount = $request->estimated_amount;
                $quote->validity_days = $request->validity_days ?? 15;

                if ($request->has('observations')) {
                    $quote->observations = $request->observations;
                }

                if ($request->has('internal_observations')) {
                    $quote->internal_observations = $request->internal_observations;
                }

                if ($request->hasFile('evidence_photo')) {
                    $cloudinary = new Cloudinary(env('CLOUDINARY_URL') ?: config('cloudinary.cloud_url'));
                    $respuestaNube = $cloudinary->uploadApi()->upload($request->file('evidence_photo')->getRealPath(), [
                        'folder' => 'cotizaciones_evidence'
                    ]);
                    $quote->evidence_photo_path = $respuestaNube['secure_url'];
                }
            } else {
                if ($request->hasFile('file')) {
                    $cloudinary = new Cloudinary(env('CLOUDINARY_URL') ?: config('cloudinary.cloud_url'));
                    $respuestaNube = $cloudinary->uploadApi()->upload($request->file('file')->getRealPath(), [
                        'folder' => 'cotizaciones_pdf',
                        'resource_type' => 'raw'
                    ]);
                    $quote->file_path = $respuestaNube['secure_url'];
                }
            }

            $quote->save();

            // Notificar al cliente si edita el Admin
            if ($user && (int) $user->role_id === 0) {
                $quote->load(['service.property.client', 'workOrder.property.client']);
                $cliente = $quote->service->property->client ?? $quote->workOrder->property->client ?? null;
                if ($cliente && $cliente->user_id) {
                    $clienteUser = User::find($cliente->user_id);
                    if ($clienteUser) {
                        if ($request->parent_id) {
                            \Illuminate\Support\Facades\Notification::send(\App\Services\AccesoPropiedad::conInvitados($clienteUser, \App\Services\AccesoPropiedad::propiedadDeCotizacion($quote)), new \App\Notifications\QuoteRecotizadaNotification($quote));
                        } else {
                            \Illuminate\Support\Facades\Notification::send(\App\Services\AccesoPropiedad::conInvitados($clienteUser, \App\Services\AccesoPropiedad::propiedadDeCotizacion($quote)), new \App\Notifications\NewQuoteAvailable($quote));
                        }
                    }
                }
            }

            return response()->json(['message' => 'Cotización actualizada y reenviada', 'quote' => $quote], 200);

        } catch (\Exception $e) {
            return response()->json(['error' => 'Error al actualizar: ' . $e->getMessage()], 500);
        }
    }

    public function index()
    {
        try {
            $user = auth('sanctum')->user() ?: auth()->user();

            // Cargamos relaciones para soportar ambos flujos (Services y WorkOrders)
            $quotesQuery = Quote::with([
                'service.property.client',
                'service.technician',
                'service.technicians',
                'workOrder.property.client',
                'workOrder.tecnico',
                'workOrder.technicians',
                'cashConfirmedBy'
            ]);

            if ($user && $user->role_id === 4) {
                // Cliente del Mercado: solo ve cotizaciones de su empresa (o de propiedades de su empresa)
                // y las de propiedades que le compartieron (las usa como dueño)
                $compartidas = \App\Services\AccesoPropiedad::compartidasCon($user);
                if (empty($user->tenant_id) && empty($compartidas)) {
                    // Sin tenant ni compartidas: tenant_id NULL devolvería las de todo Agente Solutions
                    $quotesQuery = $quotesQuery->whereRaw('1 = 0');
                } else {
                    $quotesQuery = $quotesQuery->withoutGlobalScope(\App\Models\Scopes\TenantScope::class)->where(function ($q) use ($user, $compartidas) {
                        if (!empty($user->tenant_id)) {
                            $q->where('tenant_id', $user->tenant_id)
                                ->orWhereHas('service.property', function ($query) use ($user) {
                                    $query->where('tenant_id', $user->tenant_id);
                                })->orWhereHas('workOrder.property', function ($query) use ($user) {
                                    $query->where('tenant_id', $user->tenant_id);
                                });
                        }
                        $q->orWhereHas('workOrder', function ($query) use ($compartidas) {
                            $query->withoutGlobalScopes()->whereIn('property_id', $compartidas);
                        })->orWhereHas('service', function ($query) use ($compartidas) {
                            $query->withoutGlobalScopes()->whereIn('property_id', $compartidas);
                        });
                    });
                }
            } elseif ($user && \App\Services\RolesRed::esTecnico($user->role_id) && empty($user->tenant_id)) {
                // Técnico de la red sin empresa: el TenantScope no lo filtra (veía todas las cotizaciones internas).
                // Solo las de los trabajos donde él es el técnico.
                $quotesQuery = $quotesQuery->where(function ($q) use ($user) {
                    $q->whereHas('service', function ($s) use ($user) {
                        $s->withoutGlobalScopes()->where(function ($w) use ($user) {
                            $w->where('assigned_to', $user->id)
                              ->orWhereHas('technicians', fn ($t) => $t->where('users.id', $user->id));
                        });
                    })->orWhereHas('workOrder', function ($o) use ($user) {
                        $o->withoutGlobalScopes()->where(function ($w) use ($user) {
                            $w->where('tecnico_id', $user->id)
                              ->orWhereHas('technicians', fn ($t) => $t->where('users.id', $user->id));
                        });
                    });
                });
            } elseif ($user && $user->role_id !== 0 && $user->tenant_id) {
                $quotesQuery = $quotesQuery->where(function ($q) use ($user) {
                    $q->where('tenant_id', $user->tenant_id)
                        ->orWhereHas('service.property', function ($query) use ($user) {
                            $query->where('tenant_id', $user->tenant_id);
                        })->orWhereHas('workOrder.property', function ($query) use ($user) {
                            $query->where('tenant_id', $user->tenant_id);
                        });
                });
            }

            $quotes = $quotesQuery->orderBy('created_at', 'desc')
                ->get()
                ->map(function ($quote) use ($user) {
                    // Obtenemos el cliente y técnico de la relación que esté disponible
                    $wo = $quote->workOrder;
                    $serv = $quote->service;
                    $prop = $serv?->property ?? $wo?->property ?? null;
                    if (!$prop && $quote->property_id) {
                        $prop = \App\Models\Property::find($quote->property_id);
                    }

                    $client = $prop?->client ?? $serv?->property?->client ?? $wo?->property?->client ?? null;
                    if (!$client && $prop && $prop->client_id) {
                        $client = \App\Models\Client::find($prop->client_id);
                    }
                    if (!$client && $user && (int) $user->role_id === 4) {
                        $client = \App\Models\Client::where('user_id', $user->id)->orWhere('email', $user->email)->first();
                    }

                    $tecnicoModel = $quote->service?->technician ?? $quote->workOrder?->tecnico ?? ($quote->service?->technicians?->first() ?? $quote->workOrder?->technicians?->first() ?? null);

                    // Evidencias del reporte
                    $evidencias = [];
                    if ($wo?->evidence_path) $evidencias[] = str_starts_with($wo->evidence_path, 'http') ? $wo->evidence_path : asset('storage/' . ltrim($wo->evidence_path, '/'));
                    if ($wo?->evidence_path_2) $evidencias[] = str_starts_with($wo->evidence_path_2, 'http') ? $wo->evidence_path_2 : asset('storage/' . ltrim($wo->evidence_path_2, '/'));
                    if ($serv?->evidence_path) $evidencias[] = str_starts_with($serv->evidence_path, 'http') ? $serv->evidence_path : asset('storage/' . ltrim($serv->evidence_path, '/'));
                    if ($quote->evidence_photo_path) $evidencias[] = str_starts_with($quote->evidence_photo_path, 'http') ? $quote->evidence_photo_path : asset('storage/' . ltrim($quote->evidence_photo_path, '/'));

                    // Limpiar descripción de etiquetas de lote si existen
                    $descLimpia = $wo?->description ?? $serv?->description ?? $quote->observations ?? '';
                    if (is_string($descLimpia)) {
                        $descLimpia = preg_replace('/\[LOTE-[A-Z0-9]+\]\s*(\(\d+\/\d+\))?\s*/i', '', $descLimpia);
                        if (str_contains($descLimpia, '[EQUIPO AFECTADO]:')) {
                            $partes = explode('[EQUIPO AFECTADO]:', $descLimpia);
                            $descLimpia = trim($partes[0]);
                        }
                    }

                    // Problemas relacionados si es lote
                    $problemasLote = [];
                    if ($quote->is_unified_batch || !empty($quote->related_service_ids)) {
                        $relatedIds = is_array($quote->related_service_ids) ? $quote->related_service_ids : (is_string($quote->related_service_ids) ? json_decode($quote->related_service_ids, true) : []);
                        if (!empty($relatedIds)) {
                            $relatedWos = \App\Models\WorkOrder::whereIn('id', $relatedIds)->get();
                            foreach ($relatedWos as $rwo) {
                                $rEvidencias = [];
                                if ($rwo->evidence_path) $rEvidencias[] = str_starts_with($rwo->evidence_path, 'http') ? $rwo->evidence_path : asset('storage/' . ltrim($rwo->evidence_path, '/'));
                                if ($rwo->evidence_path_2) $rEvidencias[] = str_starts_with($rwo->evidence_path_2, 'http') ? $rwo->evidence_path_2 : asset('storage/' . ltrim($rwo->evidence_path_2, '/'));
                                $problemasLote[] = [
                                    'id' => $rwo->id,
                                    'tipo' => $rwo->type,
                                    'zona' => $rwo->zone,
                                    'equipo' => $rwo->equipment ?: 'General',
                                    'descripcion' => $rwo->description,
                                    'evidencias' => $rEvidencias
                                ];
                            }
                        }
                    }

                    $fotoFachada = $prop?->facade_photo_path ?? null;
                    if ($fotoFachada && !str_starts_with($fotoFachada, 'http')) {
                        $fotoFachada = asset('storage/' . ltrim($fotoFachada, '/'));
                    }

                    $scheduledFormatted = $wo?->scheduled_at ? $wo->scheduled_at->format('d/m/Y') : ($serv?->scheduled_start ? date('d/m/Y', strtotime($serv->scheduled_start)) : ($quote->created_at ? $quote->created_at->format('d/m/Y') : 'Pendiente'));

                    $clienteNombre = $client?->name ?? ($user && (int) $user->role_id === 4 ? trim($user->first_name . ' ' . $user->last_name) : 'Sin Cliente');

                    return [
                        'id' => $quote->id,
                        'property_id' => $quote->property_id ?? $prop?->id ?? null,
                        'service_id' => $quote->service_id,
                        'work_order_id' => $quote->work_order_id,
                        // Equipo al que corresponde (órdenes con varios equipos: una cotización por equipo)
                        'work_order_component_id' => $quote->work_order_component_id,
                        // Para la pantalla de Cotizaciones: si el carrito ya se cerró y si este equipo se contrató
                        'equipo_estado' => $quote->work_order_component_id
                            ? \App\Models\WorkOrderComponent::whereKey($quote->work_order_component_id)->value('estado')
                            : null,
                        'carrito_finalizado' => $quote->work_order_component_id && $wo ? (bool) $wo->carrito_finalizado_at : null,
                        'folio' => (function () use ($quote) {
                            $baseId = $quote->parent_id ?? $quote->id;
                            $suffix = '';
                            if ($quote->parent_id) {
                                $childrenCount = \App\Models\Quote::where('parent_id', $quote->parent_id)
                                    ->where('id', '<=', $quote->id)
                                    ->count();
                                $suffix = '-' . chr(64 + $childrenCount); // A, B, C...
                            }
                            return 'COT-' . str_pad($baseId, 3, '0', STR_PAD_LEFT) . $suffix;
                        })(),
                        'cliente' => $clienteNombre,
                        'cliente_nombre' => $clienteNombre,
                        'cliente_id' => $client->id ?? null,
                        'cliente_user_id' => $client->user_id ?? null,
                        'cliente_telefono' => $client?->phone ?? ($user && (int) $user->role_id === 4 ? ($user->phone_number ?? '') : ''),
                        'cliente_email' => $client?->email ?? ($user && (int) $user->role_id === 4 ? $user->email : ''),
                        'cliente_tipo_propiedad' => strtoupper($prop?->type ?? 'CASA'),
                        'tecnico' => $tecnicoModel ? ($tecnicoModel->first_name . ' ' . $tecnicoModel->last_name) : 'Sin Técnico',
                        'tecnico_id' => $tecnicoModel->id ?? null,
                        'tecnico_user_id' => $tecnicoModel->id ?? null,
                        'tecnico_telefono' => $tecnicoModel?->phone_number ?? $tecnicoModel?->phone ?? null,
                        'propiedad_nombre' => $prop?->property_name ?? 'Propiedad de Cliente',
                        'propiedad_direccion' => $prop?->address ?? 'Dirección no especificada',
                        'propiedad_curp' => $prop?->custom_curp ?? ($prop ? "PROP-{$prop->id}" : "COT-{$quote->id}"),
                        'propiedad_coordenadas' => $prop?->coordinates ?? null,
                        'propiedad_foto' => $fotoFachada,
                        'foto_fachada' => $fotoFachada,
                        'tipo_falla' => $wo?->type ?? $serv?->service_type ?? $serv?->title ?? 'Mantenimiento General',
                        'zona' => $wo?->zone ?? $serv?->zone ?? 'Área de la propiedad',
                        'equipo' => $wo?->equipment ?? $serv?->equipment ?? 'General',
                        'descripcion_problema' => $descLimpia,
                        'evidencias' => $evidencias,
                        'problemas_lote' => $problemasLote,
                        'prioridad' => $wo?->priority ?? 'Normal',
                        'batch_id' => $wo?->batch_id ?? null,
                        'scheduled_at' => $scheduledFormatted,
                        // Fecha y hora real del trabajo (técnico asignado) para precargar la asignación
                        'programado_en' => $serv?->scheduled_start
                            ? date('Y-m-d H:i:s', strtotime($serv->scheduled_start))
                            : ($wo?->scheduled_at ? $wo->scheduled_at->format('Y-m-d H:i:s') : null),
                        'fecha' => $quote->created_at ? $quote->created_at->format('Y-m-d') : '---',
                        'created_at' => $quote->created_at,
                        'total' => $quote->estimated_amount ?? 0,
                        'estimated_amount' => $quote->estimated_amount ?? 0,
                        'status' => $quote->status,
                        'type' => $quote->type,
                        'concept' => $quote->concept,
                        'observations' => $quote->observations,
                        'internal_observations' => ($user && (int) $user->role_id !== 4) ? ($quote->internal_observations ?? null) : null,
                        'created_by_role' => $quote->created_by_role ?? 'Admin',
                        'parent_id' => $quote->parent_id ?? null,
                        'archivo_url' => $quote->file_path ? (str_starts_with($quote->file_path, 'http') ? $quote->file_path : asset('storage/' . ltrim($quote->file_path, '/'))) : null,
                        'evidence_photo_path' => $quote->evidence_photo_path,
                        'payment_receipt_path' => $quote->payment_receipt_path,
                        'payment_status' => $quote->payment_status,
                        'mp_payment_data' => $quote->mp_payment_data,
                        'advance_paid' => $quote->advance_paid,
                        'remaining_paid' => $quote->remaining_paid,
                        'advance_amount' => $quote->advance_amount,
                        'remaining_amount' => $quote->remaining_amount,
                        'advance_paid_at' => $quote->advance_paid_at,
                        'remaining_paid_at' => $quote->remaining_paid_at,
                        'cash_requested' => $quote->cash_requested,
                        'cash_confirmed' => $quote->cash_confirmed,
                        'cash_confirmed_at' => $quote->cash_confirmed_at,
                        'cash_confirmed_by' => $quote->cash_confirmed_by,
                        'cash_confirmed_by_name' => $quote->cash_confirmed_by_name,
                        'cash_amount_type' => $quote->cash_amount_type,
                        'cash_timing' => $quote->cash_timing,
                        'chat_history' => $quote->chat_history,
                        'validity_days' => $quote->validity_days ?? 15,
                        'recotizacion_solicitada' => ($quote->status === 'Pendiente de recotización'),
                    ];
                });

            // Cargar Cotizaciones de la Red (NetworkQuotes)
            try {
                $networkQuotesQuery = \App\Models\NetworkQuote::withoutGlobalScopes()
                    ->with([
                        'workOrder' => function ($q) {
                            $q->withoutGlobalScopes()->with([
                                'property' => function ($qp) {
                                    $qp->withoutGlobalScopes()->with('client'); }
                            ]);
                        },
                        'technician' => function ($q) {
                            $q->withoutGlobalScopes(); }
                    ]);

                if ($user) {
                    // Cada técnico ve solo sus cotizaciones (antes el 6 y el 7 veían las de todos)
                    if (\App\Services\RolesRed::esCualquierTecnico($user->role_id)) {
                        $networkQuotesQuery->where('technician_id', $user->id);
                    } elseif (in_array((int) $user->role_id, [4], true)) {
                        // Las de su empresa (rol 4 con tenant), las de sus propiedades y las de propiedades
                        // que le compartieron (las usa como dueño). Sin tenant no se filtra por tenant NULL.
                        $compartidas = \App\Services\AccesoPropiedad::compartidasCon($user);
                        $networkQuotesQuery->where(function ($w) use ($user, $compartidas) {
                            // Cliente particular (4): las órdenes de su empresa
                            if ((int) $user->role_id === 4 && !empty($user->tenant_id)) {
                                $w->whereHas('workOrder', function ($q) use ($user) {
                                    $q->withoutGlobalScopes()->where('tenant_id', $user->tenant_id);
                                });
                            }
                            $w->orWhereHas('workOrder.property.client', function ($q) use ($user) {
                                $q->withoutGlobalScopes()->where(function ($c) use ($user) {
                                    $c->where('user_id', $user->id)->orWhere('email', $user->email);
                                });
                            })->orWhereHas('workOrder', function ($q) use ($compartidas) {
                                $q->withoutGlobalScopes()->whereIn('property_id', $compartidas);
                            });
                        });
                    }
                }

                $networkQuotes = $networkQuotesQuery->orderBy('created_at', 'desc')->get()->map(function ($nq) use ($user) {
                    $wo = $nq->workOrder;
                    $prop = $wo?->property;
                    $client = $prop?->client;
                    $clientName = $client ? (trim($client->first_name . ' ' . $client->last_name) ?: $client->name) : ($wo?->owner_name ?? ($user && (int) $user->role_id === 4 ? trim($user->first_name . ' ' . $user->last_name) : 'Cliente de la Red'));
                    $propName = $prop?->property_name ?: 'Propiedad en Red';
                    $propAddress = $prop?->address ?: 'Dirección no especificada';
                    $techName = $nq->technician ? trim($nq->technician->first_name . ' ' . $nq->technician->last_name) : 'Técnico de la Red';

                    $statusMapped = match ($nq->status) {
                        'accepted' => 'Aprobado',
                        'rejected' => 'Rechazado',
                        default => 'Por Pagar'
                    };

                    $tipoFalla = $wo?->type ?: 'Mantenimiento en Red';
                    $equipo = $wo?->equipment ?: 'otro';
                    $zona = $wo?->zone ?: 'General';
                    $descLimpia = $wo?->description ?: ($nq->message ?: 'Trabajo publicado en la Red');
                
                    $rEvidencias = [];
                    if ($wo?->evidence_path) $rEvidencias[] = str_starts_with($wo->evidence_path, 'http') ? $wo->evidence_path : asset('storage/' . ltrim($wo->evidence_path, '/'));
                    if ($wo?->evidence_path_2) $rEvidencias[] = str_starts_with($wo->evidence_path_2, 'http') ? $wo->evidence_path_2 : asset('storage/' . ltrim($wo->evidence_path_2, '/'));

                    $fotoFachada = $prop?->facade_photo_path ?: ($wo?->evidence_path ?: $wo?->evidence_path_2);
                    if ($fotoFachada && !str_starts_with($fotoFachada, 'http')) {
                        $fotoFachada = asset('storage/' . ltrim($fotoFachada, '/'));
                    }

                    $conceptTitle = $wo ? ($wo->type . ($wo->equipment ? ' - ' . $wo->equipment : '')) : 'Trabajo de la Red';

                    return [
                        'id' => 'net_' . $nq->id,
                        'network_quote_id' => $nq->id,
                        'is_network_quote' => true,
                        'property_id' => $wo?->property_id,
                        'service_id' => null,
                        'work_order_id' => $nq->work_order_id,
                        'folio' => 'RED-' . str_pad($nq->id, 3, '0', STR_PAD_LEFT),
                        'cliente' => $clientName ?: 'Cliente de la Red',
                        'cliente_nombre' => $clientName ?: 'Cliente de la Red',
                        'cliente_id' => $client?->id,
                        'cliente_user_id' => $client?->user_id,
                        'cliente_telefono' => $client?->phone ?? ($user && (int) $user->role_id === 4 ? ($user->phone_number ?? '') : ''),
                        'cliente_email' => $client?->email ?? ($user && (int) $user->role_id === 4 ? $user->email : ''),
                        'cliente_tipo_propiedad' => strtoupper($prop?->type ?? 'CASA'),
                        'tecnico' => $techName,
                        'tecnico_id' => $nq->technician_id,
                        'tecnico_user_id' => $nq->technician_id,
                        'propiedad_nombre' => $propName,
                        'propiedad_direccion' => $propAddress,
                        'propiedad_curp' => $prop?->custom_curp ?: "RED-{$nq->id}",
                        'propiedad_coordenadas' => $prop?->coordinates ?? null,
                        'propiedad_foto' => $fotoFachada,
                        'foto_fachada' => $fotoFachada,
                        'tipo_falla' => $tipoFalla,
                        'zona' => $zona,
                        'equipo' => $equipo,
                        'descripcion_problema' => $descLimpia,
                        'evidencias' => $rEvidencias,
                        'problemas_lote' => [],
                        'prioridad' => $wo?->priority ?? 'Normal',
                        'scheduled_at' => $wo?->scheduled_at ? $wo->scheduled_at->format('d/m/Y') : ($nq->created_at ? $nq->created_at->format('d/m/Y') : 'Pendiente'),
                        'fecha' => $nq->created_at ? $nq->created_at->format('Y-m-d') : date('Y-m-d'),
                        'created_at' => $nq->created_at,
                        'total' => (float) $nq->price,
                        'estimated_amount' => (float) $nq->price,
                        'status' => $statusMapped,
                        'network_status' => $nq->status,
                        'type' => 'manual',
                        'concept' => json_encode([
                            'conceptos' => [
                                [
                                    'descripcion' => $conceptTitle,
                                    'cantidad' => 1,
                                    'precio_u' => (float) $nq->price,
                                    'precio' => (float) $nq->price
                                ]
                            ],
                            'materiales' => []
                        ]),
                        'observations' => $nq->message ?: ($wo?->description ?? 'Cotización enviada en la Red de Trabajos'),
                        'created_by_role' => 'Técnico de la Red',
                        'payment_status' => $nq->status === 'accepted' ? 'Pagado' : 'Pendiente',
                        'chat_history' => $nq->chat_history ?? [],
                    ];
                });

                $quotes = $quotes->concat($networkQuotes);
            } catch (\Throwable $netErr) {
                \Log::warning("Error cargando network quotes en QuoteController: " . $netErr->getMessage());
            }

            return response()->json($quotes, 200);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Error al cargar cotizaciones: ' . $e->getMessage()], 500);
        }
    }

    public function updateStatus(Request $request, $id)
    {
        try {
            $request->validate([
                'status' => 'required|in:Aprobado,Rechazado',
                'rejection_reason' => 'nullable|string'
            ]);

            $quote = \App\Services\AccesoPropiedad::cotizacion($id);
            $quote->status = $request->status;

            if ($request->status === 'Rechazado' && $request->filled('rejection_reason')) {
                $quote->observations = $quote->observations . "\n\n[MOTIVO RECHAZO]: " . $request->rejection_reason;
            }

            // --- LÓGICA DE FLUJO: SI SE APRUEBA, ACTIVAMOS LOS SERVICIOS ---
            if ($request->status === 'Aprobado') {
                $serviceIds = [];
                if ($quote->service_id)
                    $serviceIds[] = $quote->service_id;
                if (is_array($quote->related_service_ids))
                    $serviceIds = array_unique(array_merge($serviceIds, $quote->related_service_ids));
                foreach ($serviceIds as $sId) {
                    $s = Service::find($sId);
                    if ($s) {
                        $s->update([
                            'status' => 'Pendiente de Pago',
                            'quote_approved' => true
                        ]);
                    }
                }
            }

            $quote->save();

            // Notificar admins
            $clientName = $quote->service->property->client->name ?? 'Cliente desconocido';
            $admins = User::where('role_id', 0)->get();
            foreach ($admins as $admin) {
                $admin->notify(new QuoteStatusUpdated($quote, $clientName));
            }

            return response()->json(['message' => 'Estado actualizado y servicio vinculado', 'quote' => $quote], 200);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Error al actualizar: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Nuevo método para que el técnico confirme el check-list
     */
    public function confirmMaterials($serviceId)
    {
        try {
            $service = Service::findOrFail($serviceId);

            $service->update([
                'materials_checked' => true
            ]);

            return response()->json([
                'message' => 'Check-list de materiales confirmado',
                'materials_checked' => true
            ], 200);

        } catch (\Exception $e) {
            return response()->json(['error' => 'Error al confirmar materiales: ' . $e->getMessage()], 500);
        }
    }

    public function updateObservations(Request $request, $id)
    {
        $quote = Quote::findOrFail($id);
        // Tu tabla usa 'observations'
        $quote->observations = $request->input('observaciones');
        $quote->save();

        return response()->json(['message' => 'Observaciones guardadas']);
    }

    public function finalizarCotizacion(Request $request, $id)
    {
        $quote = \App\Models\Quote::findOrFail($id);

        try {
            // Si viene un archivo PDF, usamos la "Opción Nuclear"
            if ($request->hasFile('pdf')) {
                // Instanciamos Cloudinary directamente con tu clave (igual que en ImageController)
                $cloudinary = new Cloudinary(env('CLOUDINARY_URL') ?: config('cloudinary.cloud_url'));

                // Subimos el archivo a la carpeta 'cotizaciones_pdf'
                // NOTA CRÍTICA: Se usa resource_type => 'raw' para PDFs para evitar el error 401 de Cloudinary
                $respuestaNube = $cloudinary->uploadApi()->upload($request->file('pdf')->getRealPath(), [
                    'folder' => 'cotizaciones_pdf',
                    'resource_type' => 'raw'
                ]);

                // Guardamos la URL segura
                $quote->file_path = $respuestaNube['secure_url'];
            }

            // Guardamos las observaciones
            $quote->observations = $request->input('observaciones');

            // Opcional: Cambiar estado (ej. de 'Pendiente' a 'Aprobado' o 'En Proceso')
            // $quote->status = 'En Proceso';

            $quote->save();

            return response()->json([
                'message' => 'Cotización generada y guardada correctamente',
                'url' => $quote->file_path
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Error interno al subir PDF: ' . $e->getMessage(),
                'archivo' => $e->getFile(),
                'linea' => $e->getLine()
            ], 500);
        }
    }
    public function addMessage(Request $request, $id)
    {
        try {
            $request->validate([
                'message' => 'required|string',
            ]);

            if (str_starts_with((string) $id, 'net_')) {
                $netId = (int) str_replace('net_', '', (string) $id);
                $netQuote = \App\Models\NetworkQuote::withoutGlobalScopes()->with(['workOrder.property.client', 'technician'])->findOrFail($netId);
                $user = auth('sanctum')->user() ?: auth()->user();
                // Solo el técnico que cotizó y el lado del cliente (dueño, invitados, Root/Admin)
                if (!\App\Services\AccesoPropiedad::puedeUsarChatRed($user, $netQuote)) {
                    return response()->json(['message' => 'Cotización no encontrada'], 404);
                }

                $senderRole = 'Usuario';
                if ($user->role_id == 4)
                    $senderRole = 'Autónomo';
                elseif (\App\Services\RolesRed::esCualquierTecnico($user->role_id))
                    $senderRole = 'Técnico de la Red';
                elseif ((int) $user->role_id === 0)
                    $senderRole = 'Admin';

                $newMessage = [
                    'sender_id' => $user->id,
                    'sender_name' => $user->name ?: ($user->first_name . ' ' . $user->last_name),
                    'sender_role' => $senderRole,
                    'message' => $request->message,
                    'created_at' => now()->toIso8601String(),
                ];

                $history = $netQuote->chat_history ?? [];
                $history[] = $newMessage;
                $netQuote->chat_history = $history;
                $netQuote->save();

                $senderNameStr = $user->name ?: ($user->first_name . ' ' . $user->last_name);

                $esElTecnico = (int) $netQuote->technician_id === (int) $user->id;
                if ($esElTecnico) {
                    // Antes usaba el tenant_id como si fuera un usuario: el aviso le llegaba a otra persona
                    // Dueño e invitados de la propiedad compartida
                    foreach (\App\Services\AccesoPropiedad::interesadosDeOrden($netQuote->work_order_id, (int) $user->id) as $clientUserId) {
                        $clientUser = User::withoutGlobalScopes()->find($clientUserId);
                        if ($clientUser) {
                            \Illuminate\Support\Facades\Notification::send($clientUser, new \App\Notifications\NewNetworkQuoteChatMessageNotification($netQuote, $senderNameStr, 'Técnico'));
                        }
                    }
                } elseif ($netQuote->technician && (int) $netQuote->technician->id !== (int) $user->id) {
                    \Illuminate\Support\Facades\Notification::send($netQuote->technician, new \App\Notifications\NewNetworkQuoteChatMessageNotification($netQuote, $senderNameStr, $senderRole));
                }

                return response()->json(['message' => 'Mensaje enviado', 'chat_history' => $history], 200);
            }

            $quote = \App\Services\AccesoPropiedad::cotizacion($id);
            $user = auth('sanctum')->user() ?: auth()->user();

            $newMessage = [
                'sender_id' => $user->id,
                'sender_name' => $user->name ?? $user->first_name . ' ' . $user->last_name,
                'sender_role' => (int) $user->role_id === 4 ? 'Cliente' : (\App\Services\RolesRed::esCualquierTecnico($user->role_id) ? 'Técnico' : 'Admin'),
                'message' => $request->message,
                'created_at' => now()->toIso8601String(),
            ];

            $history = $quote->chat_history ?? [];
            $history[] = $newMessage;

            $quote->chat_history = $history;
            $quote->save();

            // Lógica para enviar notificación
            $quote->load(['service.property.client', 'workOrder.property.client']);
            $senderNameStr = $user->name ?? $user->first_name . ' ' . $user->last_name;

            if ((int) $user->role_id === 4) {
                // Si lo mandó el Cliente, notificamos a Root
                $admins = User::where('role_id', 0)->get();
                \Illuminate\Support\Facades\Notification::send($admins, new \App\Notifications\NewQuoteMessageNotification($quote, $senderNameStr, 'Cliente'));
            } else {
                // Si lo mandó Admin o Técnico, notificamos al Cliente
                $roleStr = \App\Services\RolesRed::esCualquierTecnico($user->role_id) ? 'Técnico' : 'Admin';
                $cliente = $quote->service->property->client ?? $quote->workOrder->property->client ?? null;
                if ($cliente && $cliente->user_id) {
                    $clienteUser = User::find($cliente->user_id);
                    if ($clienteUser) {
                        \Illuminate\Support\Facades\Notification::send(\App\Services\AccesoPropiedad::conInvitados($clienteUser, \App\Services\AccesoPropiedad::propiedadDeCotizacion($quote), (int) $user->id), new \App\Notifications\NewQuoteMessageNotification($quote, $senderNameStr, $roleStr));
                    }
                }
            }

            return response()->json(['message' => 'Mensaje enviado', 'chat_history' => $history], 200);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Error al enviar mensaje: ' . $e->getMessage()], 500);
        }
    }

    public function uploadPaymentReceipt(Request $request, $id)
    {
        try {
            $request->validate([
                'receipt_file' => 'required|file|mimes:jpeg,png,jpg,pdf|max:10240'
            ]);

            $quote = \App\Services\AccesoPropiedad::cotizacion($id);

            // Subir a Cloudinary desde el backend usando la "Opción Nuclear"
            $cloudinary = new \Cloudinary\Cloudinary('cloudinary://942191234587844:VmNYB6w4vj3DdLqI9SZSKVofOi0@dcj5rcpi8');
            $respuestaNube = $cloudinary->uploadApi()->upload($request->file('receipt_file')->getRealPath(), [
                'folder' => 'comprobantes_pago'
            ]);
            $fileUrl = $respuestaNube['secure_url'];

            $quote->payment_receipt_path = $fileUrl;
            $quote->payment_status = 'Pago en Revisión';
            $quote->status = 'Pago en Revisión';
            $quote->save();

            // Notificar a los administradores
            $admins = \App\Models\User::where('role_id', 0)->get();
            \Illuminate\Support\Facades\Notification::send($admins, new QuotePaymentReceived($quote));

            return response()->json(['message' => 'Comprobante recibido exitosamente.', 'quote' => $quote]);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Error al guardar el comprobante: ' . $e->getMessage()], 500);
        }
    }

    public function validatePayment(Request $request, $id)
    {
        try {
            $quote = Quote::findOrFail($id);
            $quote->payment_status = 'Validado';
            $quote->status = 'Pagado';
            $quote->save();

            // Activar los servicios ligados a Programado
            $serviceIds = [];
            if ($quote->service_id)
                $serviceIds[] = $quote->service_id;
            if (is_array($quote->related_service_ids))
                $serviceIds = array_unique(array_merge($serviceIds, $quote->related_service_ids));
            foreach ($serviceIds as $sId) {
                $service = Service::find($sId);
                if ($service) {
                    $service->update([
                        'status' => 'Programado',
                        'scheduled_at' => now(),
                    ]);

                    $workOrder = WorkOrder::where('service_id', $service->id)->first();
                    if ($workOrder && $workOrder->status === 'Pendiente') {
                        $workOrder->status = 'Asignado';
                        $workOrder->save();
                    }
                }
            }

            // Notificar al cliente
            $quote->load(['service.property.client', 'workOrder.property.client']);
            $cliente = $quote->service->property->client ?? $quote->workOrder->property->client ?? null;
            if ($cliente && $cliente->user_id) {
                $clienteUser = User::find($cliente->user_id);
                if ($clienteUser) {
                    \Illuminate\Support\Facades\Notification::send(\App\Services\AccesoPropiedad::conInvitados($clienteUser, \App\Services\AccesoPropiedad::propiedadDeCotizacion($quote)), new QuotePaymentValidated($quote));
                }
            }

            return response()->json(['message' => 'Pago validado y servicio activado.', 'quote' => $quote]);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Error al validar el pago: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Solicitud de pago en efectivo (individual)
     */
    public function solicitarEfectivo(Request $request, $id)
    {
        // Si la petición viene para batch o contiene arreglo de quote_ids, delegar a solicitarEfectivoBatch
        if ($id === 'batch' || $request->has('quote_ids') || is_array($request->input('quote_ids'))) {
            return $this->solicitarEfectivoBatch($request);
        }

        try {
            $request->validate([
                'cash_amount_type' => 'required|in:advance,full,remaining',
                'cash_timing' => 'required|in:immediate,on_completion',
            ]);

            $user = auth('sanctum')->user() ?: auth()->user();
            $clientName = trim(($user?->first_name ?? '') . ' ' . ($user?->last_name ?? 'Cliente'));
            if (!$clientName) $clientName = 'Cliente';
            $admins = User::where('role_id', 0)->get();

            // Si es cotización de la Red
            if (is_string($id) && str_starts_with($id, 'net_')) {
                $netId = (int) str_replace('net_', '', $id);
                $nq = \App\Models\NetworkQuote::withoutGlobalScopes()->with(['workOrder.property.client', 'technician'])->findOrFail($netId);
                
                $nq->status = ($request->cash_amount_type === 'remaining')
                    ? 'accepted'
                    : 'accepted';
                $nq->save();

                if ($nq->workOrder) {
                    $nq->workOrder->status = 'Por Asignar';
                    $nq->workOrder->save();
                }

                $totalFinal = (float) $nq->price;
                $advanceAmount = ($request->cash_amount_type === 'advance') ? round($totalFinal * 0.60, 2) : $totalFinal;
                $remainingAmount = ($request->cash_amount_type === 'advance') ? round($totalFinal * 0.40, 2) : 0;

                foreach ($admins as $admin) {
                    try {
                        $admin->notify(new \App\Notifications\CashPaymentRequested(
                            $nq,
                            $clientName,
                            $request->cash_amount_type,
                            $request->cash_timing
                        ));
                    } catch (\Throwable $notifErr) {
                        \Log::warning("Error enviando notif de efectivo a admin: " . $notifErr->getMessage());
                    }
                }

                return response()->json([
                    'message' => 'Solicitud de pago en efectivo registrada para la cotización de red.',
                    'network_quote' => $nq,
                    'advance_amount' => $advanceAmount,
                    'remaining_amount' => $remainingAmount
                ]);
            }

            $quote = \App\Services\AccesoPropiedad::cotizacion($id);
            $quote->cash_requested = true;
            $quote->cash_amount_type = $request->cash_amount_type;
            $quote->cash_timing = $request->cash_timing;
            $quote->payment_scheme = 'cash';
            $quote->status = ($request->cash_amount_type === 'remaining')
                ? 'Liquidación en Efectivo Solicitada (40%)'
                : 'Pago en Efectivo Solicitado';

            $totalFinal = $this->calcularTotalEfectivoQuote($quote);
            if ($totalFinal <= 0) {
                $totalFinal = (float) ($quote->estimated_amount ?: 0);
            }

            if ($request->cash_amount_type === 'remaining') {
                $quote->remaining_amount = round($totalFinal * 0.40, 2);
            } elseif ($request->cash_amount_type === 'advance') {
                $quote->advance_amount = round($totalFinal * 0.60, 2);
                $quote->remaining_amount = round($totalFinal * 0.40, 2);
            } else {
                $quote->advance_amount = $totalFinal;
                $quote->remaining_amount = 0;
            }
            $quote->save();

            // Activar servicios u órdenes de trabajo a 'Por Asignar'
            if ($quote->service_id) {
                $serv = Service::find($quote->service_id);
                if ($serv && !in_array($serv->status, ['Listo', 'Finalizado'])) {
                    $serv->update(['status' => 'Por Asignar']);
                }
            }
            if ($quote->work_order_id) {
                $wo = WorkOrder::find($quote->work_order_id);
                if ($wo && !in_array($wo->status, ['Listo', 'Finalizado'])) {
                    $wo->update(['status' => 'Por Asignar']);
                }
            }

            foreach ($admins as $admin) {
                try {
                    $admin->notify(new \App\Notifications\CashPaymentRequested(
                        $quote,
                        $clientName,
                        $request->cash_amount_type,
                        $request->cash_timing
                    ));
                } catch (\Throwable $notifErr) {
                    \Log::warning("Error enviando notif de efectivo a admin: " . $notifErr->getMessage());
                }
            }

            return response()->json(['message' => 'Solicitud de pago en efectivo enviada.', 'quote' => $quote]);
        } catch (\Exception $e) {
            \Log::error("Error en solicitarEfectivo: " . $e->getMessage());
            return response()->json(['error' => 'Error al solicitar pago en efectivo: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Solicitud de pago en efectivo para múltiples cotizaciones seleccionadas en el Carrito.
     */
    public function solicitarEfectivoBatch(Request $request)
    {
        try {
            $request->validate([
                'quote_ids' => 'required|array|min:1',
                'cash_amount_type' => 'required|in:advance,full,remaining',
                'cash_timing' => 'required|in:immediate,on_completion',
            ]);

            $quoteIds = $request->input('quote_ids', []);
            $user = auth('sanctum')->user() ?: auth()->user();
            $clientName = trim(($user?->first_name ?? '') . ' ' . ($user?->last_name ?? 'Cliente'));
            if (!$clientName) $clientName = 'Cliente';
            $admins = User::where('role_id', 0)->get();
            $folios = [];
            $processedCount = 0;

            foreach ($quoteIds as $rawId) {
                $strId = (string) $rawId;
                
                // Si es NetworkQuote (net_...)
                if (str_starts_with($strId, 'net_')) {
                    $netId = (int) str_replace('net_', '', $strId);
                    $nq = \App\Models\NetworkQuote::withoutGlobalScopes()->with(['workOrder.property.client', 'technician'])->find($netId);
                    if ($nq) {
                        $nq->status = 'accepted';
                        $nq->save();

                        if ($nq->workOrder) {
                            $nq->workOrder->status = 'Por Asignar';
                            $nq->workOrder->save();
                        }

                        $folios[] = 'RED-' . str_pad($nq->id, 3, '0', STR_PAD_LEFT);
                        $processedCount++;

                        foreach ($admins as $admin) {
                            try {
                                $admin->notify(new \App\Notifications\CashPaymentRequested(
                                    $nq,
                                    $clientName,
                                    $request->cash_amount_type,
                                    $request->cash_timing
                                ));
                            } catch (\Throwable $ne) {}
                        }
                    }
                    continue;
                }

                // Si es Quote estándar
                $quote = \App\Services\AccesoPropiedad::cotizacion($strId, null, [], false);
                if ($quote) {
                    $quote->cash_requested = true;
                    $quote->cash_amount_type = $request->cash_amount_type;
                    $quote->cash_timing = $request->cash_timing;
                    $quote->payment_scheme = 'cash';
                    $quote->status = ($request->cash_amount_type === 'remaining')
                        ? 'Liquidación en Efectivo Solicitada (40%)'
                        : 'Pago en Efectivo Solicitado';

                    $totalFinal = $this->calcularTotalEfectivoQuote($quote);
                    if ($totalFinal <= 0) {
                        $totalFinal = (float) ($quote->estimated_amount ?: 0);
                    }
                    if ($request->cash_amount_type === 'remaining') {
                        $quote->remaining_amount = round($totalFinal * 0.40, 2);
                    } elseif ($request->cash_amount_type === 'advance') {
                        $quote->advance_amount = round($totalFinal * 0.60, 2);
                        $quote->remaining_amount = round($totalFinal * 0.40, 2);
                    } else {
                        $quote->advance_amount = $totalFinal;
                        $quote->remaining_amount = 0;
                    }
                    $quote->save();

                    // Activar servicios u órdenes de trabajo a 'Por Asignar'
                    if ($quote->service_id) {
                        $serv = Service::find($quote->service_id);
                        if ($serv && !in_array($serv->status, ['Listo', 'Finalizado'])) {
                            $serv->update(['status' => 'Por Asignar']);
                        }
                    }
                    if ($quote->work_order_id) {
                        $wo = WorkOrder::find($quote->work_order_id);
                        if ($wo && !in_array($wo->status, ['Listo', 'Finalizado'])) {
                            $wo->update(['status' => 'Por Asignar']);
                        }
                    }

                    $folios[] = 'COT-' . $quote->id;
                    $processedCount++;

                    foreach ($admins as $admin) {
                        try {
                            $admin->notify(new \App\Notifications\CashPaymentRequested(
                                $quote,
                                $clientName,
                                $request->cash_amount_type,
                                $request->cash_timing
                            ));
                        } catch (\Throwable $ne) {}
                    }
                }
            }

            return response()->json([
                'message' => 'Solicitud de pago en efectivo registrada para ' . $processedCount . ' cotizaciones.',
                'processed_ids' => $quoteIds,
                'folios' => $folios
            ]);
        } catch (\Exception $e) {
            \Log::error("Error en solicitarEfectivoBatch: " . $e->getMessage());
            return response()->json(['error' => 'Error al solicitar pago en efectivo para el lote: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Admin/Root confirma recepción del pago en efectivo (total o anticipo configurable).
     */
    public function confirmarEfectivo(Request $request, $id)
    {
        try {
            $user = auth('sanctum')->user() ?: auth()->user();
            if (!$user || !in_array($user->role_id, [0, 4])) {
                return response()->json(['error' => 'No autorizado'], 403);
            }

            $paymentType = $request->input('payment_type', 'full'); // 'full', 'advance', 'custom'
            $amountPaid = (float) $request->input('amount_paid', 0);
            $remainingAmountInput = $request->has('remaining_amount') ? (float) $request->input('remaining_amount') : null;

            // Si es NetworkQuote (net_...)
            if (is_string($id) && str_starts_with($id, 'net_')) {
                $netId = (int) str_replace('net_', '', $id);
                $nq = \App\Models\NetworkQuote::withoutGlobalScopes()->with(['workOrder.property.client', 'technician'])->findOrFail($netId);
                
                $totalFinal = (float) $nq->price;
                if ($amountPaid <= 0) {
                    $amountPaid = ($paymentType === 'advance') ? round($totalFinal * 0.60, 2) : $totalFinal;
                }
                $calculatedRemaining = $remainingAmountInput !== null ? $remainingAmountInput : max(0, round($totalFinal - $amountPaid, 2));

                $nq->status = ($paymentType === 'advance' || $calculatedRemaining > 0)
                    ? 'Anticipo Pagado (60%)'
                    : 'Pagado (Efectivo)';
                $nq->save();

                if ($nq->workOrder) {
                    $nq->workOrder->status = 'Programado';
                    $nq->workOrder->scheduled_at = $nq->workOrder->scheduled_at ?: now();
                    $nq->workOrder->save();
                }

                // Notificar al cliente
                $client = $nq->workOrder?->property?->client;
                if ($client && $client->user_id) {
                    $clientUser = User::find($client->user_id);
                    if ($clientUser) {
                        try {
                            \Illuminate\Support\Facades\Notification::send(\App\Services\AccesoPropiedad::conInvitados($clientUser, $nq->workOrder?->property_id), new \App\Notifications\QuotePaymentValidated($nq));
                        } catch (\Throwable $e) {}
                    }
                }

                return response()->json([
                    'message' => 'Pago en efectivo confirmado correctamente.',
                    'network_quote' => $nq,
                    'amount_paid' => $amountPaid,
                    'remaining_amount' => $calculatedRemaining,
                    'status' => $nq->status
                ]);
            }

            $quote = Quote::findOrFail($id);
            $totalFinal = $this->calcularTotalEfectivoQuote($quote);
            if ($totalFinal <= 0) {
                $totalFinal = (float) ($quote->estimated_amount ?: 0);
            }

            if ($amountPaid <= 0) {
                $amountPaid = ($paymentType === 'advance') ? round($totalFinal * 0.60, 2) : $totalFinal;
            }
            $calculatedRemaining = $remainingAmountInput !== null ? $remainingAmountInput : max(0, round($totalFinal - $amountPaid, 2));

            $quote->cash_confirmed = true;
            $quote->cash_confirmed_at = now();
            $quote->cash_confirmed_by = $user->id;

            if ($paymentType === 'advance' || $calculatedRemaining > 0) {
                $quote->advance_paid = true;
                $quote->advance_paid_at = now();
                $quote->advance_amount = $amountPaid;
                $quote->remaining_amount = $calculatedRemaining;
                $quote->status = 'Anticipo Pagado (60%)';
            } else {
                $quote->advance_paid = true;
                $quote->advance_paid_at = now();
                $quote->remaining_paid = true;
                $quote->remaining_paid_at = now();
                $quote->advance_amount = $amountPaid;
                $quote->remaining_amount = 0;
                $quote->status = 'Pagado (Efectivo)';
            }

            $quote->save();

            // Activar los servicios vinculados a 'Programado'
            $serviceIds = [];
            if ($quote->service_id) $serviceIds[] = $quote->service_id;
            if (is_array($quote->related_service_ids)) $serviceIds = array_unique(array_merge($serviceIds, $quote->related_service_ids));
            
            foreach ($serviceIds as $sId) {
                $service = Service::find($sId);
                if ($service) {
                    $service->update(['status' => 'Programado', 'scheduled_at' => $service->scheduled_start ?: now()]);
                }
            }

            if ($quote->work_order_id) {
                $workOrder = WorkOrder::find($quote->work_order_id);
                if ($workOrder) {
                    $workOrder->update(['status' => 'Programado', 'scheduled_at' => $workOrder->scheduled_at ?: now()]);
                }
            }

            // Notificar al Cliente
            $client = $quote->service?->property?->client ?? $quote->workOrder?->property?->client;
            $clientUserId = $quote->cliente_user_id ?: ($client?->user_id ?? null);
            if ($clientUserId) {
                $clienteUser = User::find($clientUserId);
                if ($clienteUser) {
                    try {
                        \Illuminate\Support\Facades\Notification::send(\App\Services\AccesoPropiedad::conInvitados($clienteUser, \App\Services\AccesoPropiedad::propiedadDeCotizacion($quote)), new \App\Notifications\QuotePaymentValidated($quote));
                    } catch (\Throwable $e) {}
                }
            }

            return response()->json([
                'message' => 'Pago en efectivo confirmado.',
                'quote' => $quote,
                'amount_paid' => $amountPaid,
                'remaining_amount' => $calculatedRemaining,
                'status' => $quote->status
            ]);
        } catch (\Exception $e) {
            \Log::error("Error en confirmarEfectivo: " . $e->getMessage());
            return response()->json(['error' => 'Error al confirmar pago en efectivo: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Admin/Root confirma recepción del 40% restante en efectivo.
     */
    public function confirmarEfectivoRestante(Request $request, $id)
    {
        try {
            $user = auth('sanctum')->user() ?: auth()->user();
            if (!$user || !in_array($user->role_id, [0, 4])) {
                return response()->json(['error' => 'No autorizado'], 403);
            }

            // Si es NetworkQuote (net_...)
            if (is_string($id) && str_starts_with($id, 'net_')) {
                $netId = (int) str_replace('net_', '', $id);
                $nq = \App\Models\NetworkQuote::withoutGlobalScopes()->with(['workOrder.property.client', 'technician'])->findOrFail($netId);
                $nq->status = 'Pagado (Efectivo)';
                $nq->save();

                return response()->json(['message' => 'Liquidación de saldo en efectivo confirmada.', 'network_quote' => $nq]);
            }

            $quote = Quote::findOrFail($id);
            $quote->remaining_paid = true;
            $quote->remaining_paid_at = now();
            $quote->remaining_amount = 0;
            $quote->cash_confirmed_by = $user->id;
            $quote->status = 'Pagado (Efectivo)';
            $quote->save();

            $client = $quote->service?->property?->client ?? $quote->workOrder?->property?->client;
            $clientUserId = $quote->cliente_user_id ?: ($client?->user_id ?? null);
            if ($clientUserId) {
                $clienteUser = User::find($clientUserId);
                if ($clienteUser) {
                    try {
                        \Illuminate\Support\Facades\Notification::send(\App\Services\AccesoPropiedad::conInvitados($clienteUser, \App\Services\AccesoPropiedad::propiedadDeCotizacion($quote)), new \App\Notifications\QuotePaymentValidated($quote));
                    } catch (\Throwable $e) {}
                }
            }

            return response()->json(['message' => 'Liquidación de saldo en efectivo confirmada.', 'quote' => $quote]);
        } catch (\Exception $e) {
            \Log::error("Error en confirmarEfectivoRestante: " . $e->getMessage());
            return response()->json(['error' => 'Error al confirmar saldo restante en efectivo: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Calcula el subtotal base y total para pago en efectivo (Subtotal + 16% IVA, sin comisión MP).
     */
    private function calcularTotalEfectivoQuote($quote): float
    {
        $subtotal = 0;
        if (!empty($quote->concept)) {
            $conceptData = is_string($quote->concept) ? json_decode($quote->concept, true) : $quote->concept;
            if (is_array($conceptData)) {
                $servicios = $conceptData['conceptos'] ?? $conceptData['servicios'] ?? [];
                if (is_array($servicios)) {
                    foreach ($servicios as $c) {
                        $cant = (float) ($c['cantidad'] ?? $c['cant'] ?? 1);
                        $precio = (float) ($c['precio'] ?? $c['precio_u'] ?? 0);
                        $subtotal += ($cant * $precio);
                    }
                }
                if (!empty($conceptData['materiales']) && is_array($conceptData['materiales'])) {
                    foreach ($conceptData['materiales'] as $m) {
                        $cant = (float) ($m['cantidad'] ?? $m['cant'] ?? 1);
                        $precio = (float) ($m['precio'] ?? $m['costo_u'] ?? 0);
                        $subtotal += ($cant * $precio);
                    }
                }
                if (!empty($conceptData['seccionesLote']) && is_array($conceptData['seccionesLote'])) {
                    foreach ($conceptData['seccionesLote'] as $sec) {
                        if (!empty($sec['conceptos']) && is_array($sec['conceptos'])) {
                            foreach ($sec['conceptos'] as $sc) {
                                $cant = (float) ($sc['cantidad'] ?? $sc['cant'] ?? 1);
                                $precio = (float) ($sc['precio'] ?? $sc['precio_u'] ?? 0);
                                $subtotal += ($cant * $precio);
                            }
                        }
                        if (!empty($sec['materiales']) && is_array($sec['materiales'])) {
                            foreach ($sec['materiales'] as $sm) {
                                $cant = (float) ($sm['cantidad'] ?? $sm['cant'] ?? 1);
                                $precio = (float) ($sm['precio'] ?? $sm['costo_u'] ?? 0);
                                $subtotal += ($cant * $precio);
                            }
                        }
                    }
                }
            }
        }

        if ($subtotal > 0) {
            return round($subtotal * 1.16, 2); // Subtotal + 16% IVA (Sin comisión Mercado Pago)
        }

        $base = (float) ($quote->estimated_amount ?: ($quote->total ?: 0));
        return $base > 0 ? round($base * 1.16, 2) : 0;
    }

    /**
     * Solicitud de recotización de una cotización vencida (>15 días) por parte del cliente
     */
    public function solicitarRecotizacion(Request $request, $id)
    {
        try {
            $quote = \App\Services\AccesoPropiedad::cotizacion($id);
            $user = auth('sanctum')->user() ?: auth()->user();

            $quote->status = 'Pendiente de recotización';
            $quote->save();

            // Obtener nombre del cliente
            $clientName = trim(($user?->first_name ?? '') . ' ' . ($user?->last_name ?? ''));
            if (!$clientName) {
                $quote->load(['service.property.client', 'workOrder.property.client']);
                $client = $quote->service?->property?->client ?? $quote->workOrder?->property?->client;
                $clientName = $client?->name ?: ($user?->name ?: 'Cliente');
            }

            // Destinatarios: Admins (0, 1) y Autónomos (4) según tenant
            $tenantId = $quote->tenant_id ?? $user?->tenant_id ?? null;
            if (!$tenantId && $quote->service_id) {
                $service = \App\Models\Service::find($quote->service_id);
                $tenantId = $service?->tenant_id ?? ($service?->property ? $service->property->tenant_id : null);
            } elseif (!$tenantId && $quote->work_order_id) {
                $workOrder = \App\Models\WorkOrder::find($quote->work_order_id);
                $tenantId = $workOrder?->tenant_id ?? ($workOrder?->property ? $workOrder->property->tenant_id : null);
            }

            if ($tenantId) {
                $destinatarios = User::where(function($q) use ($tenantId) {
                    $q->where('role_id', 0)
                      ->orWhere(function($sub) use ($tenantId) {
                          $sub->where('role_id', 4)->where('tenant_id', $tenantId);
                      });
                })->get();
            } else {
                $destinatarios = User::where('role_id', 0)->get();
            }

            if ($destinatarios->isNotEmpty()) {
                \Illuminate\Support\Facades\Notification::send($destinatarios, new QuoteRequoteRequestedNotification($quote, $clientName));
            }

            return response()->json([
                'success' => true,
                'message' => 'Solicitud de recotización enviada exitosamente.',
                'quote' => $quote
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Error al solicitar recotización: ' . $e->getMessage()
            ], 500);
        }
    }

}
