<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Executive Summary CAP - Survey Kondisi</title>
    <style>
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 9px; color: #1f2937; }
        .header { text-align: center; margin-bottom: 14px; border-bottom: 2px solid #2563eb; padding-bottom: 8px; }
        .header h1 { font-size: 15px; color: #2563eb; margin: 0 0 4px; }
        .header p { font-size: 9px; color: #6b7280; margin: 0; }
        .section-title { font-size: 12px; font-weight: 700; color: #1e3a8a; margin: 14px 0 6px; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        th, td { border: 1px solid #cbd5e1; padding: 4px 3px; text-align: center; word-wrap: break-word; }
        th { background-color: #d9e1f2; font-size: 8px; font-weight: 700; }
        td.name { text-align: left; font-weight: 600; }
        td.val { font-size: 9px; }
        .page-break { page-break-after: always; }
        .footer { text-align: right; margin-top: 10px; font-size: 8px; color: #9ca3af; }
        .empty { margin: 30px 0; text-align: center; color: #9ca3af; font-size: 11px; }
    </style>
</head>
<body>
    <div class="header">
        <h1>{{ app_name() }}</h1>
        <p>Executive Summary CAP Survey Kondisi{{ isset($folderName) && $folderName ? ' — Folder: '.$folderName : '' }} &mdash; {{ now()->format('d F Y, H:i') }}</p>
    </div>

    @forelse($groups as $templateName => $group)
        <div class="section-title">CAP {{ strtoupper($templateName) }}</div>
        <table>
            <thead>
                <tr>
                    <th rowspan="2" style="width: 3%;">No</th>
                    <th rowspan="2" style="width: 12%;">Nama Kapal</th>
                    <th rowspan="2" style="width: 8%;">Tipe Kapal</th>
                    <th rowspan="2" style="width: 7%;">Tanggal Survey</th>
                    <th rowspan="2" style="width: 8%;">Status</th>
                    @foreach($group['columns'] as $cat)
                        <th colspan="{{ count($cat['subs']) }}">{{ $cat['label'] }}</th>
                    @endforeach
                </tr>
                <tr>
                    @foreach($group['columns'] as $cat)
                        @foreach($cat['subs'] as $sub)
                            <th>{{ $sub }}</th>
                        @endforeach
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach($group['rows'] as $i => $row)
                    <tr>
                        <td class="val">{{ $i + 1 }}</td>
                        <td class="name">{{ $row['ship_name'] }}</td>
                        <td class="val">{{ $row['ship_type'] }}</td>
                        <td class="val">{{ $row['survey_date'] }}</td>
                        <td class="val">{{ $row['status'] }}</td>
                        @foreach($row['values'] as $value)
                            <td class="val">{{ $value === null ? '-' : number_format($value, 2) }}</td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
        @unless($loop->last)
            <div class="page-break"></div>
        @endunless
    @empty
        <p class="empty">Tidak ada data survey pada scope ini.</p>
    @endforelse

    <div class="footer">Dicetak {{ now()->format('d/m/Y H:i') }}</div>
</body>
</html>
