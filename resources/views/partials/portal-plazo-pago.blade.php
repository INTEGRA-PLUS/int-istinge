{{-- Aviso de cobro de la suscripción a Integra: cuenta regresiva del corte
     (fijado desde el Integra Portal), los medios de pago y, si ya se emitió
     ante la DIAN, la factura electrónica del mes para descargarla aquí mismo.
     A los clientes a los que no se les emite factura les sale solo el contador
     y los medios de pago. No se puede cerrar: desaparece sola cuando el mes
     queda cubierto (comprobante enviado aquí mismo o pago confirmado por Integra). --}}
@php
    $plazoLimite = \App\PortalPlazoPago::vigente();
@endphp

@if ($plazoLimite)
    @php
        $plazoFactura = \App\PortalFacturaElectronica::delMes();
        $plazoMes = strtoupper(rtrim(\Carbon\Carbon::now()->locale('es')->isoFormat('MMM'), '.')) . '/' . date('Y');
        $plazoMedios = [
            ['tipo' => 'Ahorros Bancolombia', 'numero' => '42081411021', 'titular' => 'Ximena Herrera V.', 'icono' => 'fa-university'],
            ['tipo' => 'Nequi', 'numero' => '3206909290', 'titular' => null, 'icono' => 'fa-mobile-alt'],
            ['tipo' => 'Bre-B', 'numero' => '3206909290', 'titular' => null, 'icono' => 'fa-mobile-alt'],
            ['tipo' => 'Ahorros Bancolombia', 'numero' => '24900001066', 'titular' => 'Integra Colombia Software', 'icono' => 'fa-university'],
        ];
    @endphp
    <div id="portal-plazo" data-limite="{{ $plazoLimite }}" class="mb-3"
         style="border:1px solid rgba(225,29,72,.35); border-left:4px solid #e11d48; background:rgba(225,29,72,.05); border-radius:10px; padding:14px 16px;">
        <div style="display:flex; flex-wrap:wrap; gap:14px; align-items:center;">
            <div style="flex:1; min-width:240px; display:flex; gap:12px; align-items:flex-start;">
                <i class="fas fa-stopwatch" style="color:#e11d48; font-size:20px; margin-top:2px;"></i>
                <div>
                    <div id="portal-plazo-titulo" style="font-weight:700; margin-bottom:2px;">Estimado(a) cliente, su factura del mes {{ $plazoMes }} se encuentra disponible para pago</div>
                    <div id="portal-plazo-texto" style="font-size:.9rem; line-height:1.5; color:#475569;">
                        Fecha límite: <b id="portal-plazo-cuando"></b> · corte automático.
                    </div>
                    <div style="font-size:.8rem; color:#64748b;">Si ya pagó, haga caso omiso a este mensaje.</div>
                </div>
            </div>
            <div id="portal-plazo-reloj" style="display:flex; gap:6px;">
                @foreach (['d' => 'días', 'h' => 'horas', 'm' => 'min', 's' => 'seg'] as $k => $etq)
                    <div data-bloque="{{ $k }}" style="min-width:56px; text-align:center; background:#fff; border:1px solid rgba(225,29,72,.2); border-radius:8px; padding:6px 8px;">
                        <div data-valor="{{ $k }}" style="font-size:22px; font-weight:800; color:#e11d48; line-height:1; font-variant-numeric:tabular-nums;">--</div>
                        <div style="font-size:10px; text-transform:uppercase; color:#94a3b8; margin-top:3px;">{{ $etq }}</div>
                    </div>
                @endforeach
            </div>
        </div>

        @if ($plazoFactura)
            <div style="margin-top:10px; display:flex; flex-wrap:wrap; gap:10px; align-items:center; padding:8px 12px; border:1px solid rgba(16,185,129,.4); border-radius:8px; background:rgba(16,185,129,.06);">
                <div style="flex:1; min-width:200px; font-size:.9rem;">
                    <i class="fas fa-file-invoice" style="color:#10b981;"></i>
                    <b>Factura electrónica N° {{ $plazoFactura->numero }}</b>
                    @if ($plazoFactura->total !== null)
                        <span style="color:#64748b;">· ${{ number_format((float) $plazoFactura->total, 0, ',', '.') }}</span>
                    @endif
                </div>
                <a href="{{ $plazoFactura->url }}" target="_blank" rel="noopener noreferrer"
                   style="display:inline-flex; align-items:center; gap:6px; padding:6px 12px; border-radius:7px; background:#10b981; color:#fff; font-size:12px; font-weight:700; text-decoration:none;">
                    <i class="fas fa-download"></i> Descargar factura
                </a>
            </div>
        @endif

        <div style="margin-top:10px;">
            <div style="font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:.04em; color:#64748b; margin-bottom:6px;">Medios de pago</div>
            <div style="display:flex; flex-wrap:wrap; gap:8px;">
                @foreach ($plazoMedios as $medio)
                    <div style="flex:1 1 200px; display:flex; align-items:center; gap:10px; padding:8px 10px; border:1px solid #e2e8f0; border-radius:8px; background:rgba(255,255,255,.7);">
                        <i class="fas {{ $medio['icono'] }}" style="color:#94a3b8;"></i>
                        <div style="flex:1; line-height:1.25;">
                            <div style="font-size:10px; text-transform:uppercase; color:#94a3b8;">{{ $medio['tipo'] }}</div>
                            <div style="font-family:monospace; font-size:14px; font-weight:700;">{{ $medio['numero'] }}</div>
                            @if ($medio['titular'])
                                <div style="font-size:11px; color:#64748b;">{{ $medio['titular'] }}</div>
                            @endif
                        </div>
                        <button type="button" title="Copiar número" data-copiar="{{ $medio['numero'] }}"
                                style="border:0; background:transparent; color:#94a3b8; cursor:pointer; padding:4px;">
                            <i class="far fa-copy"></i>
                        </button>
                    </div>
                @endforeach
            </div>
        </div>

        <form action="{{ route('mi-suscripcion.store') }}" method="POST" enctype="multipart/form-data"
              style="margin-top:10px; display:flex; flex-wrap:wrap; gap:8px; align-items:center; padding:8px 10px; border:1px solid #e2e8f0; border-radius:8px; background:rgba(255,255,255,.6);">
            {{ csrf_field() }}
            <input type="hidden" name="periodo" value="{{ date('Y-m') }}">
            <input type="hidden" name="observaciones" value="Enviado desde el contador de plazo de pago">
            @include('partials.portal-conceptos-pago')
            <input type="file" name="archivo" accept=".jpg,.jpeg,.png,.webp,.pdf" required style="font-size:12px; color:#64748b; max-width:260px;">
            <button type="submit" style="padding:6px 14px; border-radius:7px; border:0; background:#e11d48; color:#fff; font-size:12px; font-weight:700; cursor:pointer;">
                <i class="fas fa-paper-plane"></i> Enviar comprobante
            </button>
        </form>
    </div>

    <script>
        (function () {
            var caja = document.getElementById('portal-plazo');
            if (!caja) return;
            var limite = new Date(caja.dataset.limite).getTime();
            var dos = function (n) { return (n < 10 ? '0' : '') + n; };
            var cuando = document.getElementById('portal-plazo-cuando');
            try {
                var zona = { timeZone: 'America/Bogota' };
                cuando.textContent = new Date(limite).toLocaleDateString('es-CO', Object.assign({ weekday: 'long', day: 'numeric', month: 'long' }, zona))
                    + ', ' + new Date(limite).toLocaleTimeString('es-CO', Object.assign({ hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }, zona)) + ' hrs';
            } catch (e) {
                cuando.textContent = new Date(limite).toLocaleString();
            }
            Array.prototype.forEach.call(caja.querySelectorAll('[data-copiar]'), function (b) {
                b.addEventListener('click', function () {
                    if (!navigator.clipboard) return;
                    navigator.clipboard.writeText(b.dataset.copiar).then(function () {
                        b.innerHTML = '<i class="fas fa-check" style="color:#10b981;"></i>';
                        setTimeout(function () { b.innerHTML = '<i class="far fa-copy"></i>'; }, 1500);
                    });
                });
            });
            var poner = function (k, v) { caja.querySelector('[data-valor="' + k + '"]').textContent = v; };
            var tic = function () {
                var resta = Math.max(0, limite - Date.now());
                if (resta === 0) {
                    document.getElementById('portal-plazo-reloj').style.display = 'none';
                    document.getElementById('portal-plazo-titulo').textContent = 'El plazo de pago de su factura de {{ $plazoMes }} venció';
                    document.getElementById('portal-plazo-texto').textContent = 'Su servicio puede ser suspendido en cualquier momento por corte automático. Envíe el comprobante para evitarlo.';
                    clearInterval(t);
                    return;
                }
                var s = Math.floor(resta / 1000), d = Math.floor(s / 86400);
                caja.querySelector('[data-bloque="d"]').style.display = d > 0 ? '' : 'none';
                poner('d', d);
                poner('h', dos(Math.floor((s % 86400) / 3600)));
                poner('m', dos(Math.floor((s % 3600) / 60)));
                poner('s', dos(s % 60));
            };
            var t = setInterval(tic, 1000);
            tic();
        })();
    </script>
@endif
