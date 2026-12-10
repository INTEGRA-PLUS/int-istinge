<?php

namespace Tests\Unit;

use App\Http\Controllers\MiSuscripcionController;
use App\User;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Al adjuntar el comprobante el cliente dice qué está pagando (mensualidad,
 * IA, portafolio…) y eso viaja al portal para separar la plata ajena.
 */
class MiSuscripcionConceptosTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'services.portal.token' => 'tok', 'services.portal.url' => 'https://portal.test']);
        DB::purge('sqlite');
        Schema::create('empresas', function ($t) {
            $t->increments('id');
            $t->string('nit')->nullable();
        });
        DB::table('empresas')->insert(['id' => 1, 'nit' => '901761540']);
        Storage::fake();
        Http::fake(['portal.test/*' => Http::response(['ok' => true, 'comprobante_id' => 7])]);
        $u = new User;
        $u->forceFill(['id' => 1, 'empresa' => 1]);
        Auth::setUser($u);
    }

    private function enviar(array $conceptos)
    {
        $r = Request::create('/mi-suscripcion', 'POST', ['periodo' => '2026-12', 'conceptos' => $conceptos], [], [
            'archivo' => UploadedFile::fake()->image('pago.jpg'),
        ]);
        $r->setLaravelSession(app('session.store'));
        $this->app->instance('request', $r);

        return app(MiSuscripcionController::class)->store($r);
    }

    public function test_manda_al_portal_lo_que_el_cliente_esta_pagando()
    {
        try {
            $this->enviar(['mensualidad' => '500000', 'ia' => '150000', 'portafolio' => '200000', 'otros' => '', 'inventado' => '9']);
        } catch (\TypeError $e) {
            // La copia local (PortalComprobante) no se puede insertar en el
            // sqlite de pruebas; lo que se prueba es lo que viaja al portal.
        }

        Http::assertSent(function (ClientRequest $r) {
            $partes = collect($r->data())->pluck('contents', 'name');

            return $partes['conceptos[mensualidad]'] == 500000
                && $partes['conceptos[ia]'] == 150000
                && $partes['conceptos[portafolio]'] == 200000
                && ! $partes->has('conceptos[otros]')
                && ! $partes->has('conceptos[inventado]')
                && $partes['valor'] == 850000;
        });
    }

    public function test_sin_decir_que_paga_no_se_envia()
    {
        $this->expectException(ValidationException::class);
        $this->enviar([]);
    }
}
