{{-- Factura electrónica de la suscripción a Integra, ya aprobada por la DIAN.
     La entrega el Integra Portal cuando la emite; se muestra la del último mes.
     Durante el plazo de pago, la del mes sale dentro del aviso de cobro. --}}
@php
    $facturaElectronica = \App\PortalFacturaElectronica::ultima();
    // Mientras corre el plazo de pago, la del mes se descarga desde ese aviso.
    if ($facturaElectronica && \App\PortalPlazoPago::vigente() && \App\PortalFacturaElectronica::delMes()) {
        $facturaElectronica = null;
    }
@endphp

@if ($facturaElectronica)
    @php
        $feMes = \Carbon\Carbon::parse($facturaElectronica->periodo)->locale('es')->isoFormat('MMMM [de] YYYY');
    @endphp
    <div class="mb-3" style="border:1px solid rgba(16,185,129,.4); border-left:4px solid #10b981; background:rgba(16,185,129,.05); border-radius:10px; padding:14px 16px;">
        <div style="display:flex; flex-wrap:wrap; gap:12px; align-items:center;">
            <i class="fas fa-file-invoice" style="color:#10b981; font-size:22px;"></i>
            <div style="flex:1; min-width:220px;">
                <div style="font-weight:700; margin-bottom:2px;">Tu factura electrónica de {{ $feMes }} ya está disponible</div>
                <div style="font-size:.9rem; color:#475569;">
                    Factura N° <b>{{ $facturaElectronica->numero }}</b>
                    @if ($facturaElectronica->total !== null)
                        · ${{ number_format((float) $facturaElectronica->total, 0, ',', '.') }}
                    @endif
                    · Integra Colombia Software S.A.S.
                </div>
            </div>
            <a href="{{ $facturaElectronica->url }}" target="_blank" rel="noopener noreferrer"
               style="display:inline-flex; align-items:center; gap:6px; padding:8px 14px; border-radius:8px; background:#10b981; color:#fff; font-size:13px; font-weight:700; text-decoration:none;">
                <i class="fas fa-download"></i> Descargar factura
            </a>
        </div>
    </div>
@endif
