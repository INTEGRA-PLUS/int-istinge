<?php

namespace App\Http\Controllers;

use App\PortalNotificacion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Módulo master-api: endpoints que consume el Integra Portal.
 * Réplica del controlador homónimo de integra2.0 adaptada a Laravel 7.
 * Autenticación en App\Http\Middleware\VerifyPortalToken.
 */
class MasterApiController extends Controller
{
    /** Salud de la instancia (para el monitoreo del portal, Fase 2). */
    public function health()
    {
        $db = true;
        try {
            DB::selectOne('SELECT 1');
        } catch (\Throwable $e) {
            $db = false;
        }

        return response()->json([
            'ok'      => $db,
            'db'      => $db,
            'app'     => config('app.name'),
            'version' => 'int-istinge',
            'hora'    => now()->toIso8601String(),
        ], $db ? 200 : 503);
    }

    /** Recibe (o actualiza) una notificación del portal para el dashboard. */
    public function notificaciones(Request $request)
    {
        $this->asegurarTabla();

        $data = $request->validate([
            'portal_id'         => ['required', 'integer'],
            'portal_empresa_id' => ['nullable', 'integer'],
            'titulo'            => ['required', 'string', 'max:200'],
            'cuerpo'            => ['required', 'string', 'max:10000'],
            'tipo'              => ['required', 'string', 'max:20'],
            'vigente_desde'     => ['nullable', 'date'],
            'vigente_hasta'     => ['nullable', 'date'],
        ]);

        PortalNotificacion::updateOrCreate(
            ['portal_id' => $data['portal_id']],
            $data
        );

        return response()->json(['ok' => true]);
    }

    /** El portal informa el resultado de la revisión de un comprobante. */
    public function comprobanteEstado(Request $request)
    {
        if (! Schema::hasTable('portal_comprobantes')) {
            return response()->json(['ok' => true, 'nota' => 'sin tabla local, nada que actualizar']);
        }

        $data = $request->validate([
            'portal_comprobante_id' => ['required', 'integer'],
            'estado'                => ['required', 'in:aprobado,rechazado,pendiente'],
            'motivo_rechazo'        => ['nullable', 'string', 'max:1000'],
        ]);

        \App\PortalComprobante::where('portal_comprobante_id', $data['portal_comprobante_id'])
            ->update([
                'estado'         => $data['estado'],
                'motivo_rechazo' => isset($data['motivo_rechazo']) ? $data['motivo_rechazo'] : null,
            ]);

        return response()->json(['ok' => true]);
    }

    /**
     * Suspende la suscripción de la empresa. Dos capas:
     *  - suscripciones.fec_corte en el pasado (+ ilimitado=0) activa el modo
     *    lectura real del legado (User::modo_lectura): bloquea escrituras.
     *  - portal_suspendida=1 + portal_suspension_mensaje hacen que el layout
     *    muestre un modal fijo (no descartable, solo cerrar sesión) con el
     *    mensaje configurado desde el Integra Portal.
     */
    public function suspender(Request $request)
    {
        $suscripcion = $this->suscripcionDe($request);
        if (! $suscripcion) {
            return response()->json(['message' => 'No se encontró la suscripción de la empresa.'], 404);
        }

        $this->asegurarColumnasSuspension();
        $suscripcion->update(['fec_corte' => now()->subDay()->toDateString()]);

        // 'ilimitado' anula el corte propio del ERP: hay que apagarlo para que
        // la suspensión aplique, pero guardando el valor previo. Sin eso, al
        // reactivar la empresa quedaba con el reloj viejo encendido para
        // siempre y volvía sola a modo lectura el día siguiente a fec_corte,
        // hubiera pagado o no (modo_lectura() en app/User.php).
        // Si ya estaba suspendida no se pisa lo guardado: el valor bueno es el
        // de la primera suspensión, no el 0 que dejó ella misma.
        $update = [
            'ilimitado'                 => 0,
            'portal_suspendida'         => 1,
            'portal_suspension_mensaje' => $request->input('mensaje') ?: null,
        ];

        if (! $suscripcion->portal_suspendida) {
            $update['portal_ilimitado_previo'] = (int) $suscripcion->ilimitado;
        }

        DB::table('suscripciones')->where('id', $suscripcion->id)->update($update);

        return response()->json(['ok' => true, 'estado' => 'suspendida']);
    }

