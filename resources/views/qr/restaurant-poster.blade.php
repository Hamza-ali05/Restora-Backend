<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 18mm; }
        body {
            font-family: DejaVu Sans, sans-serif;
            color: #2a2620;
            margin: 0;
            text-align: center;
        }
        .poster {
            border: 2pt solid #98774d;
            border-radius: 12pt;
            padding: 28pt 22pt;
            min-height: 240mm;
        }
        .logo {
            max-height: 56pt;
            max-width: 140pt;
            margin-bottom: 12pt;
        }
        .name {
            font-size: 28pt;
            font-weight: bold;
            letter-spacing: -0.02em;
            margin: 0 0 10pt;
            color: #2a2620;
        }
        .tag {
            font-size: 13pt;
            color: #98774d;
            margin: 0 0 22pt;
        }
        .qr img, .qr svg {
            width: 180pt;
            height: 180pt;
        }
        .footer {
            margin-top: 22pt;
            font-size: 10pt;
            color: #6b645a;
        }
    </style>
</head>
<body>
<div class="poster">
    @if ($logoUrl)
        <img class="logo" src="{{ $logoUrl }}" alt="">
    @endif
    <p class="name">{{ $tenant->name }}</p>
    <p class="tag">Scan to join the waiting list</p>
    <div class="qr">
        <img src="{{ $qrDataUri }}" alt="Restaurant QR code">
    </div>
    <p class="footer">Place this poster at the entrance</p>
</div>
</body>
</html>
