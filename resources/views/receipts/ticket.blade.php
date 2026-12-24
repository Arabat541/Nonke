<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? 'Reçu '.$sale->number }}</title>
    <style>
        @page { size: 58mm auto; margin: 0 }
        body { margin: 0; padding: 4mm 5mm; width: 48mm; color: #000; background: #fff; font: 11px/1.35 system-ui, Arial, sans-serif; }
        .center { text-align: center; }
        .right { text-align: right; white-space: nowrap; }
        .logo { display: block; max-width: 100%; max-height: 22mm; margin: 0 auto 4px; filter: grayscale(1) contrast(1.4); }
        .shop { font-size: 14px; font-weight: 700; }
        .title { margin-top: 6px; font-weight: 700; }
        .cancelled { font-size: 16px; font-weight: 700; border: 2px solid #000; margin: 4px 0; }
        .meta { margin: 6px 0; padding: 4px 0; border-top: 1px dashed #000; border-bottom: 1px dashed #000; }
        table { width: 100%; border-collapse: collapse; }
        .lines td { padding: 1px 0; vertical-align: top; word-break: break-word; }
        .totals { margin-top: 6px; border-top: 1px dashed #000; }
        .total td { font-weight: 700; font-size: 13px; }
        .warranty { margin: 8px 0 4px; font-weight: 700; }
        .actions { margin-top: 10px; text-align: center; }
        .actions button { padding: 6px 12px; font-size: 14px; }
        @media print { .actions { display: none; } }
    </style>
</head>
<body>
    @include($body ?? 'receipts._body', ['thermal' => true])
    <div class="actions"><button type="button" onclick="window.print()">Imprimer</button></div>
    <script>window.addEventListener('load', function () { window.print(); });</script>
</body>
</html>
