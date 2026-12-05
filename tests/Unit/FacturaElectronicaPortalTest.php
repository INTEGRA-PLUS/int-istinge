<?php

namespace Tests\Unit;

use App\Http\Controllers\MasterApiController;
use App\PortalFacturaElectronica;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Factura electrónica de la suscripción que entrega el Integra Portal: se
 * guarda por mes y el inicio muestra la del último mes para descargarla.
 */
class FacturaElectronicaPortalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'app.timezone' => 'America/Bogota']);
        DB::purge('sqlite');
    }

    private function entregar(array $datos)
    {
        $r = Request::create('/master-api/factura-electronica', 'POST', $datos + [
            'numero' => 'FVIC1026',
            'total' => 150000,
            'emitida_at' => '2026-12-05T15:00:00Z',
            'url' => 'https://portal.integracolombia.co/facturas-electronicas/7/pdf?signature=abc',
        ]);
        $this->app->instance('request', $r);

        return app(MasterApiController::class)->facturaElectronica($r);
    }

    public function test_guarda_por_mes_y_el_inicio_muestra_la_ultima()
    {
        $this->assertNull(PortalFacturaElectronica::ultima());

        $this->entregar(['periodo' => '2026-11']);
        $this->entregar(['periodo' => '2026-11', 'numero' => 'FVIC1027']);
        $this->entregar(['periodo' => '2026-10', 'numero' => 'FVIC0900']);

        $this->assertSame(2, DB::table('portal_facturas_electronicas')->count());
        $this->assertSame('FVIC1027', PortalFacturaElectronica::ultima()->numero);
        $this->assertSame('2026-12-05 10:00:00', DB::table('portal_facturas_electronicas')->where('numero', 'FVIC1027')->value('emitida_at'));

        $html = view('partials.portal-factura-electronica')->render();
        $this->assertStringContainsString('FVIC1027', $html);
        $this->assertStringContainsString('noviembre de 2026', $html);
        $this->assertStringContainsString('$150.000', $html);
    }

    private function plazo(?string $limite)
    {
        $cache = new \ReflectionProperty(\App\PortalPlazoPago::class, 'cache');
        $cache->setAccessible(true);
        $cache->setValue(null, false);
        if ($limite) {
            \Illuminate\Support\Facades\Schema::create('portal_plazo_pago', function ($t) {
                $t->date('periodo')->unique();
                $t->dateTime('limite');
            });
            DB::table('portal_plazo_pago')->insert(['periodo' => now()->startOfMonth()->toDateString(), 'limite' => $limite]);
        }
    }

    public function test_el_aviso_de_cobro_trae_contador_medios_de_pago_y_la_factura_del_mes()
    {
        $this->plazo(now()->addDays(5)->startOfDay()->toDateTimeString());
        $this->entregar(['periodo' => now()->format('Y-m'), 'numero' => 'FVIC2000']);

        $aviso = view('partials.portal-plazo-pago')->render();
        $this->assertStringContainsString('se encuentra disponible para pago', $aviso);
        $this->assertStringContainsString(strtoupper(rtrim(now()->locale('es')->isoFormat('MMM'), '.')).'/'.now()->year, $aviso);
        $this->assertStringContainsString('42081411021', $aviso);
        $this->assertStringContainsString('24900001066', $aviso);
        $this->assertStringContainsString('FVIC2000', $aviso);
        $this->assertStringContainsString('Descargar factura', $aviso);

        // La del mes ya está dentro del aviso: el recuadro aparte no se repite.
        $this->assertStringNotContainsString('FVIC2000', view('partials.portal-factura-electronica')->render());
    }

    public function test_sin_factura_emitida_el_aviso_solo_trae_contador_y_medios_de_pago()
    {
        $this->plazo(now()->addDays(5)->startOfDay()->toDateTimeString());
        $this->entregar(['periodo' => now()->subMonth()->format('Y-m'), 'numero' => 'FVIC1500']);

        $aviso = view('partials.portal-plazo-pago')->render();
        $this->assertStringContainsString('3206909290', $aviso);
        $this->assertStringNotContainsString('Descargar factura', $aviso);
        // La del mes anterior sigue en su recuadro.
        $this->assertStringContainsString('FVIC1500', view('partials.portal-factura-electronica')->render());
    }

    public function test_solo_acepta_enlaces_https()
    {
        $this->expectException(ValidationException::class);
        $this->entregar(['periodo' => '2026-11', 'url' => 'javascript:alert(1)//https://x']);
    }
}
