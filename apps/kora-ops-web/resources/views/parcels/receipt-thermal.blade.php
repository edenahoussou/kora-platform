<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Ticket colis {{ $receipt['invoice']['reference'] }}</title>
    <style>
        @page { margin: 0; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #f4f4f5; color: #111; font: 10.5px/1.42 Arial, sans-serif; }
        .ticket { width: 80mm; max-width: 100%; margin: 16px auto; padding: 4mm 3mm; background: white; overflow-wrap: anywhere; }
        .issuer { display: grid; grid-template-columns: minmax(0, 1.15fr) minmax(0, 1fr); gap: 3mm; padding-bottom: 2.3mm; font-size: 9px; }
        .logo { display: block; width: 22mm; max-width: 100%; height: auto; margin: 0 0 .9mm; }
        .deposit-agency { display: block; font-size: 10px; }
        .intake { text-align: right; }
        .intake dl { margin: 0; }
        .intake dl > div + div { margin-top: 1.4mm; }
        .intake dd { margin: 0; font-size: 10.5px; font-weight: bold; font-variant-numeric: tabular-nums; }
        .section { padding: 2.2mm 0; border-top: 1px dashed #555; }
        h1 { margin: 0 0 1.3mm; font-size: 13px; letter-spacing: .03em; }
        h2 { margin: 0 0 1.3mm; font-size: 11px; }
        p { margin: 0; }
        .status { font-size: 9px; font-weight: bold; }
        .facts { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); align-items: start; gap: 2mm; }
        .facts dl { margin: 0; }
        .facts dt { font-size: 9px; }
        .facts dd { margin: 0; font-weight: bold; font-variant-numeric: tabular-nums; }
        .client { grid-column: 2; text-align: right; }
        .client-phone { font-variant-numeric: tabular-nums; }
        .company-footer { text-align: center; font-size: 9px; }
        .rows { margin: 0; }
        .row { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1.45fr); gap: 2mm; padding: .45mm 0; }
        .row dd { margin: 0; text-align: right; font-weight: bold; font-variant-numeric: tabular-nums; }
        .item-route { margin: .65mm 0; font-size: 9.5px; }
        .item { padding: 1.25mm 0; }
        .item + .item { border-top: 1px solid #aaa; }
        .item-line { display: flex; justify-content: space-between; gap: 2mm; font-variant-numeric: tabular-nums; }
        .item-line strong { flex-shrink: 0; }
        .fiscal-group { margin-top: 1mm; }
        .fiscal-group p { font-size: 9.5px; }
        .total { font-size: 13px; font-weight: bold; border-top: 1px solid #111; margin-top: 1.5mm; padding-top: 1.6mm; }
        .security { text-align: center; }
        .security svg { display: block; width: 27mm; height: 27mm; margin: .7mm auto 1.6mm; }
        .toolbar { margin: 12px auto; text-align: center; }
        .toolbar button { background: #001d4e; color: white; border: 0; border-radius: 5px; padding: 8px 16px; cursor: pointer; }
        @media print {
            body { background: white; }
            .ticket { margin: 0; }
            .logo { filter: grayscale(1) contrast(1.25); }
            .toolbar { display: none; }
            .issuer, .facts, .item, .row, .security, .fiscal-group, .company-footer { break-inside: avoid; }
            h2 { break-after: avoid; }
        }
    </style>
</head>
<body>
@php
    $invoice = $receipt['invoice'];
    $isCertified = $receipt['fiscal']['certified'];
    $isReturn = $receipt['kind'] === 'return_receipt';
    $currency = $receipt['currency'] === 'XOF' ? 'FCFA' : $receipt['currency'];
    $money = fn ($value) => $value === null ? '—' : number_format((float) $value, 0, ',', ' ').' '.$currency;
    $decimal = fn ($value) => rtrim(rtrim(number_format((float) $value, 4, ',', ' '), '0'), ',');
    $grams = $receipt['parcel']['weight_grams'] ?? $receipt['parcel']['declared_grams'];
    $origin = $receipt['route'][$isReturn ? 'destination' : 'origin'];
    $destination = $receipt['route'][$isReturn ? 'origin' : 'destination'];
    $routeAndWeight = implode(' · ', array_filter([
        filled($origin) || filled($destination) ? ($origin ?? '—').' → '.($destination ?? '—') : null,
        $grams !== null ? $decimal($grams / 1000).' kg' : null,
    ]));
    $depositPlace = $receipt['route']['deposit_agency'] ?? $receipt['route']['deposit_point'];
    $ifu = $invoice['issuer_ifu'] ?? $company['ifu'];
    [$phones, $otherContacts] = collect(array_unique($company['contacts']))->partition(
        fn (string $contact): bool => preg_match('/^(?:t[ée]l\.?\s*:?\s*)?\+?[\d\s().-]+$/iu', trim($contact)) === 1
    );
    $method = match ($receipt['payment']['method']) {
        'cash' => 'Espèces',
        'mobile_money' => 'Mobile Money',
        'wallet' => 'Wallet',
        'card' => 'Carte',
        default => '—',
    };
@endphp
<main class="ticket">
    <header class="issuer">
        <div>
            <img class="logo" src="{{ $logoDataUri }}" alt="Logo {{ $company['name'] }}">
            @if (filled($depositPlace))
                <strong class="deposit-agency">{{ $depositPlace }}</strong>
            @endif
            @if (filled($ifu) && $ifu !== '0000000000000')
                <p>IFU {{ $ifu }}</p>
            @endif
            @foreach ($phones as $phone)
                <p>{{ $phone }}</p>
            @endforeach
        </div>
        <div class="intake">
            <h1>TICKET COLIS</h1>
            <dl>
                @if ($receipt['issued_at'])
                    <div><dt>Encaissé le</dt><dd>{{ \Illuminate\Support\Carbon::parse($receipt['issued_at'])->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</dd></div>
                @endif
                @if (filled($receipt['parties']['registered_by']))
                    <div><dt>Enregistré par</dt><dd>{{ $receipt['parties']['registered_by'] }}</dd></div>
                @endif
            </dl>
        </div>
    </header>

    <section class="section facts" aria-label="Référence de facture et coordonnées">
        <div>
            @if ($invoice['reference'])
                <dl><dt>Référence de la facture</dt><dd>{{ $invoice['reference'] }}</dd></dl>
            @endif
            @if ($isCertified)
                <p class="status">Facture normalisée</p>
            @endif
        </div>
        @if (filled($receipt['parties']['sender_name']) || filled($receipt['parties']['sender_phone']))
            <div class="client">
                @if (filled($receipt['parties']['sender_name']))
                    <p><strong>{{ $receipt['parties']['sender_name'] }}</strong></p>
                @endif
                @if (filled($receipt['parties']['sender_phone']))
                    <p class="client-phone">{{ $receipt['parties']['sender_phone'] }}</p>
                @endif
            </div>
        @endif
    </section>

    <section class="section">
        <h2>Désignation</h2>
        @forelse ($invoice['items'] as $item)
            <div class="item">
                <strong>{{ $item['name'] }}</strong> {{ $item['group_label'] }}
                @if ($routeAndWeight !== '')
                    <p class="item-route">{{ $routeAndWeight }}</p>
                @endif
                <div class="item-line">
                    <span>{{ $decimal($item['quantity']) }} × {{ $money($item['price']) }} TTC</span>
                    <strong>{{ $money($item['total']) }}</strong>
                </div>
            </div>
        @empty
            <p>Aucune ligne fiscale enregistrée.</p>
        @endforelse
    </section>

    <section class="section">
        <h2>Ventilation fiscale</h2>
        @foreach ($invoice['tax_groups'] as $group)
            <div class="fiscal-group">
                <strong>{{ $group['label'] }}</strong>
                <p>TTC {{ $money($group['total']) }}@if ($group['imposable'] !== null) · Base {{ $money($group['imposable']) }}@endif @if ($group['impot'] !== null) · Impôt {{ $money($group['impot']) }}@endif</p>
            </div>
        @endforeach
        <dl class="rows">
            <div class="row"><dt>Total HT</dt><dd>{{ $money($invoice['net']) }}</dd></div>
            <div class="row"><dt>TVA incluse @if (! $isCertified && $invoice['fallback_tax_rate'] > 0) ({{ $decimal($invoice['fallback_tax_rate']) }} %) @endif</dt><dd>{{ $money($invoice['vat']) }}</dd></div>
            @if ($invoice['specific_tax'])
                <div class="row"><dt>Taxe spécifique</dt><dd>{{ $money($invoice['specific_tax']) }}</dd></div>
            @endif
            @if ($invoice['aib'])
                <div class="row"><dt>AIB</dt><dd>{{ $money($invoice['aib']) }}</dd></div>
            @endif
            <div class="row total"><dt>Total payé TTC</dt><dd>{{ $money($invoice['total']) }}</dd></div>
            @forelse ($invoice['payments'] as $payment)
                <div class="row"><dt>{{ $payment['label'] }}</dt><dd>{{ $money($payment['amount']) }}</dd></div>
            @empty
                <div class="row"><dt>{{ $method }}</dt><dd>{{ $money($invoice['total']) }}</dd></div>
            @endforelse
        </dl>
    </section>

    @if ($isCertified)
        <section class="section security">
            <h2>Éléments de sécurité de la facture normalisée</h2>
            @if ($qrSvg)
                {!! $qrSvg !!}
            @endif
            <dl class="rows">
                <div class="row"><dt>Code MECeF/DGI</dt><dd>{{ $receipt['fiscal']['code'] }}</dd></div>
                @foreach (['nim' => 'MECeF NIM', 'counters' => 'MECeF Compteurs', 'fiscal_time' => 'MECeF Heure'] as $key => $label)
                    @if (filled($invoice[$key]))
                        <div class="row"><dt>{{ $label }}</dt><dd>{{ $invoice[$key] }}</dd></div>
                    @endif
                @endforeach
            </dl>
        </section>
    @endif

    @if ($company['addressLines'] || $otherContacts->isNotEmpty() || filled($company['rccm']))
        <footer class="section company-footer">
            @if ($company['addressLines'])
                <p>{{ implode(', ', $company['addressLines']) }}</p>
            @endif
            @if ($otherContacts->isNotEmpty())
                <p>{{ $otherContacts->implode(' · ') }}</p>
            @endif
            @if (filled($company['rccm']))
                <p>RCCM {{ $company['rccm'] }}</p>
            @endif
        </footer>
    @endif
</main>
<div class="toolbar"><button type="button" onclick="window.print()">Imprimer le ticket</button></div>
@if ($autoPrint)
<script>window.addEventListener('load', () => window.print());</script>
@endif
</body>
</html>
