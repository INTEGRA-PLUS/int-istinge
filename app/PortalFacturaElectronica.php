<?php

namespace App;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Factura electrónica de la suscripción a Integra, ya aprobada por la DIAN,
 * que entrega el Integra Portal (master-api/factura-electronica). La tabla se
 * auto-provisiona en el primer envío. El inicio muestra la del último mes.
 */
class PortalFacturaElectronica
{
    /** @return object|null  {periodo, numero, total, url} */
    public static function ultima()
    {
        try {
            if (! Schema::hasTable('portal_facturas_electronicas')) {
                return null;
            }

            return DB::table('portal_facturas_electronicas')->orderBy('periodo', 'desc')->first();
        } catch (\Throwable $e) {
            return null;
        }
    }
}