    /** Reactiva: extiende fec_corte (payload 'hasta' o día 10 del mes siguiente). */
    public function activar(Request $request)
    {
        $suscripcion = $this->suscripcionDe($request);
        if (! $suscripcion) {
            return response()->json(['message' => 'No se encontró la suscripción de la empresa.'], 404);
        }

        $this->asegurarColumnasSuspension();
        $hasta = $request->input('hasta')
            ?: now()->addMonthNoOverflow()->day(10)->toDateString();
        $suscripcion->update(['fec_corte' => $hasta]);

        $update = [
            'portal_suspendida'         => 0,
            'portal_suspension_mensaje' => null,
        ];

        // Reactivar devuelve la empresa a como estaba, incluido el 'ilimitado'
        // que la suspensión apagó. Si no hay nada guardado (suspensión anterior
        // a este arreglo) no se inventa un valor: se deja como esté.
        if ($suscripcion->portal_ilimitado_previo !== null) {
            $update['ilimitado'] = (int) $suscripcion->portal_ilimitado_previo;
            $update['portal_ilimitado_previo'] = null;
        }

        DB::table('suscripciones')->where('id', $suscripcion->id)->update($update);

        return response()->json(['ok' => true, 'estado' => 'activa', 'hasta' => $hasta]);
    }

    /**
     * El portal informa que el mes quedó pagado (o dejó de estarlo): el
     * banner del recordatorio de pago se oculta/retoma para ese periodo.
     */
    public function pagoConfirmado(Request $request)
    {
        $data = $request->validate([
            'periodo' => ['required', 'date_format:Y-m'],
        ]);

        if (! Schema::hasTable('portal_meses_pagados')) {
            Schema::create('portal_meses_pagados', function ($table) {
                $table->bigIncrements('id');
                $table->date('periodo')->unique();
                $table->timestamps();
            });
        }

        $periodo = $data['periodo'].'-01';

        if ($request->input('pagado', true)) {
            DB::table('portal_meses_pagados')->updateOrInsert(
                ['periodo' => $periodo],
                ['updated_at' => now(), 'created_at' => now()]
            );
        } else {
            DB::table('portal_meses_pagados')->where('periodo', $periodo)->delete();
        }

        return response()->json(['ok' => true]);
    }

