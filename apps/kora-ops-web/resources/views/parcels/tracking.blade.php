@php
    $labels = __('parcels.public_status');
    $label = fn (string $kind): string => $labels[$kind] ?? $labels['unknown'];
    $zone = config('app.timezone');
    $date = fn (string $value): string => \Illuminate\Support\Carbon::parse($value)->timezone($zone)->locale('fr')->isoFormat('dddd D MMMM [à] HH:mm');
    $brand = trim((string) app(\App\Modules\Settings\Settings\GeneralSettings::class)->displayName) ?: 'KORA Express';
    $onTheWay = $tracking !== null && in_array($tracking['status'], ['assigned', 'loaded', 'in_transit'], true);
@endphp
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $tracking === null ? 'Colis introuvable' : 'Colis '.$tracking['reference'] }} · {{ $brand }}</title>
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #f4f5f7; color: #14213d; font: 16px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif; }
        main { max-width: 34rem; margin: 0 auto; padding: 1.5rem 1rem 3rem; }
        .brand { margin: 0 0 1rem; font-weight: 700; }
        .card { background: #fff; border: 1px solid #dfe3ea; border-radius: .75rem; padding: 1.25rem; }
        .card + .card { margin-top: 1rem; }
        h1 { margin: 0; font-size: 1.5rem; line-height: 1.25; }
        h2 { margin: 0 0 .75rem; font-size: 1rem; }
        p { margin: 0; }
        .reference { margin-top: .25rem; color: #4b5872; font-variant-numeric: tabular-nums; }
        dl { margin: 1rem 0 0; display: grid; gap: .75rem; }
        dt { color: #4b5872; font-size: .875rem; }
        dd { margin: 0; font-weight: 600; }
        ol { list-style: none; margin: 0; padding: 0; }
        li { padding: .625rem 0; border-top: 1px solid #e8ebf0; }
        li:first-child { border-top: 0; padding-top: 0; }
        li span { display: block; color: #4b5872; font-size: .875rem; }
    </style>
</head>
<body>
<main>
    <p class="brand">{{ $brand }}</p>

    @if ($tracking === null)
        <section class="card">
            <h1>Colis introuvable</h1>
            <p class="reference">Vérifiez la référence sur votre reçu, ou demandez un nouveau lien à l’expéditeur.</p>
        </section>
    @else
        <section class="card">
            <h1>{{ $label($tracking['status']) }}</h1>
            <p class="reference">{{ $tracking['reference'] }}</p>
            <dl>
                @if ($tracking['origin'] && $tracking['destination'])
                    <div><dt>Trajet</dt><dd>{{ $tracking['origin'] }} vers {{ $tracking['destination'] }}</dd></div>
                @endif
                @if ($onTheWay && $tracking['eta'])
                    <div><dt>Arrivée estimée à {{ $tracking['destination'] }}</dt><dd>{{ $date($tracking['eta']) }}</dd></div>
                @endif
                @if ($tracking['status'] === 'available' && $tracking['withdraw_by'])
                    <div><dt>À retirer avant le</dt><dd>{{ $date($tracking['withdraw_by']) }}</dd></div>
                @endif
                @if ($tracking['weight_grams'])
                    <div><dt>Poids</dt><dd>{{ rtrim(rtrim(number_format($tracking['weight_grams'] / 1000, 3, ',', ' '), '0'), ',') }} kg</dd></div>
                @endif
            </dl>
        </section>

        @if ($tracking['timeline'] !== [])
            <section class="card">
                <h2>Étapes</h2>
                <ol>
                    @foreach (array_reverse($tracking['timeline']) as $step)
                        <li>{{ $label($step['kind']) }}<span>{{ $date($step['observed_at']) }}@if ($step['city']) · {{ $step['city'] }}@endif</span></li>
                    @endforeach
                </ol>
            </section>
        @endif
    @endif
</main>
</body>
</html>
