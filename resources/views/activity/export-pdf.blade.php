<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 14mm 12mm; }
        body {
            font-family: DejaVu Sans, sans-serif;
            color: #2a2620;
            font-size: 9pt;
            margin: 0;
        }
        h1 {
            font-size: 16pt;
            margin: 0 0 4pt;
        }
        .meta {
            color: #6b645a;
            font-size: 8.5pt;
            margin: 0 0 12pt;
        }
        table {
            width: 100%;
            border-collapse: collapse;
        }
        th, td {
            border-bottom: 1px solid #ddd6c8;
            padding: 5pt 4pt;
            text-align: left;
            vertical-align: top;
        }
        th {
            font-size: 7.5pt;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: #6b645a;
        }
        td {
            font-size: 8pt;
        }
        .sev {
            text-transform: capitalize;
        }
    </style>
</head>
<body>
    <h1>{{ $title }}</h1>
    <p class="meta">{{ $subtitle }}</p>
    <table>
        <thead>
            <tr>
                <th>When</th>
                @if ($showTenant)
                    <th>Tenant</th>
                @endif
                <th>Event</th>
                <th>Actor</th>
                <th>Severity</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>
                    <td>{{ $row['when'] }}</td>
                    @if ($showTenant)
                        <td>{{ $row['tenant'] }}</td>
                    @endif
                    <td>{{ $row['event'] }}</td>
                    <td>{{ $row['actor'] }}</td>
                    <td class="sev">{{ $row['severity'] }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="{{ $showTenant ? 5 : 4 }}">No activity in this range.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
