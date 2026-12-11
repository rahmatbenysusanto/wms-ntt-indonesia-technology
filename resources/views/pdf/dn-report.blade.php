<!doctype html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>DN Report</title>
    <style>
        @page {
            margin: 20px 25px;
        }

        body {
            margin: 0;
            font-family: DejaVu Sans, sans-serif;
            font-size: 9px;
            color: #000;
        }

        h1 {
            margin: 0 0 4px;
            font-size: 16px;
        }

        .sub {
            font-size: 9px;
            margin-bottom: 8px;
        }

        .tbl {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
        }

        .tbl th,
        .tbl td {
            border: 1px solid #000;
            padding: 3px 4px;
            vertical-align: top;
            word-wrap: break-word;
        }

        .tbl th {
            text-align: center;
            font-weight: bold;
            background: #eee;
        }

        .tbl td.c {
            text-align: center;
        }
    </style>
</head>

<body>
    <h1>DN REPORT</h1>
    <div class="sub">Dokumen Return — {{ date('d M Y H:i') }}</div>

    <table class="tbl">
        <thead>
            <tr>
                <th style="width:3%">No</th>
                <th style="width:10%">No STTB</th>
                <th style="width:10%">No BP</th>
                <th style="width:10%">No DN</th>
                <th style="width:13%">Client</th>
                <th style="width:9%">City</th>
                <th style="width:11%">Status</th>
                <th style="width:9%">Released At</th>
                <th style="width:9%">Handed to Movers</th>
                <th style="width:8%">Mover PIC</th>
                <th style="width:9%">On Delivery At</th>
                <th style="width:8%">Delivery PIC</th>
                <th style="width:9%">Signed At</th>
                <th style="width:8%">Signed By</th>
                <th style="width:9%">Returned At</th>
                <th style="width:9%">Received By</th>
                <th style="width:9%">Recv. by Client At</th>
                <th style="width:8%">Client PIC</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($reports as $index => $item)
                <tr>
                    <td class="c">{{ $index + 1 }}</td>
                    <td>{{ $item->no_sttb ?? '-' }}</td>
                    <td>{{ $item->no_bp ?? '-' }}</td>
                    <td>{{ collect([$item->no_dn])->merge($item->files->pluck('no_dn'))->filter()->unique()->implode(', ') ?: '-' }}</td>
                    <td>{{ $item->customer->name ?? '-' }}</td>
                    <td>{{ $item->city ?? '-' }}</td>
                    <td class="c">{{ \App\Models\DnReport::STATUS_LABELS[$item->status] ?? $item->status }}</td>
                    <td class="c">{{ $item->released_at?->format('d M Y H:i') ?? '-' }}</td>
                    <td class="c">{{ $item->handed_to_movers_at?->format('d M Y H:i') ?? '-' }}</td>
                    <td class="c">{{ $item->handed_to_movers_pic ?? '-' }}</td>
                    <td class="c">{{ $item->on_delivery_at?->format('d M Y H:i') ?? '-' }}</td>
                    <td class="c">{{ $item->on_delivery_pic ?? '-' }}</td>
                    <td class="c">{{ $item->signed_at?->format('d M Y H:i') ?? '-' }}</td>
                    <td class="c">{{ $item->signed_pic ?? '-' }}</td>
                    <td class="c">{{ $item->returned_at?->format('d M Y H:i') ?? '-' }}</td>
                    <td class="c">{{ $item->received_by_name ?? '-' }}</td>
                    <td class="c">{{ $item->received_by_client_at?->format('d M Y H:i') ?? '-' }}</td>
                    <td class="c">{{ $item->received_by_client_pic ?? '-' }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="18" class="c">No data</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</body>

</html>
