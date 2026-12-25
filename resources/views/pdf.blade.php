<!doctype html>
<html>
<head>
<meta charset="utf-8">
<title>{{ $title }}</title>
<style>
    @page { margin: 14mm 12mm; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 8pt; color: #1a1a1a; }
    h1 { font-size: 13pt; margin: 0 0 4mm; }
    table { width: 100%; border-collapse: collapse; }
    th { text-align: left; border-bottom: 1pt solid #1a1a1a; padding: 1mm 1.5mm; }
    td { border-bottom: .3pt solid #c8c8c8; padding: 1mm 1.5mm; vertical-align: top; }
    th.number { text-align: right; }
    td.number { text-align: right; white-space: nowrap; }
    tr.strong td { font-weight: bold; background: #f0f0f0; }
</style>
</head>
<body>
<h1>{{ $title }}</h1>
<table>
    <thead><tr>@foreach ($headings as $heading)<th @class(['number' => isset($numeric[$loop->index])])>{{ $heading }}</th>@endforeach</tr></thead>
    <tbody>
    @foreach ($lines as $line)
        <tr @class(['strong' => $line['strong']])>@foreach ($line['cells'] as $cell)<td @class(['number' => $cell['number']])>{{ $cell['text'] }}</td>@endforeach</tr>
    @endforeach
    </tbody>
</table>
</body>
</html>
