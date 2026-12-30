<?php

namespace App\Console\Commands;

use App\Empresa;
use App\Instance;
use App\Plantilla;
use App\Services\PendientesDePlantilla;
use App\Services\SincronizarPlantillasMeta;
use Illuminate\Console\Command;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class SincronizarPlantillasWhatsapp extends Command
{
    protected $signature = 'whatsapp:sincronizar-plantillas';

    protected $description = 'Trae el estado de las plantillas de Meta y envía los recibos que esperaban su aprobación';

    public function handle()
    {
        $this->asegurarEsquema();

        $empresas = Instance::where('meta', 0)->where('activo', 1)->whereNotNull('access_token')
            ->where('access_token', '<>', '')->distinct()->pluck('company_id');

        foreach (Empresa::whereIn('id', $empresas)->get() as $empresa) {
            try {
                $r = app(SincronizarPlantillasMeta::class)->sincronizar($empresa);
                $this->info("Empresa {$empresa->id}: {$r['message']}");
                // Sin estados al día no se envía nada: no se sabe si ya la aprobaron.
                if ($r['ok'] && ($n = PendientesDePlantilla::enviar($empresa))) {
                    Log::info("[Pendientes de plantilla] Empresa {$empresa->id}: {$n} recibos enviados");
                    $this->info("Empresa {$empresa->id}: {$n} recibos en espera enviados");
                }
            } catch (\Throwable $e) {
                Log::error("[whatsapp:sincronizar-plantillas] Empresa {$empresa->id}: " . $e->getMessage());
            }
        }

        return 0;
    }

    /**
     * El despliegue no toca las bases, así que esta tarea crea lo suyo la primera
     * vez. Solo agrega (una columna que admite NULL y una tabla); equivale al bloque
     * 23 de fix-legacy-columns.sh. Si no puede, todo sigue como antes.
     */
    private function asegurarEsquema()
    {
        try {
            if (!Plantilla::hayEstadoMeta()) {
                Schema::table('plantillas', function (Blueprint $t) {
                    $t->string('estado_meta', 30)->nullable();
                });
            }
            if (!Schema::hasTable(PendientesDePlantilla::TABLA)) {
                Schema::create(PendientesDePlantilla::TABLA, function (Blueprint $t) {
                    $t->bigIncrements('id');
                    $t->integer('empresa');
                    $t->string('tipo', 20);
                    $t->unsignedBigInteger('referencia_id');
                    $t->unsignedBigInteger('usuario_id')->default(0);
                    $t->string('plantilla', 191);
                    $t->text('datos')->nullable();
                    $t->string('estado', 20)->default('pendiente');
                    $t->timestamps();
                    $t->unique(['empresa', 'tipo', 'referencia_id', 'usuario_id'], 'uq_wpp_pend_plantilla');
                    $t->index(['empresa', 'estado'], 'idx_wpp_pend_estado');
                });
            }
        } catch (\Throwable $e) {
            Log::error('[whatsapp:sincronizar-plantillas] No se pudo preparar la base: ' . $e->getMessage());
        }
    }
}
