<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>{{ $title }} {{ $number }}</title>
    <style>
        * { box-sizing: border-box; }
        @page { margin: 14mm 14mm 16mm; }
        body { font-family: DejaVu Sans, sans-serif; color: #1c2833; font-size: 9.5pt; margin: 0; }
        .head { width: 100%; border-collapse: collapse; border-bottom: 3px solid {{ $accent }}; }
        .head td { vertical-align: middle; padding: 0 0 10px; }
        .logo { height: 46px; }
        .brand { font-size: 13pt; font-weight: 700; }
        .muted { color: #6b7a83; font-size: 8pt; line-height: 1.4; }
        .doc { text-align: right; }
        .doc .k { font-size: 8pt; letter-spacing: 1px; text-transform: uppercase; color: {{ $accent }}; font-weight: 700; }
        .doc .n { font-size: 15pt; font-weight: 700; margin-top: 2px; }
        h1 { font-size: 15pt; margin: 14px 0 2px; color: {{ $accent }}; }
        .lead { margin: 0 0 12px; color: #52616b; font-size: 9pt; }
        .void { border: 2px solid #c0392b; color: #c0392b; padding: 8px 12px; font-weight: 700; margin-bottom: 12px; }
        .cards { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
        .card { border: 1px solid #dfe6ea; background: #f7f9fa; padding: 8px 10px; vertical-align: top; width: 33.33%; }
        .card .label { font-size: 7pt; letter-spacing: .6px; text-transform: uppercase; color: {{ $accent }}; font-weight: 700; }
        .card .value { font-size: 10pt; font-weight: 700; margin-top: 2px; }
        .card .line { font-size: 8.5pt; margin-top: 2px; }
        table.items { width: 100%; border-collapse: collapse; table-layout: fixed; }
        table.items th { background: #12343b; color: #fff; font-size: 7.5pt; text-align: left; padding: 6px 7px; text-transform: uppercase; }
        table.items td { border-bottom: 1px solid #e6ecee; padding: 6px 7px; font-size: 9pt; word-wrap: break-word; }
        table.items tr.warn td { background: #fff8e6; }
        .num { text-align: right; white-space: nowrap; }
        .code { color: #7a8a92; font-size: 7.5pt; }
        .badge { font-size: 7.5pt; font-weight: 700; }
        .ok { color: #1e8449; } .partial { color: #b9770e; } .none { color: #c0392b; }
        .totals { width: 100%; border-collapse: collapse; margin-top: 10px; }
        .totals td { border: 1px solid #dfe6ea; padding: 6px 10px; text-align: center; width: 25%; }
        .totals .k { font-size: 7pt; text-transform: uppercase; color: #6b7a83; }
        .totals .v { font-size: 12pt; font-weight: 700; }
        .note { margin-top: 12px; border: 1px dashed {{ $accent }}; padding: 8px 10px; font-size: 8.5pt; }
        .signs { margin-top: 46px; width: 100%; border-collapse: collapse; }
        .signs td { padding: 0 14px; text-align: center; font-size: 8pt; color: #52616b; vertical-align: top; }
        .signs .rule { border-top: 1px solid #8fa3a9; padding-top: 4px; font-weight: 700; color: #1c2833; }
        .foot { margin-top: 18px; font-size: 7pt; color: #7a8a92; line-height: 1.45; }
    </style>
</head>
<body>
    @php
        $qty = static fn (mixed $value): string => rtrim(rtrim(number_format((float) $value, 3, ',', '.'), '0'), ',');
        $date = static function (mixed $value): string {
            try {
                return filled($value) ? \Illuminate\Support\Carbon::parse($value)->timezone(config('app.timezone'))->format('d/m/Y h:i a') : '—';
            } catch (\Throwable) {
                return '—';
            }
        };
        $isReceipt = $type === 'recibido';
        $lines = is_array($p['lines'] ?? null) ? $p['lines'] : [];
        $totals = is_array($p['totals'] ?? null) ? $p['totals'] : [];
        $statusLabel = static fn (?string $status): array => match ($status) {
            'completo' => ['Completo', 'ok'],
            'parcial' => ['Parcial', 'partial'],
            default => [$isReceipt ? 'No recibido' : 'Sin existencia', 'none'],
        };
    @endphp

    <table class="head">
        <tr>
            <td style="width: 60%;">
                @if ($logo)
                    <img src="{{ $logo }}" class="logo" alt=""><br>
                @endif
                <div class="brand">{{ $company_name }}</div>
                @if ($company_lines)
                    <div class="muted">{!! collect($company_lines)->map(fn ($line) => e($line))->implode('<br>') !!}</div>
                @endif
            </td>
            <td class="doc">
                <div class="k">{{ $title }}</div>
                <div class="n">{{ $number }}</div>
                <div class="muted">Emitida el {{ $date($issued_at) }}</div>
            </td>
        </tr>
    </table>

    <h1>{{ $title }} · Pedido de medicamentos</h1>
    <p class="lead">
        @if ($isReceipt)
            Constancia de que {{ $p['destination'] ?? 'la sucursal destino' }} recibió y aprobó los productos del traslado {{ $p['transfer_code'] ?? '' }}. Documento no fiscal.
        @else
            Constancia de los productos que salen de {{ $p['origin'] ?? 'Las Delicias' }} hacia {{ $p['destination'] ?? 'Sucursal destino' }} en el traslado {{ $p['transfer_code'] ?? '' }}. Documento no fiscal.
        @endif
    </p>

    @if ($status === 'anulado')
        <div class="void">ANULADA el {{ $date($voided_at) }} · {{ rtrim($void_reason ?: 'Sin motivo registrado', '.') }}. Esta nota ya no es válida.</div>
    @endif

    <table class="cards">
        <tr>
            <td class="card">
                <div class="label">Pedido</div>
                <div class="value">{{ $p['order_number'] ?? '—' }}</div>
                <div class="line">Orden de servicio: {{ $p['service_order_number'] ?? '—' }}</div>
                <div class="line">Traslado: {{ $p['transfer_code'] ?? '—' }}</div>
            </td>
            <td class="card" style="border-left: 0;">
                <div class="label">Origen → destino</div>
                <div class="value">{{ $p['origin'] ?? '—' }}</div>
                <div class="line">→ {{ $p['destination'] ?? '—' }}</div>
            </td>
            <td class="card" style="border-left: 0;">
                @if ($isReceipt)
                    <div class="label">Aprobación</div>
                    <div class="value">{{ $p['approved_by'] ?? $issued_by ?? '—' }}</div>
                    <div class="line">Aprobado: {{ $date($p['approved_at'] ?? $issued_at) }}</div>
                    <div class="line">Nota de entrega: {{ $p['delivery_number'] ?? '—' }}</div>
                @else
                    <div class="label">Despacho</div>
                    <div class="value">{{ $issued_by ?? '—' }}</div>
                    <div class="line">En proceso: {{ $date($issued_at) }}</div>
                    <div class="line">Transporta: {{ $p['delivery_person'] ?? '—' }}</div>
                @endif
            </td>
        </tr>
    </table>

    <table class="items">
        <thead>
            <tr>
                <th style="width: 6%;">#</th>
                <th style="width: {{ $isReceipt ? '42%' : '52%' }};">Producto</th>
                <th class="num" style="width: 12%;">Pedido</th>
                <th class="num" style="width: 12%;">Enviado</th>
                @if ($isReceipt)
                    <th class="num" style="width: 12%;">Recibido</th>
                @endif
                <th style="width: 16%;">Estado</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($lines as $index => $line)
                @php([$label, $class] = $statusLabel($line['status'] ?? null))
                <tr class="{{ ($line['status'] ?? null) !== 'completo' ? 'warn' : '' }}">
                    <td>{{ $index + 1 }}</td>
                    <td>{{ $line['name'] ?? '—' }}@if (filled($line['code'] ?? null))<br><span class="code">{{ $line['code'] }}</span>@endif</td>
                    <td class="num">{{ $qty($line['ordered'] ?? 0) }}</td>
                    <td class="num">{{ $qty($line['sent'] ?? 0) }}</td>
                    @if ($isReceipt)
                        <td class="num">{{ $qty($line['received'] ?? $line['sent'] ?? 0) }}</td>
                    @endif
                    <td><span class="badge {{ $class }}">{{ $label }}</span></td>
                </tr>
            @empty
                <tr><td colspan="{{ $isReceipt ? 6 : 5 }}">Sin productos.</td></tr>
            @endforelse
        </tbody>
    </table>

    <table class="totals">
        <tr>
            <td><div class="k">Productos</div><div class="v">{{ (int) ($totals['lines'] ?? count($lines)) }}</div></td>
            <td><div class="k">Unidades pedidas</div><div class="v">{{ $qty($totals['ordered_units'] ?? 0) }}</div></td>
            <td><div class="k">{{ $isReceipt ? 'Unidades recibidas' : 'Unidades enviadas' }}</div><div class="v">{{ $qty($isReceipt ? ($totals['received_units'] ?? $totals['sent_units'] ?? 0) : ($totals['sent_units'] ?? 0)) }}</div></td>
            <td><div class="k">Líneas incompletas</div><div class="v">{{ (int) ($totals['incomplete_lines'] ?? 0) }}</div></td>
        </tr>
    </table>

    @if ($isReceipt && filled($p['difference_note'] ?? null))
        <div class="note">
            <strong>Diferencia reportada antes de aprobar</strong>
            ({{ $p['difference_reported_by'] ?? 'IntegraCorp' }}, {{ $date($p['difference_reported_at'] ?? null) }}):
            {{ $p['difference_note'] }}
        </div>
    @endif

    @if (! $isReceipt && (int) ($totals['incomplete_lines'] ?? 0) > 0)
        <div class="note">Hay productos que no salen completos por falta de existencia en {{ $p['origin'] ?? 'Las Delicias' }}. Quedan señalados en la tabla.</div>
    @endif

    <table class="signs">
        <tr>
            @if ($isReceipt)
                <td style="width: 50%;"><div class="rule">Recibido por</div>{{ $p['destination'] ?? 'Sucursal destino' }}<br>Nombre, cédula y firma</td>
                <td style="width: 50%;"><div class="rule">Aprobado por</div>{{ $p['approved_by'] ?? $issued_by ?? 'IntegraCorp' }} · IntegraCorp</td>
            @else
                <td style="width: 33%;"><div class="rule">Entregado por</div>{{ $p['origin'] ?? 'Las Delicias' }}<br>{{ $issued_by ?? '' }}</td>
                <td style="width: 34%;"><div class="rule">Transportado por</div>{{ $p['delivery_person'] ?? 'Nombre, cédula y firma' }}</td>
                <td style="width: 33%;"><div class="rule">Recibido por</div>{{ $p['destination'] ?? 'Sucursal destino' }}<br>Nombre, cédula y firma</td>
            @endif
        </tr>
    </table>

    <div class="foot">
        {{ $title }} {{ $number }} emitida por Farmadoc el {{ $date($issued_at) }}. El contenido es una foto fija de ese momento: no cambia aunque después cambien productos o inventario.
        @if ($reconstructed)
            Nota emitida después del despacho con los datos registrados del traslado (pedido anterior a la emisión automática de notas).
        @endif
        @if ($generated_note)
            <br>{{ $generated_note }}
        @endif
    </div>
</body>
</html>
