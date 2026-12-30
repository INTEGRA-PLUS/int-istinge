<?php

namespace App;

use Illuminate\Database\Eloquent\Model;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Auth;
use App\User;

class Plantilla extends Model
{
    protected $table = "plantillas";
    protected $primaryKey = 'id';
    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'id', 'nro', 'tipo', 'clasificacion', 'title', 'contenido', 'archivo', 'status', 'created_by', 'updated_by', 'created_at', 'updated_at', 'body_text', 'lectura', 'empresa', 'language', 'body_dinamic', 'body_header', 'preferida_cron_factura', 'preferida_tirilla'
    ];

    public function created_by()
    {
        return User::find($this->created_by);
    }

    public function updated_by()
    {
        return User::find($this->update_by);
    }

    public function status($class = false)
    {
        if($class){
            return ($this->status == 1) ? 'success font-weight-bold' : 'danger font-weight-bold';
        }
        return ($this->status == 1) ? 'Activa' : 'Desactivada';
    }

    /**
     * Qué dice Meta de cada plantilla (`estado_meta`). NULL = no se sabe (hecha a mano o aún
     * sin sincronizar) y se deja usar, como siempre.
     */
    const ESTADOS_META = [
        'APPROVED'  => 'Aprobada por Meta',
        'PENDING'   => 'En revisión de Meta',
        'IN_APPEAL' => 'En revisión de Meta',
        'REJECTED'  => 'Rechazada por Meta',
        'PAUSED'    => 'Pausada por Meta',
        'DISABLED'  => 'Deshabilitada por Meta',
    ];

    /** La columna la crea `whatsapp:sincronizar-plantillas` la primera vez que corre. */
    public static function hayEstadoMeta()
    {
        return Schema::hasColumn('plantillas', 'estado_meta');
    }

    public function enRevision()
    {
        return $this->tipo == 3 && in_array($this->estado_meta, ['PENDING', 'IN_APPEAL'], true);
    }

    /** Texto del estado en Meta, o null si no se sabe. */
    public function estadoMeta()
    {
        if (!$this->estado_meta) {
            return null;
        }
        return self::ESTADOS_META[$this->estado_meta] ?? 'Sin aprobar por Meta';
    }

    /** Por qué Meta no deja enviarla todavía. Null si se puede (o no se sabe). */
    public function motivoNoEnviable()
    {
        if ($this->tipo != 3 || !$this->estado_meta || $this->estado_meta === 'APPROVED') {
            return null;
        }
        $motivos = [
            'REJECTED' => 'fue rechazada por Meta. Corríjala en Meta o use otra.',
            'PAUSED'   => 'está pausada por Meta porque varios clientes la marcaron como no deseada. Use otra mientras tanto.',
            'DISABLED' => 'fue deshabilitada por Meta. Cree una nueva con otro texto.',
        ];
        $motivo = $this->enRevision()
            ? 'todavía la está revisando Meta y no se puede usar. Suele tardar de minutos a un día; se habilita sola cuando la aprueben.'
            : ($motivos[$this->estado_meta] ?? 'no está aprobada por Meta. Use otra.');

        return "La plantilla «{$this->title}» {$motivo}";
    }

    /** Las que se pueden escoger para enviar: ni en revisión, ni rechazadas, ni pausadas. */
    public function scopeElegibles($query)
    {
        if (!self::hayEstadoMeta()) {
            return $query;
        }
        return $query->where(function ($q) {
            $q->where('tipo', '<>', 3)->orWhereNull('estado_meta')->orWhere('estado_meta', 'APPROVED');
        });
    }

    /** Las activas que Meta aún no deja usar, para nombrarlas junto al selector. */
    public static function sinAprobar($empresaId)
    {
        if (!self::hayEstadoMeta()) {
            return [];
        }
        return self::where('empresa', $empresaId)->where('tipo', 3)->where('status', 1)
            ->whereNotNull('estado_meta')->where('estado_meta', '<>', 'APPROVED')->orderBy('title')->get()
            ->map(function ($p) {
                return $p->title . ' (' . $p->estadoMeta() . ')';
            })->values()->all();
    }

    public function tipo()
    {
        if($this->tipo==0){
            return 'SMS';
        }elseif($this->tipo==1){
            return 'EMAIL';
        }elseif($this->tipo==2){
            return 'WHATSAPP';
        }else if($this->tipo==3){
            return 'META';
        }
    }

    /**
     * Procesa el contenido de la plantilla reemplazando los placeholders {{1}}, {{2}}, etc.
     * con los valores del array body_text. No modifica el valor en base de datos.
     *
     * @return string Contenido procesado con valores reemplazados
     */
    public function procesarContenido()
    {
        $contenido = $this->contenido;

        // Si no hay body_text, retornar contenido sin procesar
        if (empty($this->body_text)) {
            return $contenido;
        }

        // Decodificar body_text si está en formato JSON
        $bodyTextValues = is_string($this->body_text) ? json_decode($this->body_text, true) : $this->body_text;

        // Si body_text es un array, tomar el primer elemento
        if (is_array($bodyTextValues) && isset($bodyTextValues[0]) && is_array($bodyTextValues[0])) {
            $bodyTextValues = $bodyTextValues[0];
        }

        // Si no es un array válido, retornar contenido sin procesar
        if (!is_array($bodyTextValues)) {
            return $contenido;
        }

        // Reemplazar placeholders {{1}}, {{2}}, etc. con los valores del array
        foreach ($bodyTextValues as $index => $value) {
            $placeholder = '{{' . ($index + 1) . '}}';
            $contenido = str_replace($placeholder, $value, $contenido);
        }

        return $contenido;
    }
}
