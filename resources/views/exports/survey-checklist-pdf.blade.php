<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Checklist {{ $survey->survey_number }}</title>
    <style>
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 10px; color: #1f2937; }
        .header { text-align: center; margin-bottom: 12px; border-bottom: 2px solid #2563eb; padding-bottom: 8px; }
        .header h1 { font-size: 16px; color: #2563eb; margin: 0 0 3px; }
        .header p { font-size: 10px; color: #6b7280; margin: 0; }
        .meta { width: 100%; border-collapse: collapse; margin: 8px 0 4px; }
        .meta td { padding: 3px 6px; font-size: 10px; vertical-align: top; }
        .meta td.lbl { width: 16%; color: #6b7280; font-weight: bold; white-space: nowrap; }
        .cat { background-color: #2563eb; color: #ffffff; font-weight: bold; font-size: 11px; padding: 6px 8px; margin-top: 14px; }
        .sub { font-weight: bold; font-size: 10.5px; color: #1f2937; margin: 8px 0 0; }
        .grp { font-size: 9.5px; font-weight: bold; color: #374151; background-color: #f3f4f6; padding: 4px 6px; margin-top: 6px; }
        table.items { width: 100%; border-collapse: collapse; }
        table.items th { background-color: #e5e7eb; color: #374151; padding: 5px 6px; text-align: left; font-size: 9px; text-transform: uppercase; letter-spacing: 0.3px; }
        table.items td { padding: 5px 6px; border-bottom: 1px solid #e5e7eb; font-size: 10px; vertical-align: top; }
        .cb { display: inline-block; width: 10px; height: 10px; border: 1px solid #6b7280; }
        .labels { color: #9ca3af; font-size: 8.5px; }
        .legend { margin-top: 14px; font-size: 8.5px; color: #6b7280; }
        .footer { text-align: right; margin-top: 15px; font-size: 9px; color: #9ca3af; }
    </style>
</head>
<body>
    <div class="header">
        <h1>CHECKLIST SURVEY KONDISI</h1>
        <p>{{ app_name() }} &mdash; {{ now()->format('d F Y') }}</p>
    </div>

    <table class="meta">
        <tr>
            <td class="lbl">Nomor Survey</td>
            <td style="width: 34%;"><strong>{{ $survey->survey_number }}</strong></td>
            <td class="lbl">Kapal</td>
            <td>{{ $survey->ship_display_name ?? '-' }}</td>
        </tr>
        <tr>
            <td class="lbl">Tanggal Survey</td>
            <td>{{ $survey->survey_date?->format('d M Y') ?? '-' }}</td>
            <td class="lbl">Surveyor</td>
            <td>{{ $survey->surveyor ?? '-' }}</td>
        </tr>
        <tr>
            <td class="lbl">Lokasi</td>
            <td>{{ $survey->location ?? '-' }}</td>
            <td class="lbl">Template</td>
            <td>{{ $survey->template?->name ?? ($survey->structure['template_name'] ?? '-') }}</td>
        </tr>
    </table>

    @php
        $usedLabels = collect();
    @endphp
    @foreach($categories as $cat)
        <div class="cat">{{ to_roman($loop->iteration) }}. {{ $cat->label }}</div>
        @foreach($cat->subCategories as $sub)
            <div class="sub">{{ $sub->order_num }}. {{ $sub->name }}</div>
            @foreach($sub->itemGroups as $ig)
                <div class="grp">{{ $sub->order_num }}.{{ $ig->order_num }} {{ $ig->name }}</div>
                <table class="items">
                    <thead>
                        <tr>
                            <th style="width: 6%;">No</th>
                            <th style="width: 56%;">Item</th>
                            <th style="width: 12%; text-align: center;">Checklist</th>
                            <th style="width: 26%;">Keterangan</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($ig->items as $item)
                            @php
                                $usedLabels = $usedLabels->merge($item->score_labels ?? []);
                            @endphp
                            <tr>
                                <td>{{ to_letter($loop->iteration) }}.</td>
                                <td>
                                    {{ $item->name }}
                                    @if(!empty($item->score_labels))
                                        <span class="labels">[{{ implode(', ', array_map('score_label_key', $item->score_labels)) }}]</span>
                                    @endif
                                    @if($item->has_date_fields)
                                        <span class="labels">(+tanggal)</span>
                                    @endif
                                </td>
                                <td style="text-align: center;"><span class="cb"></span></td>
                                <td></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endforeach
        @endforeach
    @endforeach

    @if($categories->isEmpty())
        <p style="color: #9ca3af; text-align: center; margin-top: 20px;">Tidak ada struktur checklist untuk survey ini.</p>
    @endif

    @php
        $legend = score_label_descriptions($usedLabels->unique()->values());
    @endphp
    @if($legend !== [])
        <div class="legend">
            <strong>Legenda:</strong> {{ collect($legend)->map(fn ($desc, $key) => "{$key} = {$desc}")->implode('; ') }}
        </div>
    @endif

    <div class="footer">
        Dicetak oleh: {{ auth()->user()->name }} &mdash; {{ now()->format('d/m/Y H:i:s') }}
    </div>
</body>
</html>
