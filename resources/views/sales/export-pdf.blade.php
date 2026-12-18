<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 14mm 12mm; }
        body { font-family: DejaVu Sans, sans-serif; color: #2a2620; font-size: 9pt; margin: 0; }
        h1 { font-size: 16pt; margin: 0 0 4pt; }
        .meta { color: #6b645a; font-size: 8.5pt; margin: 0 0 12pt; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border-bottom: 1px solid #ddd6c8; padding: 5pt 4pt; text-align: left; vertical-align: top; }
        th { font-size: 7.5pt; text-transform: uppercase; letter-spacing: 0.04em; color: #6b645a; }
        td { font-size: 8pt; }
        .num { text-align: right; white-space: nowrap; }
        tfoot td { font-weight: bold; border-top: 2px solid #2a2620; border-bottom: 0; }
    </style>
</head>
<body>
    <h1>{{ $title }}</h1>
    <p class="meta">{{ $subtitle }} · {{ count($rows) }} orders</p>
    <table>
        <thead>
            <tr>
                <th>Order</th>
                <th>Table</th>
                <th>Completed</th>
                <th>Payment method</th>
                <th class="num">Gross</th>
                <th class="num">Tax</th>
                <th class="num">Total</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>
                    <td>#{{ $row['order_number'] }}</td>
                    <td>{{ $row['table'] ?? '—' }}</td>
                    <td>{{ $row['delivered_at'] ?? '—' }}</td>
                    <td>{{ $row['method'] }}</td>
                    <td class="num">{{ $currency }} {{ number_format($row['gross'], 2) }}</td>
                    <td class="num">{{ $currency }} {{ number_format($row['tax'], 2) }}</td>
                    <td class="num">{{ $currency }} {{ number_format($row['total'], 2) }}</td>
                </tr>
            @empty
                <tr><td colspan="7">No completed sales in this range.</td></tr>
            @endforelse
        </tbody>
        <tfoot>
            <tr>
                <td colspan="4">Totals</td>
                <td class="num">{{ $currency }} {{ number_format($totals['gross'], 2) }}</td>
                <td class="num">{{ $currency }} {{ number_format($totals['tax'], 2) }}</td>
                <td class="num">{{ $currency }} {{ number_format($totals['total'], 2) }}</td>
            </tr>
        </tfoot>
    </table>
</body>
</html>
