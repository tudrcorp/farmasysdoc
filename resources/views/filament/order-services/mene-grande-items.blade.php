@php
    /** @var \App\Models\OrderService $service */
    $service = $getRecord();
    $order = $service->order;
    $transfer = $order ? \App\Support\Orders\MeneGrandeOrderFlow::currentTransfer($order) : null;
    $hasTransfer = $transfer !== null && $transfer->status !== \App\Enums\ProductTransferStatus::Cancelled;
    $fmt = fn ($v): string => rtrim(rtrim(number_format((float) $v, 3, ',', '.'), '0'), ',');

    if ($hasTransfer) {
        $lines = array_map(fn (array $l): array => [
            'name' => $l['name'], 'code' => $l['code'], 'ordered' => $l['ordered'],
            'second' => $l['transferred'], 'status' => $l['status'],
        ], \App\Support\Orders\MeneGrandeOrderFlow::comparison($order, $transfer));
        $secondLabel = 'En el traslado';
    } else {
        $lines = $order ? array_map(fn (array $l): array => [
            'name' => $l['name'], 'code' => $l['code'], 'ordered' => $l['ordered'],
            'second' => $l['available'], 'status' => $l['status'],
        ], app(\App\Services\Inventory\MeneGrandeTransferBuilder::class)->preview($order)) : [];
        $secondLabel = 'Disponible en Las Delicias';
    }

    $labels = [
        'completo' => 'Completo', 'parcial' => 'Parcial', 'no-disponible' => 'No disponible',
        'sin-existencia' => 'Sin existencia', 'no-existe' => 'No existe o inactivo',
    ];
    $colors = [
        'completo' => ['#065f46', '#d1fae5'], 'parcial' => ['#92400e', '#fef3c7'],
        'no-disponible' => ['#9f1239', '#ffe4e6'], 'sin-existencia' => ['#9f1239', '#ffe4e6'],
        'no-existe' => ['#374151', '#e5e7eb'],
    ];
    $units = array_sum(array_column($lines, 'ordered'));
    $problems = count(array_filter($lines, fn (array $l): bool => $l['status'] !== 'completo'));
@endphp

<div style="display:flex;flex-direction:column;gap:10px;font-size:14px;">
    <div style="display:flex;flex-wrap:wrap;gap:16px;opacity:.85;">
        <span><strong>{{ count($lines) }}</strong> {{ count($lines) === 1 ? 'producto' : 'productos' }}</span>
        <span><strong>{{ $fmt($units) }}</strong> unidades pedidas</span>
        @if ($problems > 0)
            <span style="color:#b45309;font-weight:600;">{{ $problems }} {{ $problems === 1 ? 'línea no va completa' : 'líneas no van completas' }}</span>
        @endif
    </div>

    <div style="overflow-x:auto;border:1px solid rgba(127,127,127,.25);border-radius:10px;">
        <table style="width:100%;border-collapse:collapse;">
            <thead>
                <tr style="background:rgba(127,127,127,.08);text-align:left;">
                    <th style="padding:8px 12px;">#</th>
                    <th style="padding:8px 12px;">Producto</th>
                    <th style="padding:8px 12px;text-align:right;">Pedido</th>
                    <th style="padding:8px 12px;text-align:right;">{{ $secondLabel }}</th>
                    <th style="padding:8px 12px;">Estado</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($lines as $i => $line)
                    @php([$fg, $bg] = $colors[$line['status']] ?? ['#374151', '#e5e7eb'])
                    <tr style="border-top:1px solid rgba(127,127,127,.15);">
                        <td style="padding:8px 12px;opacity:.6;">{{ $i + 1 }}</td>
                        <td style="padding:8px 12px;">
                            <div style="font-weight:600;">{{ $line['name'] }}</div>
                            <div style="font-size:12px;opacity:.7;font-family:monospace;">{{ $line['code'] }}</div>
                        </td>
                        <td style="padding:8px 12px;text-align:right;font-weight:600;">{{ $fmt($line['ordered']) }}</td>
                        <td style="padding:8px 12px;text-align:right;">{{ $fmt($line['second']) }}</td>
                        <td style="padding:8px 12px;">
                            <span style="display:inline-block;padding:2px 8px;border-radius:999px;font-size:12px;font-weight:600;color:{{ $fg }};background:{{ $bg }};">
                                {{ $labels[$line['status']] ?? $line['status'] }}
                            </span>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" style="padding:12px;text-align:center;opacity:.7;">El pedido no tiene productos.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
