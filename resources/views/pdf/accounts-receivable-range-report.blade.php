<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Cuentas por cobrar — {{ $from->format('d/m/Y') }} – {{ $until->format('d/m/Y') }}</title>
    <style>
        @page { margin: 12mm 10mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 8pt; color: #1a1a1a; margin: 0; }
        h1 { font-size: 14pt; color: #0e5c5f; margin: 0 0 4px; }
        .meta { font-size: 8pt; color: #444; margin-bottom: 10px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #ccc; padding: 3px 5px; vertical-align: top; }
        th { background: #f0fafb; text-align: left; }
        .num { text-align: right; white-space: nowrap; }
        tfoot td { font-weight: bold; background: #f7f7f7; }
    </style>
</head>
<body>
    <h1>Cuentas por cobrar</h1>
    <div class="meta">
        Emisión del {{ $from->format('d/m/Y') }} al {{ $until->format('d/m/Y') }}
        · Generado el {{ $generatedAt }}
        · {{ count($rows) }} {{ count($rows) === 1 ? 'cuenta' : 'cuentas' }}
    </div>
    <table>
        <thead>
            <tr>
                @foreach ($headings as $heading)
                    <th @class(['num' => $loop->index >= 7])>{{ $heading }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>
                    @foreach ($row as $index => $value)
                        <td @class(['num' => $index >= 7])>
                            @if ($index >= 7)
                                {{ number_format((float) $value, 2, ',', '.') }}
                            @else
                                {{ filled($value) ? $value : '—' }}
                            @endif
                        </td>
                    @endforeach
                </tr>
            @empty
                <tr>
                    <td colspan="{{ count($headings) }}">No hay cuentas por cobrar en este rango.</td>
                </tr>
            @endforelse
        </tbody>
        @if ($rows !== [])
            <tfoot>
                <tr>
                    <td colspan="7">Totales</td>
                    <td class="num">{{ number_format($totals['sale'], 2, ',', '.') }}</td>
                    <td class="num">{{ number_format($totals['paid'], 2, ',', '.') }}</td>
                    <td class="num">{{ number_format($totals['balance'], 2, ',', '.') }}</td>
                    <td class="num">{{ number_format($totals['ves'], 2, ',', '.') }}</td>
                </tr>
            </tfoot>
        @endif
    </table>
</body>
</html>
