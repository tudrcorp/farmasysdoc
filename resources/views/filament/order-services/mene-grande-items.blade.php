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
    $manual = $order ? \App\Support\Orders\MeneGrandeManualItems::clean($order->manual_items) : [];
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
                    <tr><td colspan="5" style="padding:12px;text-align:center;opacity:.7;">Sin productos del catálogo: este pedido solo trae no catalogados (abajo).</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($order?->manual_resolved_at)
        <div style="border-radius:10px;padding:10px 12px;background:rgba(16,185,129,.10);border:1px solid rgba(16,185,129,.35);">
            <strong>Atendido</strong> por {{ $order->manual_resolved_by ?? '—' }} el {{ $order->manual_resolved_at->format('d/m/Y h:i a') }}.
            @if (filled($order->manual_resolution_note))
                <div style="margin-top:4px;opacity:.85;">{{ $order->manual_resolution_note }}</div>
            @endif
        </div>
    @endif

    @if ($manual !== [])
        <div style="display:flex;flex-direction:column;gap:6px;margin-top:6px;">
            <div style="font-weight:600;">Productos no catalogados ({{ count($manual) }})</div>
            <div style="font-size:13px;opacity:.8;">IntegraCorp los escribió a mano porque no existen en Farmadoc. Son solo informativos: no van en el traslado; gestiónelos aparte.</div>
            <div style="overflow-x:auto;border:1px solid rgba(180,83,9,.35);border-radius:10px;">
                <table style="width:100%;border-collapse:collapse;">
                    <thead>
                        <tr style="background:rgba(245,158,11,.10);text-align:left;">
                            <th style="padding:8px 12px;">#</th>
                            <th style="padding:8px 12px;">Nombre</th>
                            <th style="padding:8px 12px;">Principio activo</th>
                            <th style="padding:8px 12px;">Código</th>
                            <th style="padding:8px 12px;text-align:right;">Pedido</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($manual as $i => $line)
                            <tr style="border-top:1px solid rgba(127,127,127,.15);">
                                <td style="padding:8px 12px;opacity:.6;">{{ $i + 1 }}</td>
                                <td style="padding:8px 12px;font-weight:600;">{{ $line['name'] ?? '—' }}</td>
                                <td style="padding:8px 12px;">{{ $line['active_ingredient'] ?? '—' }}</td>
                                <td style="padding:8px 12px;font-family:monospace;font-size:12px;">{{ $line['code'] ?? '—' }}</td>
                                <td style="padding:8px 12px;text-align:right;font-weight:600;">{{ $fmt($line['quantity']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    @php($additions = is_array($order?->external_additions) ? $order->external_additions : [])
    @if ($additions !== [])
        <div style="font-size:13px;opacity:.85;display:flex;flex-direction:column;gap:2px;">
            <div style="font-weight:600;">Agregado después por IntegraCorp (fallas de inventario)</div>
            @foreach ($additions as $addition)
                <div>
                    {{ isset($addition['at']) ? \Illuminate\Support\Carbon::parse($addition['at'])->timezone(config('app.timezone'))->format('d/m/Y h:i a') : '—' }}
                    · {{ $addition['requested_by'] ?? 'IntegraCorp' }}:
                    {{ count($addition['items'] ?? []) }} del catálogo, {{ count($addition['manual_items'] ?? []) }} no catalogado(s)
                    <span style="font-family:monospace;opacity:.7;">({{ $addition['reference'] ?? '' }})</span>
                </div>
            @endforeach
        </div>
    @endif
</div>
