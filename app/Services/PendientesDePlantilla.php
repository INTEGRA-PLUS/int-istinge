<?php

namespace App\Services;

use App\Http\Controllers\IngresosController;
use App\Instance;
use App\Model\Ingresos\Ingreso;
use App\Plantilla;
use App\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Recibos que no salieron porque Meta todavía revisa la plantilla: se guardan y
 * salen solos cuando la aprueba. Mismo comportamiento que en Integra 2.0
 * (picontel, 29-12-2026: 7 clientes pagaron y no les llegó el recibo).
 *
 * Para no mandar dos veces ni soltar un lote de golpe:
 *  - una sola fila por recibo;
 *  - la fila se RESERVA («enviando») antes de enviar. Si el proceso muere ahí no
 *    se reintenta: no se sabe si salió;
 *  - cualquier otro fallo queda «fallido» y se reenvía a mano, como siempre;
 *  - de a POR_TANDA cada 15 min, de día y sin pasar el cupo de la línea.
 */
class PendientesDePlantilla
{
    const TABLA = 'wpp_pendientes_plantilla';
    const POR_TANDA = 20;
    /** Pasado este plazo ya no se manda: un recibo de hace semanas confunde. */
    const DIAS_VIGENCIA = 7;
    const HORA_DESDE = 7;
    const HORA_HASTA = 20;

    /** @return bool true si quedó guardado para salir después. */
    public static function guardar($ingreso, $plantilla)
    {
        try {
            if (!Schema::hasTable(self::TABLA)) {
                return false;
            }
            $clave = ['empresa' => $ingreso->empresa, 'tipo' => 'tirilla', 'referencia_id' => $ingreso->id, 'usuario_id' => 0];
            $valores = [
                'plantilla' => $plantilla->title, 'datos' => json_encode(['usuario' => Auth::id()]),
                'estado' => 'pendiente', 'updated_at' => Carbon::now(),
            ];
            if (DB::table(self::TABLA)->insertOrIgnore($clave + $valores + ['created_at' => Carbon::now()])) {
                return true;
            }

            // Ya existía. Si había vencido o fallado, la vigencia vuelve a contar.
            $q = DB::table(self::TABLA)->where($clave)->where('estado', '<>', 'enviado');
            (clone $q)->whereNotIn('estado', ['pendiente', 'enviando'])->update(['created_at' => Carbon::now()]);

            return $q->update($valores) > 0;
        } catch (\Throwable $e) {
            Log::warning('[Pendientes de plantilla] No se pudo guardar: ' . $e->getMessage(), ['ingreso' => $ingreso->id]);
            return false;
        }
    }

    /** Envía lo que ya se puede. Devuelve cuántos salieron. */
    public static function enviar($empresa)
    {
        if (!Schema::hasTable(self::TABLA) || !Plantilla::hayEstadoMeta()) {
            return 0;
        }
        $tabla = function () use ($empresa) {
            return DB::table(self::TABLA)->where('empresa', $empresa->id)->where('tipo', 'tirilla');
        };
        $ahora = Carbon::now('America/Bogota');

        $tabla()->where('estado', 'pendiente')->where('created_at', '<', Carbon::now()->subDays(self::DIAS_VIGENCIA))
            ->update(['estado' => 'vencido', 'updated_at' => Carbon::now()]);
        $tabla()->where('estado', 'enviando')->where('updated_at', '<', Carbon::now()->subHour())
            ->update(['estado' => 'fallido', 'updated_at' => Carbon::now()]);

        if ($ahora->hour < self::HORA_DESDE || $ahora->hour >= self::HORA_HASTA) {
            return 0;
        }

        // El recibo sale con la plantilla preferida de HOY, no con la de cuando se guardó.
        $lista = Plantilla::where('empresa', $empresa->id)->where('tipo', 3)->where('status', 1)
            ->where('preferida_tirilla', 1)->first();
        if (!$lista || $lista->motivoNoEnviable()) {
            return 0;
        }

        $filas = $tabla()->where('estado', 'pendiente')->orderBy('id')->limit(self::POR_TANDA)->get();
        if ($filas->isEmpty()) {
            return 0;
        }

        $enviados = 0;
        foreach ($filas->take(self::cupo($empresa->id)) as $fila) {
            $reservada = $tabla()->where('id', $fila->id)->where('estado', 'pendiente')
                ->update(['estado' => 'enviando', 'updated_at' => Carbon::now()]);
            if (!$reservada) {
                continue; // la tomó otro proceso
            }

            try {
                $resultado = self::tirilla($empresa->id, $fila);
            } catch (\Throwable $e) {
                Log::warning('[Pendientes de plantilla] ' . $e->getMessage(), ['id' => $fila->id]);
                $resultado = 'fallido';
            }
            $tabla()->where('id', $fila->id)->where('estado', 'enviando')
                ->update(['estado' => $resultado, 'updated_at' => Carbon::now()]);
            $enviados += $resultado === 'enviado' ? 1 : 0;

            if (!app()->runningUnitTests()) {
                usleep(500000);
            }
        }

        return $enviados;
    }

    private static function tirilla($empresaId, $fila)
    {
        $ingreso = Ingreso::where('empresa', $empresaId)->where('id', $fila->referencia_id)->first();
        // Anulado o ya enviado a mano.
        if (!$ingreso || $ingreso->estatus == 2 || $ingreso->whatsapp == 1) {
            return 'cancelado';
        }
        // tirillaWpp busca por número: si está repetido enviaría el recibo de otro.
        if (Ingreso::where('empresa', $empresaId)->where('nro', $ingreso->nro)->value('id') != $ingreso->id) {
            return 'fallido';
        }

        // El envío y el PDF usan Auth::user(). Corre en un proceso artisan aparte,
        // así que esta sesión no le llega a ningún otro cron.
        $datos = json_decode((string) $fila->datos, true) ?: [];
        $usuario = User::where('empresa', $empresaId)->where('id', $datos['usuario'] ?? 0)->first()
            ?: User::where('empresa', $empresaId)->orderBy('id')->first();
        if (!$usuario) {
            return 'fallido';
        }
        Auth::setUser($usuario);

        app(IngresosController::class)->tirillaWpp($ingreso->nro, app(WapiService::class));

        return $ingreso->fresh()->whatsapp == 1 ? 'enviado' : 'fallido';
    }

    /** Cuántos caben ahora, según el CRM. Si no responde, cero: se intenta en 15 minutos. */
    private static function cupo($empresaId)
    {
        $token = Instance::where('company_id', $empresaId)->where('meta', 0)->where('activo', 1)->value('phone_number_id');
        $e = $token ? app(CentralizedWhatsAppService::class)->estadoDeEnvio($token) : null;
        if ($e === null || !empty($e['frenado'])) {
            return 0;
        }

        return isset($e['restantes']) ? max(0, (int) $e['restantes']) : self::POR_TANDA;
    }
}
