{{-- Base for generated PDFs (dompdf). DejaVu Sans covers pt-BR accents; no remote assets. --}}
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <title>@yield('title')</title>
    <style>
        @page { margin: 32px 36px; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 10px; color: #09090B; }
        h1 { font-size: 16px; margin: 0 0 2px; }
        .muted { color: #71717A; }
        .grid { width: 100%; margin: 14px 0; border-collapse: collapse; }
        .grid td { width: 33%; padding: 8px; border: 1px solid #E4E4E7; vertical-align: top; }
        .grid .label { color: #71717A; font-size: 9px; }
        .grid .value { font-size: 13px; font-weight: bold; margin-top: 2px; }
        table.rows { width: 100%; border-collapse: collapse; margin-top: 6px; }
        table.rows th { text-align: left; color: #71717A; font-weight: normal; border-bottom: 1px solid #E4E4E7; padding: 5px 4px; }
        table.rows td { border-bottom: 1px solid #F4F4F5; padding: 5px 4px; }
        table.rows .right, .right { text-align: right; }
        .total td { font-weight: bold; border-top: 1px solid #09090B; }
        footer { position: fixed; bottom: -16px; left: 0; right: 0; font-size: 8px; color: #71717A; }
    </style>
</head>
<body>
    <footer>{{ config('app.name') }} · gerado em {{ now()->format('d/m/Y H:i') }}</footer>
    @yield('content')
</body>
</html>
