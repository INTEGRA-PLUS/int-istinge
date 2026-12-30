<?php

namespace App\Services;

use App\Instance;
use App\Plantilla;
use App\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Trae las plantillas de Meta con su estado real (aprobada, en revisión, rechazada…).
 *
 * Lo usan el botón de Configuración y `whatsapp:sincronizar-plantillas` (cada 15 min).
 * Antes vivía en ConfiguracionController, ignoraba el estado y leía solo la primera
 * página: las plantillas en revisión se veían «Activas» y los recibos no salían
 * (mismo caso que picontel en Integra 2.0, 29-12-2026).
 */
class SincronizarPlantillasMeta
{
    const URL = 'https://graph.facebook.com/v23.0/';

    /** Freno por si Meta repite el cursor. */
    const MAX_PAGINAS = 30;

    /** @return array{ok: bool, message: string, nuevas: int, actualizadas: int} */
    public function sincronizar($empresa, $usuarioId = null)
    {
        if (empty($empresa->whatsapp_business_account_id)) {
            return $this->fallo('Debe configurar el WhatsApp Business Account ID primero');
        }

        $instance = Instance::where('company_id', $empresa->id)->where('meta', 0)->where('activo', 1)->first();
        if (!$instance || empty($instance->access_token)) {
            return $this->fallo('El token de acceso no está configurado en la instancia de Meta');
        }

        $plantillas = [];
        $despues = null;
        for ($pagina = 0; $pagina < self::MAX_PAGINAS; $pagina++) {
            try {
                $r = Http::withToken($instance->access_token)->timeout(30)->get(
                    self::URL . $empresa->whatsapp_business_account_id . '/message_templates',
                    array_filter(['limit' => 100, 'after' => $despues])
                );
            } catch (\Throwable $e) {
                Log::error('Error al conectar con Meta para obtener plantillas: ' . $e->getMessage());
                return $this->fallo('Error al conectar con la API de Facebook: ' . $e->getMessage());
            }

            $datos = $r->json();
            // Si falla una página no se guarda nada: una lista a medias confunde más.
            if (!$r->successful()) {
                return $this->fallo($this->errorDeMeta($r->status(), $datos, $empresa));
            }
            if (!isset($datos['data']) || !is_array($datos['data'])) {
                return $this->fallo('La respuesta de la API no contiene plantillas');
            }
            $plantillas = array_merge($plantillas, $datos['data']);

            $siguiente = $datos['paging']['cursors']['after'] ?? null;
            if (empty($datos['paging']['next']) || !$siguiente || $siguiente === $despues) {
                break;
            }
            $despues = $siguiente;
        }

        return $this->guardar($empresa, $plantillas, $usuarioId);
    }

    private function guardar($empresa, array $plantillas, $usuarioId)
    {
        // Aquí hay una fila por nombre aunque en Meta esté en varios idiomas: manda
        // la aprobada, que es la que se puede enviar.
        $porNombre = [];
        foreach ($plantillas as $t) {
            if (!isset($t['name'], $t['components'])) {
                continue;
            }
            $anterior = $porNombre[$t['name']] ?? null;
            if (!$anterior || ($t['status'] ?? '') === 'APPROVED' || ($anterior['status'] ?? '') !== 'APPROVED') {
                $porNombre[$t['name']] = $t;
            }
        }

        $conEstado = Plantilla::hayEstadoMeta();
        $nro = (int) Plantilla::where('empresa', $empresa->id)->max('nro');
        $creador = $usuarioId ?: User::where('empresa', $empresa->id)->orderBy('id')->value('id');
        $nuevas = $actualizadas = 0;

        foreach ($porNombre as $nombre => $t) {
            $cuerpo = $encabezado = null;
            foreach ($t['components'] as $c) {
                $tipo = strtoupper($c['type'] ?? '');
                if ($tipo === 'BODY') {
                    $cuerpo = $c;
                } elseif ($tipo === 'HEADER') {
                    $encabezado = $c;
                }
            }
            if (!$cuerpo || !isset($cuerpo['text'])) {
                continue;
            }

            $p = Plantilla::where('empresa', $empresa->id)->where('title', (string) $nombre)->where('lectura', 1)->first();
            $esNueva = !$p;
            if ($esNueva) {
                $p = new Plantilla();
                $p->nro = ++$nro;
                $p->empresa = $empresa->id;
                $p->title = (string) $nombre;
                $p->lectura = 1;
                $p->status = 1;
                $p->created_by = $creador;
            } elseif ($usuarioId) {
                // Solo el botón reactiva; la tarea automática respeta lo que apagaron.
                $p->status = 1;
                $p->updated_by = $usuarioId;
            }

            $p->tipo = 3;
            $p->clasificacion = 'Notificación';
            $p->contenido = $cuerpo['text'];
            $p->body_text = json_encode([$cuerpo['example']['body_text'][0] ?? []]);
            $p->body_header = ($encabezado['format'] ?? null) === 'DOCUMENT' ? 'DOCUMENT' : null;
            $p->language = $t['language'] ?? 'en';
            if ($conEstado) {
                $p->estado_meta = !empty($t['status']) ? substr(strtoupper($t['status']), 0, 30) : null;
            }
            $p->save();
            $esNueva ? $nuevas++ : $actualizadas++;
        }

        return [
            'ok' => true, 'nuevas' => $nuevas, 'actualizadas' => $actualizadas,
            'message' => "Plantillas procesadas correctamente. Nuevas: {$nuevas}, Actualizadas: {$actualizadas}",
        ];
    }

    private function errorDeMeta($http, $datos, $empresa)
    {
        $error = is_array($datos) ? ($datos['error'] ?? []) : [];
        $texto = $error['message'] ?? '';
        Log::error("Error HTTP al obtener plantillas WhatsApp: {$http} - {$texto}", ['waba' => $empresa->whatsapp_business_account_id]);

        if (($error['code'] ?? null) == 100
            && (stripos($texto, 'WhatsAppBusinessPhoneNumber') !== false || stripos($texto, 'message_templates') !== false)) {
            return 'El ID configurado es incorrecto. Está usando un "Phone Number ID" en lugar de un "WhatsApp Business Account ID" (WABA ID). '
                . 'Para obtener las plantillas, necesita el WABA ID. Puede encontrarlo en su cuenta de Meta Business Manager, '
                . 'en la sección de WhatsApp Business Account. El WABA ID es diferente al Phone Number ID que se usa para enviar mensajes.';
        }

        return "Error en la respuesta de la API de Facebook (Código: {$http})" . ($texto !== '' ? '. ' . $texto : '');
    }

    private function fallo($mensaje)
    {
        return ['ok' => false, 'message' => $mensaje, 'nuevas' => 0, 'actualizadas' => 0];
    }
}
