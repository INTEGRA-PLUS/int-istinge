{{--
    «¿Qué estás pagando?» al adjuntar un comprobante a Integra. Un mismo pago
    puede traer la mensualidad y otras cosas (IA, implementación, WhatsApp,
    portafolio…); el portal separa la plata que no es de Integra. El total es
    la suma. Va dentro de cualquier <form> que mande a mi-suscripcion.store.
--}}
@php
    $conceptosPago = \App\Http\Controllers\MiSuscripcionController::CONCEPTOS;
@endphp
<div data-conceptos-pago style="flex-basis:100%; width:100%; margin:0 0 8px; text-align:left;">
    <div style="font-size:12px; font-weight:600; margin-bottom:4px; color:#334155;">¿Qué estás pagando? Escribe el valor de cada cosa *</div>
    <div style="display:grid; grid-template-columns:repeat(auto-fill, minmax(210px, 1fr)); gap:5px;">
        @foreach ($conceptosPago as $clave => $etiqueta)
            <label style="display:flex; align-items:center; gap:6px; margin:0; padding:3px 8px; border:1px solid #e2e8f0; border-radius:6px; background:#fff; font-weight:400;">
                <span style="flex:1; font-size:12px; color:#64748b;">{{ $etiqueta }}</span>
                <input type="number" min="0" step="1" name="conceptos[{{ $clave }}]" value="{{ old('conceptos.'.$clave) }}" placeholder="0"
                    oninput="(function(c){var t=0;c.querySelectorAll('input[name^=conceptos]').forEach(function(i){t+=Number(i.value)||0});c.querySelector('[data-total]').textContent='$'+t.toLocaleString('es-CO');})(this.closest('[data-conceptos-pago]'))"
                    style="width:100px; border:0; outline:0; text-align:right; font-size:12px; background:transparent;">
            </label>
        @endforeach
    </div>
    <div style="font-size:12px; margin-top:4px; color:#334155;">Total del pago: <b data-total>$0</b></div>
    @if (isset($errors) && $errors->has('conceptos'))
        <div style="font-size:12px; color:#be123c; margin-top:2px;">{{ $errors->first('conceptos') }}</div>
    @endif
</div>
