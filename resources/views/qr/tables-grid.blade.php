<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 8mm; }
        body {
            font-family: DejaVu Sans, sans-serif;
            color: #2a2620;
            margin: 0;
            font-size: 9pt;
        }
        .page { page-break-after: always; }
        .page:last-child { page-break-after: auto; }
        table.grid {
            width: 100%;
            border-collapse: collapse;
        }
        td.cell {
            width: 50%;
            vertical-align: top;
            padding: 4pt;
        }
        .card {
            border: 1pt solid #ddd6c8;
            padding: 8pt;
            text-align: center;
        }
        .brand {
            font-size: 9pt;
            font-weight: bold;
            color: #98774d;
            margin: 0 0 2pt;
        }
        .logo {
            max-height: 22pt;
            max-width: 60pt;
            margin-bottom: 2pt;
        }
        .floor {
            font-size: 7pt;
            text-transform: uppercase;
            color: #6b645a;
            margin: 0 0 2pt;
        }
        .label {
            font-size: 18pt;
            font-weight: bold;
            margin: 0 0 2pt;
            line-height: 1.1;
        }
        .capacity {
            font-size: 7.5pt;
            color: #6b645a;
            margin: 0 0 6pt;
        }
        .qr { line-height: 0; }
        .qr svg, .qr img {
            width: 78pt;
            height: 78pt;
        }
        .hint {
            font-size: 7.5pt;
            color: #6b645a;
            margin: 6pt 0 0;
        }
    </style>
</head>
<body>
@foreach ($pages as $pageCards)
    <div class="page">
        <table class="grid">
            @foreach ($pageCards->chunk(2) as $row)
                <tr>
                    @foreach ($row as $card)
                        <td class="cell">
                            @include('qr.partials.table-card-inner', ['card' => $card])
                        </td>
                    @endforeach
                    @if ($row->count() === 1)
                        <td class="cell"></td>
                    @endif
                </tr>
            @endforeach
        </table>
    </div>
@endforeach
</body>
</html>
