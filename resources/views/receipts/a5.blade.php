<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>{{ $title ?? 'Reçu '.$sale->number }}</title>
    <style>
        @page { margin: 14mm; }
        body { color: #111; font-family: DejaVu Sans, sans-serif; font-size: 11px; }
        .center { text-align: center; }
        .right { text-align: right; }
        .logo { height: 58px; margin-bottom: 4px; }
        .shop { font-size: 20px; font-weight: bold; color: #1D4ED8; }
        .title { margin-top: 14px; font-size: 14px; font-weight: bold; color: #1D4ED8; }
        .cancelled { font-size: 18px; font-weight: bold; color: #b91c1c; margin: 6px 0; }
        .meta { margin: 12px 0; padding: 6px 0; border-top: 1px solid #1D4ED8; border-bottom: 1px solid #1D4ED8; }
        table { width: 100%; border-collapse: collapse; }
        .lines td { padding: 2px 0; }
        .totals { margin-top: 10px; }
        .totals td { padding: 2px 0; }
        .total td { font-weight: bold; font-size: 14px; border-top: 1px solid #1D4ED8; }
        .warranty { margin: 16px 0 6px; font-weight: bold; }
    </style>
</head>
<body>
    @include($body ?? 'receipts._body')
</body>
</html>
