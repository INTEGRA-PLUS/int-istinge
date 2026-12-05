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

    public function test_solo_acepta_enlaces_https()
    {
        $this->expectException(ValidationException::class);
        $this->entregar(['periodo' => '2026-11', 'url' => 'javascript:alert(1)//https://x']);
    }
}
