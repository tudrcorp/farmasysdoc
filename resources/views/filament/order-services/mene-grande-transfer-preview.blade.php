@php
    /** @var list<array{product_id:int,name:string,code:string,ordered:float,available:float,to_transfer:float,status:string}> $lines */
    $fmt = fn (float $v): string => rtrim(rtrim(number_format($v, 3, ',', '.'), '0'), ',');
    $colors = [
        'completo' => ['#065f46', '#d1fae5'],
        'parcial' => ['#92400e', '#fef3c7'],
        'sin-existencia' => ['#9f1239', '#ffe4e6'],
        'no-existe' => ['#374151', '#e5e7eb'],
    ];
    $toSend = collect($lines)->where('to_transfer', '>', 0)->count();
    $problems = collect($lines)->where('status', '!=', 'completo')->count();
@endphp

<div style="display:flex;flex-direction:column;gap:12px;font-size:14px;">
    <p style="margin:0;">
        Origen <strong>{{ $origin }}</strong> → destino <strong>{{ $destination }}</strong>.
        Se trasladan <strong>{{ $toSend }}</strong> de {{ count($lines) }} productos.
        @if ($problems > 0)
            <span style="color:#b45309;">{{ $problems }} {{ $problems === 1 ? 'línea no va completa' : 'líneas no van completas' }}: quedarán como «no disponible» para IntegraCorp.</span>
        @endif
    </p>

    <div style="overflow-x:auto;border:1px solid rgba(0,0,0,.1);border-radius:10px;">
        <table style="width:100%;border-collapse:collapse;">
            <thead>
                <tr style="background:rgba(0,0,0,.04);text-align:left;">
                    <th style="padding:8px 10px;">Producto</th>
                    <th style="padding:8px 10px;text-align:right;">Pedido</th>
                    <th style="padding:8px 10px;text-align:right;">Disponible</th>
                    <th style="padding:8px 10px;text-align:right;">Se traslada</th>
                    <th style="padding:8px 10px;">Estado</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($lines as $line)
                    @php([$fg, $bg] = $colors[$line['status']] ?? ['#374151', '#e5e7eb'])
                    <tr style="border-top:1px solid rgba(0,0,0,.06);">
                        <td style="padding:8px 10px;">
                            <div style="font-weight:600;">{{ $line['name'] }}</div>
                            <div style="font-size:12px;opacity:.7;font-family:monospace;">{{ $line['code'] }}</div>
                        </td>
                        <td style="padding:8px 10px;text-align:right;">{{ $fmt($line['ordered']) }}</td>
                        <td style="padding:8px 10px;text-align:right;">{{ $fmt($line['available']) }}</td>
                        <td style="padding:8px 10px;text-align:right;font-weight:600;">{{ $fmt($line['to_transfer']) }}</td>
                        <td style="padding:8px 10px;">
                            <span style="display:inline-block;padding:2px 8px;border-radius:999px;font-size:12px;font-weight:600;color:{{ $fg }};background:{{ $bg }};">
                                {{ \App\Services\Inventory\MeneGrandeTransferBuilder::lineLabel($line['status']) }}
                            </span>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
