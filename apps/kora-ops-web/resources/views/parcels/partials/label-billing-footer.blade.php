@php
    $identifiers = array_filter([
        filled($company['ifu']) && $company['ifu'] !== '0000000000000' ? 'IFU '.$company['ifu'] : null,
        filled($company['rccm']) ? 'RCCM '.$company['rccm'] : null,
        filled($company['nim']) ? 'NIM '.$company['nim'] : null,
    ]);
@endphp
<footer class="billing-footer">
    <img src="{{ $logoDataUri }}" alt="{{ $brand }}">
    <div>
        <strong>{{ filled($company['name']) ? $company['name'] : $brand }}</strong>
        @if ($company['addressLines'] !== [])
            <div>{{ implode(', ', $company['addressLines']) }}</div>
        @endif
        @if ($company['contacts'] !== [])
            <div>{{ implode(' · ', array_unique($company['contacts'])) }}</div>
        @endif
        @if ($identifiers !== [])
            <div>{{ implode(' · ', $identifiers) }}</div>
        @endif
    </div>
</footer>