    /**
     * El portal entrega la factura electrónica del mes, ya aprobada por la
     * DIAN: el inicio muestra el botón para descargarla. `url` es un enlace
     * firmado del portal al PDF (no requiere sesión allá). Si llega dos veces
     * para el mismo mes, se actualiza.
     */
    public function facturaElectronica(Request $request)
    {
        $data = $request->validate([
            'periodo' => ['required', 'date_format:Y-m'],
            'numero' => ['required', 'string', 'max:40'],
            'cufe' => ['nullable', 'string', 'max:120'],
            'total' => ['nullable', 'numeric'],
            'emitida_at' => ['nullable', 'date'],
            // Solo https: se pinta como enlace en el inicio.
            'url' => ['required', 'string', 'max:1000', 'url', 'regex:/^https:\/\//i'],
        ]);

        if (! Schema::hasTable('portal_facturas_electronicas')) {
            Schema::create('portal_facturas_electronicas', function ($table) {
                $table->bigIncrements('id');
                $table->date('periodo')->unique();
                $table->string('numero', 40);
                $table->string('cufe', 120)->nullable();
                $table->decimal('total', 14, 2)->nullable();
                $table->dateTime('emitida_at')->nullable();
                $table->text('url');
                $table->timestamps();
            });
        }

        $emitida = ! empty($data['emitida_at'])
            ? \Carbon\Carbon::parse($data['emitida_at'])->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s')
            : null;

        DB::table('portal_facturas_electronicas')->updateOrInsert(
            ['periodo' => $data['periodo'].'-01'],
            [
                'numero' => $data['numero'],
                'cufe' => $data['cufe'] ?? null,
                'total' => $data['total'] ?? null,
                'emitida_at' => $emitida,
                'url' => $data['url'],
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );

        return response()->json(['ok' => true]);
    }

    /**
     * Plazo de pago con contador: el portal fija la fecha y hora límite del
     * mes y el dashboard muestra la cuenta regresiva mientras el mes no esté
     * cubierto (comprobante enviado o pago confirmado). limite null = quitar.
     */
    public function plazoPago(Request $request)
    {
        $data = $request->validate([
            'periodo' => ['required', 'date_format:Y-m'],
            'limite' => ['nullable', 'date'],
        ]);

        if (! Schema::hasTable('portal_plazo_pago')) {
            Schema::create('portal_plazo_pago', function ($table) {
                $table->bigIncrements('id');
                $table->date('periodo')->unique();
                $table->dateTime('limite');
                $table->timestamps();
            });
        }

        $periodo = $data['periodo'].'-01';

        if (! empty($data['limite'])) {
            // Se guarda en la hora local de la app.
            $limite = \Carbon\Carbon::parse($data['limite'])->setTimezone(config('app.timezone'));
            DB::table('portal_plazo_pago')->updateOrInsert(
                ['periodo' => $periodo],
                ['limite' => $limite->format('Y-m-d H:i:s'), 'updated_at' => now(), 'created_at' => now()]
            );
        } else {
            DB::table('portal_plazo_pago')->where('periodo', $periodo)->delete();
        }

        return response()->json(['ok' => true]);
    }

    /** Auto-provisión de las columnas del modal (BDs sin migraciones). */
    private function asegurarColumnasSuspension(): void
    {
        if (! Schema::hasColumn('suscripciones', 'portal_suspendida')) {
            Schema::table('suscripciones', function ($table) {
                $table->tinyInteger('portal_suspendida')->default(0);
            });
        }

        if (! Schema::hasColumn('suscripciones', 'portal_suspension_mensaje')) {
            Schema::table('suscripciones', function ($table) {
                $table->text('portal_suspension_mensaje')->nullable();
            });
        }

        // Guarda el 'ilimitado' de antes de la suspensión para poder devolverlo
        // intacto al reactivar. Nullable a propósito: null = no hay nada que
        // restaurar.
        if (! Schema::hasColumn('suscripciones', 'portal_ilimitado_previo')) {
            Schema::table('suscripciones', function ($table) {
                $table->tinyInteger('portal_ilimitado_previo')->nullable();
            });
        }
    }

    /** Resuelve la suscripción objetivo: por NIT del payload o primera empresa. */
    private function suscripcionDe(Request $request)
    {
        $empresaId = null;
        if ($request->filled('nit')) {
            $empresaId = DB::table('empresas')->where('nit', $request->input('nit'))->value('id');
        }
        if (! $empresaId) {
            $empresaId = DB::table('empresas')->value('id');
        }

        return $empresaId ? \App\Suscripcion::where('id_empresa', $empresaId)->first() : null;
    }

    /**
     * Auto-provisión: en el legado las BDs de clientes no reciben migraciones,
     * así que la tabla se crea en el primer uso. Idempotente.
     */
    private function asegurarTabla(): void
    {
        if (Schema::hasTable('portal_notificaciones')) {
            return;
        }

        Schema::create('portal_notificaciones', function ($table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('portal_id')->unique();
            $table->unsignedBigInteger('portal_empresa_id')->nullable();
            $table->string('titulo', 200);
            $table->text('cuerpo');
            $table->string('tipo', 20)->default('info');
            $table->date('vigente_desde')->nullable();
            $table->date('vigente_hasta')->nullable();
            $table->timestamp('vista_at')->nullable();
            $table->timestamps();
        });
    }
}
