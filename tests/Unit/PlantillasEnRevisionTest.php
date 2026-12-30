<?php

namespace Tests\Unit;

use App\Empresa;
use App\Http\Controllers\ConfiguracionController;
use App\Http\Controllers\IngresosController;
use App\Model\Ingresos\Ingreso;
use App\Plantilla;
use App\Services\ContaboS3Service;
use App\Services\PendientesDePlantilla;
use App\Services\WapiService;
use App\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * Plantillas que Meta todavía revisa: se dice, no se dejan elegir, y el recibo
 * bloqueado por eso sale solo, una vez, cuando la aprueban.
 */
class PlantillasEnRevisionTest extends TestCase
{
    private $estado = 'PENDING';
    private $metaFalla = false;
    private $crm = ['success' => true, 'frenado' => false, 'restantes' => 200];
    private $crmHttp = 200;
    private $envios = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'app.key' => 'base64:' . base64_encode(str_repeat('a', 32))]);
        DB::purge('sqlite');
        Carbon::setTestNow('2026-12-30 10:00:00');

        $tablas = [
            'empresas' => ['nit', 'nombre', 'whatsapp_business_account_id', 'envio_wpp_ingreso'],
            'usuarios' => ['empresa', 'nombres', 'rol'],
            'instances' => ['company_id', 'type', 'meta', 'activo', 'phone_number_id', 'access_token', 'status'],
            'plantillas' => ['nro', 'empresa', 'tipo', 'clasificacion', 'title', 'contenido', 'body_text', 'body_header', 'body_dinamic', 'language', 'lectura', 'status', 'preferida_tirilla', 'preferida_cron_factura', 'created_by', 'updated_by'],
            'contactos' => ['nombre', 'apellido1', 'apellido2', 'celular', 'telefono1', 'fk_idpais', 'nit'],
            'ingresos' => ['empresa', 'nro', 'cliente', 'tipo', 'estatus', 'whatsapp', 'cont_message_undeliverable', 'valor_anticipo'],
            'ingresos_factura' => ['ingreso', 'factura', 'pago'],
            'ingresos_retenciones' => ['ingreso', 'valor'],
            'ingresos_categoria' => ['ingreso', 'valor', 'cant', 'impuesto'],
            'impuestos' => ['empresa', 'estado', 'nombre', 'porcentaje'],
            'retenciones' => ['empresa', 'estado', 'nombre', 'porcentaje'],
            'log_meta' => ['status', 'response', 'factura_id', 'incoming_payment_id', 'contacto_id', 'empresa', 'mensaje_enviado', 'plantilla_id', 'enviado_por'],
        ];
        foreach ($tablas as $tabla => $columnas) {
            Schema::create($tabla, function ($t) use ($columnas) {
                $t->increments('id');
                foreach ($columnas as $c) {
                    $t->string($c)->nullable();
                }
                $t->timestamps();
            });
        }
        DB::table('empresas')->insert(['id' => 1, 'nit' => '900', 'nombre' => 'ISP', 'whatsapp_business_account_id' => 'WABA']);
        DB::table('usuarios')->insert(['id' => 1, 'empresa' => 1, 'nombres' => 'ADMIN']);
        DB::table('instances')->insert(['company_id' => 1, 'type' => 1, 'meta' => 0, 'activo' => 1, 'phone_number_id' => 'PNID', 'access_token' => 'tok']);
        DB::table('contactos')->insert(['id' => 1, 'nombre' => 'ANA', 'apellido1' => 'PEREZ', 'celular' => '3001234567']);

        $s3 = Mockery::mock(ContaboS3Service::class);
        $s3->shouldReceive('exists')->andReturn(true);
        $s3->shouldReceive('signedUrl')->andReturn('https://s3.test/x.pdf');
        $this->app->instance(ContaboS3Service::class, $s3);

        Http::fake(function ($r) {
            if (strpos($r->url(), '/message_templates') !== false) {
                if ($this->metaFalla) {
                    return Http::response(['error' => ['code' => 190, 'message' => 'Token vencido']], 401);
                }
                // Dos páginas: «tirilla» está en la segunda.
                return strpos($r->url(), 'after=') === false
                    ? Http::response(['data' => [$this->plantilla('otra', 'APPROVED')], 'paging' => ['cursors' => ['after' => 'C2'], 'next' => 'https://x']])
                    : Http::response(['data' => [$this->plantilla('tirilla', $this->estado)], 'paging' => ['cursors' => ['after' => 'C3']]]);
            }
            if (strpos($r->url(), '/sending-status') !== false) {
                return Http::response($this->crm, $this->crmHttp);
            }
            if (strpos($r->url(), 'graph.facebook.com') !== false) {
                $this->envios++;
                return $this->estado === 'APPROVED'
                    ? Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.' . $this->envios]]])
                    : Http::response(['error' => ['code' => 132001, 'message' => 'Template name does not exist']], 404);
            }
            return Http::response(['success' => true]);
        });

        $this->artisan('whatsapp:sincronizar-plantillas')->assertExitCode(0);
        DB::table('plantillas')->where('title', 'tirilla')->update(['preferida_tirilla' => 1]);
        Auth::setUser(User::find(1));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function plantilla($nombre, $estado)
    {
        return ['name' => $nombre, 'language' => 'es_CO', 'status' => $estado, 'components' => [['type' => 'BODY', 'text' => 'Hola {{1}}', 'example' => ['body_text' => [['Ana']]]]]];
    }

    private function recibo($nro)
    {
        return DB::table('ingresos')->insertGetId(['empresa' => 1, 'nro' => $nro, 'cliente' => 1, 'tipo' => 1, 'estatus' => 1, 'whatsapp' => 0, 'cont_message_undeliverable' => 0]);
    }

    private function enviar($nro)
    {
        session()->forget(['success', 'error']);
        app(IngresosController::class)->tirillaWpp($nro, app(WapiService::class));
        return session('success') ?: session('error');
    }

    private function cron()
    {
        $this->artisan('whatsapp:sincronizar-plantillas')->assertExitCode(0);
    }

    private function estados()
    {
        return DB::table(PendientesDePlantilla::TABLA)->orderBy('id')->pluck('estado')->all();
    }

    public function test_crea_su_esquema_lee_todas_las_paginas_y_guarda_el_estado()
    {
        $this->assertTrue(Plantilla::hayEstadoMeta());
        $this->assertSame(['otra' => 'APPROVED', 'tirilla' => 'PENDING'], DB::table('plantillas')->orderBy('title')->pluck('estado_meta', 'title')->all());
        $this->assertSame(['otra'], Plantilla::where('status', 1)->elegibles()->pluck('title')->all());
        $this->assertSame(['tirilla (En revisión de Meta)'], Plantilla::sinAprobar(1));
    }

    public function test_si_meta_falla_no_cambia_nada_ni_envia()
    {
        $this->recibo(1);
        $this->enviar(1);
        $this->metaFalla = true;
        $this->cron();
        $this->assertSame(['pendiente'], $this->estados());
        $this->assertSame('PENDING', Plantilla::where('title', 'tirilla')->value('estado_meta'));
    }

    public function test_la_tarea_no_reactiva_lo_que_apagaron_y_el_boton_si()
    {
        DB::table('plantillas')->where('title', 'otra')->update(['status' => 0]);
        $this->cron();
        $this->assertEquals(0, Plantilla::where('title', 'otra')->value('status'));
        $r = app(ConfiguracionController::class)->obtenerPlantillasWhatsappMeta(new Request());
        $this->assertSame(1, $r->getData()->success);
        $this->assertEquals(1, Plantilla::where('title', 'otra')->value('status'));
    }

    public function test_no_se_deja_por_defecto_y_no_pierde_la_anterior()
    {
        DB::table('plantillas')->where('title', 'otra')->update(['preferida_cron_factura' => 1]);
        $this->app['validator']->extend('exists', function () { return true; });
        $r = app(ConfiguracionController::class)->guardarPlantillaFacturaWhatsapp(new Request(['plantilla_id' => Plantilla::where('title', 'tirilla')->value('id')]));
        $this->assertSame(422, $r->getStatusCode());
        $this->assertEquals(1, Plantilla::where('title', 'otra')->value('preferida_cron_factura'));
    }

    public function test_el_recibo_espera_y_sale_una_sola_vez()
    {
        $id = $this->recibo(1);
        $this->assertStringContainsString('se envía solo', $this->enviar(1));
        $this->enviar(1);
        $this->assertSame(['pendiente'], $this->estados());
        $this->cron();
        $this->assertSame(0, $this->envios, 'en revisión ni se intenta');

        $this->estado = 'APPROVED';
        $this->cron();
        $this->cron();
        $this->assertSame(1, $this->envios);
        $this->assertSame(['enviado'], $this->estados());
        $this->assertEquals(1, Ingreso::find($id)->whatsapp);
    }

    public function test_anulado_o_enviado_a_mano_no_sale()
    {
        $a = $this->recibo(1);
        $b = $this->recibo(2);
        $this->enviar(1);
        $this->enviar(2);
        DB::table('ingresos')->where('id', $a)->update(['estatus' => 2]);
        DB::table('ingresos')->where('id', $b)->update(['whatsapp' => 1]);
        $this->estado = 'APPROVED';
        $this->cron();
        $this->assertSame(0, $this->envios);
        $this->assertSame(['cancelado', 'cancelado'], $this->estados());
    }

    public function test_respeta_cupo_freno_noche_caida_del_crm_y_vencimiento()
    {
        foreach ([1, 2, 3] as $n) {
            $this->recibo($n);
            $this->enviar($n);
        }
        $this->estado = 'APPROVED';
        $this->crm['frenado'] = true;
        $this->cron();
        $this->crm['frenado'] = false;
        $this->crmHttp = 500;
        $this->cron();
        $this->crmHttp = 200;
        Carbon::setTestNow('2026-12-30 22:00:00');
        $this->cron();
        $this->assertSame(0, $this->envios);

        Carbon::setTestNow('2026-12-30 11:00:00');
        $this->crm['restantes'] = 1;
        $this->cron();
        $this->assertSame(1, $this->envios);

        Carbon::setTestNow('2027-01-10 11:00:00');
        $this->cron();
        $this->assertSame(1, $this->envios);
        $this->assertSame(['enviado', 'vencido', 'vencido'], $this->estados());
    }

    public function test_si_murio_a_mitad_no_se_repite()
    {
        $this->recibo(1);
        $this->enviar(1);
        DB::table(PendientesDePlantilla::TABLA)->update(['estado' => 'enviando', 'updated_at' => Carbon::now()->subHours(2)]);
        $this->estado = 'APPROVED';
        $this->cron();
        $this->assertSame([0, ['fallido']], [$this->envios, $this->estados()]);
    }

    public function test_otro_error_se_explica_y_no_queda_en_espera()
    {
        DB::table('plantillas')->update(['estado_meta' => null]);
        $this->recibo(1);
        $this->assertStringContainsString('Meta respondió: Template name does not exist', $this->enviar(1));
        $this->assertSame([], $this->estados());
    }

    public function test_las_pantallas_compilan()
    {
        foreach (['avisos/envio', 'plantillas/index', 'plantillas/show', 'configuracion/index'] as $v) {
            $php = $this->app['blade.compiler']->compileString(file_get_contents(resource_path("views/{$v}.blade.php")));
            $this->assertNotEmpty(token_get_all($php, TOKEN_PARSE), $v);
        }
    }
}
