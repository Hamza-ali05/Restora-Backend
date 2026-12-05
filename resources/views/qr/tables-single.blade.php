<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 12mm; }
        body {
            font-family: DejaVu Sans, sans-serif;
            color: #2a2620;
            margin: 0;
        }
        .sheet {
            page-break-after: always;
        }
        .sheet:last-child {
            page-break-after: auto;
        }
        .card {
            border: 1.5pt solid #ddd6c8;
            border-radius: 8pt;
            padding: 14pt;
            text-align: center;
        }
        .brand {
            font-size: 11pt;
            font-weight: bold;
            color: #98774d;
            margin: 0 0 4pt;
        }
        .logo {
            max-height: 36pt;
            max-width: 80pt;
            margin-bottom: 6pt;
        }
        .floor {
            font-size: 8pt;
            text-transform: uppercase;
            letter-spacing: 0.08em;
            color: #6b645a;
            margin: 0 0 6pt;
        }
        .label {
            font-size: 28pt;
            font-weight: bold;
            margin: 0 0 4pt;
            line-height: 1.1;
        }
        .capacity {
            font-size: 9pt;
            color: #6b645a;
            margin: 0 0 10pt;
        }
        .qr img, .qr svg {
            width: 110pt;
            height: 110pt;
        }
        .hint {
            font-size: 8.5pt;
            color: #6b645a;
            margin: 10pt 0 0;
        }
    </style>
</head>
<body>
@foreach ($cards as $card)
    <div class="sheet">
        @include('qr.partials.table-card-inner', ['card' => $card])
    </div>
@endforeach
</body>
</html>
