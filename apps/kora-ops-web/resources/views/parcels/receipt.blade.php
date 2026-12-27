<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>{{ $brand }} — Reçu {{ $receipt['reference'] }}</title>
    <style>
        :root {
            --navy: #001d4e;
            --gold: #b48a26;
            --ink: #122033;
            --muted: #637083;
            --line: #c9d1dc;
        }

        * { box-sizing: border-box; }

        html, body { margin: 0; padding: 0; }

        body {
            color: var(--ink);
            font-family: Arial, Helvetica, sans-serif;
            font-size: 12px;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }

        .sheet {
            width: 190mm;
            margin: 0 auto;
            padding: 6mm 0;
        }

        .header {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 8mm;
            border-bottom: 2px solid var(--navy);
            padding-bottom: 4mm;
        }

        .brand {
            font-size: 18px;
            font-weight: 700;
            color: var(--navy);
            letter-spacing: .04em;
            text-transform: uppercase;
        }

        .brand small {
            display: block;
            font-size: 10px;
            font-weight: 400;
            letter-spacing: .16em;
            color: var(--gold);
            text-transform: uppercase;
        }

        .doc-title {
            text-align: right;
            font-size: 15px;
            font-weight: 700;
            color: var(--navy);
        }

        .doc-title span {
            display: block;
            margin-top: 2mm;
            font-size: 10px;
            font-weight: 400;
            color: var(--muted);
        }

        .status {
            margin: 5mm 0 0;
            padding: 3mm 4mm;
            border-left: 4px solid var(--gold);
            background: #fbf6e9;
            font-size: 11px;
        }

        .status strong { color: var(--navy); }

        .grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 4mm 8mm;
            margin-top: 6mm;
        }

        .field dt {
            font-size: 9px;
            letter-spacing: .1em;
            text-transform: uppercase;
            color: var(--muted);
        }

        .field dd {
            margin: 1mm 0 0;
            font-size: 12px;
            font-weight: 600;
        }

        table.amounts {
            width: 100%;
            border-collapse: collapse;
            margin-top: 7mm;
        }

        table.amounts th,
        table.amounts td {
            padding: 2.5mm 3mm;
            border-bottom: 1px solid var(--line);
            text-align: left;
        }

        table.amounts th {
            font-size: 9px;
            letter-spacing: .1em;
            text-transform: uppercase;
            color: var(--muted);
            font-weight: 400;
        }

        table.amounts td.amount { text-align: right; font-variant-numeric: tabular-nums; }

        table.amounts tr.total td {
            border-bottom: 2px solid var(--navy);
            font-size: 14px;
            font-weight: 700;
            color: var(--navy);
        }

        .fiscal {
            display: flex;
            align-items: center;
            gap: 6mm;
            margin-top: 7mm;
            padding: 4mm;
            border: 1px solid var(--line);
        }

        .fiscal-qr svg { width: 34mm; height: 34mm; display: block; }

        .fiscal-copy { font-size: 10.5px; line-height: 1.5; color: var(--ink); }

        .fiscal-copy strong { display: block; color: var(--navy); font-size: 11.5px; }

        .footer {
            margin-top: 8mm;
            padding-top: 3mm;
            border-top: 1px solid var(--line);
            font-size: 9.5px;
            color: var(--muted);
            display: flex;
            justify-content: space-between;
            gap: 6mm;
        }
    </style>
</head>
<body>
<main class="sheet">
    <header class="header">
        <div class="brand">
            {{ $brand }}
            <small>Kora Colis</small>
        </div>
        <div class="doc-title">
            Reçu d’expédition
            <span>{{ $receipt['reference'] }}</span>
        </div>
    </header>

    <p class="status">
        <strong>{{ $receipt['receipt_label'] }}.</strong>
        @if (($receipt['fiscal']['certified'] ?? false) === true)
            Reçu fiscal certifié, émis le {{ $receipt['issued_at'] ? \Illuminate\Support\Carbon::parse($receipt['issued_at'])->timezone(config('app.timezone'))->format('d/m/Y H:i') : $generatedAt }}.
        @else
            Ce document n’a pas encore été certifié fiscalement : il vaut justificatif de paiement provisoire.
        @endif
    </p>

    <dl class="grid">
        <div class="field">
            <dt>Expéditeur</dt>
            <dd>{{ $receipt['parties']['sender_name'] }}</dd>
        </div>
        <div class="field">
            <dt>Destinataire</dt>
            <dd>{{ $receipt['parties']['recipient_name'] }}</dd>
        </div>
        <div class="field">
            <dt>Trajet</dt>
            <dd>{{ $receipt['route']['origin'] ?? '—' }} &gt; {{ $receipt['route']['destination'] ?? '—' }}</dd>
        </div>
        <div class="field">
            <dt>Poids</dt>
            <dd>{{ $receipt['parcel']['weight_grams'] }} g</dd>
        </div>
        <div class="field">
            <dt>Paiement</dt>
            <dd>{{ $receipt['payment']['method'] ?? '—' }} · {{ $receipt['payment']['confirmed_at'] ? \Illuminate\Support\Carbon::parse($receipt['payment']['confirmed_at'])->format('d/m/Y H:i') : '—' }}</dd>
        </div>
        <div class="field">
            <dt>Contenu déclaré</dt>
            <dd>{{ $receipt['parcel']['contents'] }}</dd>
        </div>
    </dl>

    <table class="amounts">
        <thead>
        <tr>
            <th>Désignation</th>
            <th class="amount">Montant ({{ $receipt['currency'] }})</th>
        </tr>
        </thead>
        <tbody>
        <tr>
            <td>Transport hors taxe</td>
            <td class="amount">{{ number_format((int) $receipt['charge']['net'], 0, ',', ' ') }}</td>
        </tr>
        <tr>
            <td>Taxe</td>
            <td class="amount">{{ number_format((int) $receipt['charge']['tax'], 0, ',', ' ') }}</td>
        </tr>
        <tr class="total">
            <td>Total réglé TTC</td>
            <td class="amount">{{ number_format((int) $receipt['charge']['total'], 0, ',', ' ') }}</td>
        </tr>
        </tbody>
    </table>

    @if (($receipt['fiscal']['certified'] ?? false) === true)
        <div class="fiscal">
            @if ($qrSvg)
                <div class="fiscal-qr">{!! $qrSvg !!}</div>
            @endif
            <div class="fiscal-copy">
                <strong>Reçu certifié MECeF</strong>
                Code : {{ $receipt['fiscal']['code'] }}<br>
                Ce reçu est enregistré auprès de la plateforme de facturation électronique. Conservez-le pour tout litige.
            </div>
        </div>
    @endif

    <footer class="footer">
        <span>Document généré par {{ $brand }} le {{ $generatedAt }}. Aucun code de retrait n’est imprimé sur ce reçu.</span>
        <span>{{ $receipt['reference'] }}</span>
    </footer>
</main>
</body>
</html>