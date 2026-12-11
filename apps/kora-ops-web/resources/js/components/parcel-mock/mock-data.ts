export type MockDestination = {
    id: string;
    full: string;
    city: string;
    transit: string;
    international?: boolean;
};

export type MockDeparture = {
    id: string;
    time: string;
    bus: string;
    direct: boolean;
    remainingKg: number;
    totalKg: number;
    arrival?: string;
};

export type ParcelNature = 'standard' | 'fragile' | 'perissable' | 'valeur';

export type PaymentMethod = 'cash' | 'momo' | 'b2b' | 'wallet';

export type MockQuoteLine = {
    label: string;
    amount: number;
    hint?: string;
};

export type MockQuote = {
    baseLabel: string;
    base: number;
    referenceSurchargeBasisPoints: number;
    appliedSurchargeBasisPoints: number;
    extras: MockQuoteLine[];
    ht: number;
    vat: number;
    ttc: number;
};

export const DESTINATIONS: MockDestination[] = [
    {
        id: 'pku',
        full: 'Parakou — Agence Principale Gare Nord (HUB-PKU-01)',
        city: 'Parakou',
        transit: '5h 45min',
    },
    {
        id: 'boh',
        full: 'Bohicon — Gare Routière Centrale (HUB-BOH-01)',
        city: 'Bohicon',
        transit: '2h 15min',
    },
    {
        id: 'nat',
        full: 'Natitingou — Agence Nord (HUB-NAT-01)',
        city: 'Natitingou',
        transit: '8h 30min',
    },
    {
        id: 'ptn',
        full: 'Porto-Novo — Agence Ouando (HUB-PTN-01)',
        city: 'Porto-Novo',
        transit: '0h 55min',
    },
    {
        id: 'lom',
        full: 'Lomé (Togo) — Hub International (HUB-LOM-01)',
        city: 'Lomé (Togo)',
        transit: '3h 20min',
        international: true,
    },
];

export const DEPARTURES_BY_DESTINATION: Record<string, MockDeparture[]> = {
    pku: [
        {
            id: 'vip-042',
            time: '08:30',
            bus: 'VIP-042',
            direct: true,
            remainingKg: 145,
            totalKg: 200,
            arrival: '14h15',
        },
        {
            id: 'cl-108',
            time: '13:00',
            bus: 'CL-108',
            direct: false,
            remainingKg: 80,
            totalKg: 150,
        },
        {
            id: 'vip-055',
            time: '16:30',
            bus: 'VIP-055',
            direct: false,
            remainingKg: 210,
            totalKg: 250,
        },
    ],
    boh: [
        {
            id: 'cl-201',
            time: '09:15',
            bus: 'CL-201',
            direct: true,
            remainingKg: 60,
            totalKg: 120,
            arrival: '11h30',
        },
        {
            id: 'st-088',
            time: '14:45',
            bus: 'ST-088',
            direct: false,
            remainingKg: 95,
            totalKg: 180,
        },
    ],
    nat: [
        {
            id: 'vip-061',
            time: '06:00',
            bus: 'VIP-061',
            direct: true,
            remainingKg: 175,
            totalKg: 220,
            arrival: '14h30',
        },
        {
            id: 'cl-311',
            time: '15:30',
            bus: 'CL-311',
            direct: false,
            remainingKg: 40,
            totalKg: 140,
        },
    ],
    ptn: [
        {
            id: 'mn-014',
            time: '10:00',
            bus: 'MN-014',
            direct: true,
            remainingKg: 35,
            totalKg: 90,
            arrival: '10h55',
        },
        {
            id: 'mn-027',
            time: '17:15',
            bus: 'MN-027',
            direct: true,
            remainingKg: 70,
            totalKg: 90,
        },
    ],
    lom: [
        {
            id: 'vip-030',
            time: '07:45',
            bus: 'VIP-030',
            direct: true,
            remainingKg: 120,
            totalKg: 200,
            arrival: '11h05',
        },
        {
            id: 'cl-142',
            time: '15:00',
            bus: 'CL-142',
            direct: false,
            remainingKg: 55,
            totalKg: 150,
        },
    ],
};

export const PREREGISTRATIONS = [
    { name: 'Koffi Mensah', detail: '12.5 kg · Parakou · KC-04819' },
    { name: 'Amina Diallo', detail: '4.0 kg · Bohicon · KC-04822' },
    { name: 'Sébastien Houngbédji', detail: '18.2 kg · Natitingou · KC-04825' },
    { name: 'Nadège Tokpanou', detail: '7.8 kg · Lomé (Togo) · KC-04831' },
];

export const RECENT_CLIENTS = [
    { name: 'Société Bénin Transit', phone: '+229 21 30 45 12' },
    { name: 'Dr Mensah', phone: '+229 97 44 11 22' },
    { name: 'Ets Alidou', phone: '+229 96 55 33 00' },
];

export const WEIGHT_PRESETS = [0.5, 1, 2.5, 5, 10, 12.5, 15, 25];

export const DIMENSIONS = [
    'Enveloppe / Document (30 × 22 × 2 cm)',
    'Carton S (25 × 20 × 12 cm)',
    'Carton M (35 × 25 × 15 cm)',
    'Carton L (50 × 40 × 30 cm)',
    'Hors Gabarit / Sac (Soute Spéciale)',
];

export const PICKUP_POINTS: Record<string, string[]> = {
    pku: [
        'Agence Principale Gare Nord (Parakou)',
        'Point Relais Zongo (Parakou)',
        'Agence Banikanni (Parakou)',
    ],
    boh: ['Gare Routière Centrale (Bohicon)'],
    nat: ['Agence Nord (Natitingou)'],
    ptn: ['Agence Ouando (Porto-Novo)'],
    lom: ['Hub International (Lomé)'],
};

export const WEIGHT_TIERS: { maxKg: number; label: string; price: number }[] = [
    { maxKg: 2, label: 'Palier 0-2 kg', price: 1200 },
    { maxKg: 5, label: 'Palier 2-5 kg', price: 1800 },
    { maxKg: 10, label: 'Palier 5-10 kg', price: 2500 },
    { maxKg: 15, label: 'Palier 10-15 kg', price: 3500 },
    { maxKg: 25, label: 'Palier 15-25 kg', price: 5000 },
    { maxKg: 30, label: 'Palier 25-30 kg', price: 6500 },
    {
        maxKg: Number.POSITIVE_INFINITY,
        label: 'Hors gabarit (> 30 kg)',
        price: 9000,
    },
];

export const HIGH_VALUE_APPROVAL_THRESHOLD_FCFA = 300_000;

export function valueSurchargeBasisPoints(declaredValue: number): number {
    if (declaredValue <= 10_000) {
        return 0;
    }

    if (declaredValue <= 150_000) {
        return 200;
    }

    if (declaredValue <= HIGH_VALUE_APPROVAL_THRESHOLD_FCFA) {
        return 300;
    }

    return 500;
}

export function computeQuote(
    weightKg: number,
    nature: ParcelNature,
    declaredValue: number,
    international: boolean,
    appliedSurchargeBasisPoints = valueSurchargeBasisPoints(declaredValue),
): MockQuote {
    const tier =
        WEIGHT_TIERS.find((t) => weightKg <= t.maxKg) ??
        WEIGHT_TIERS[WEIGHT_TIERS.length - 1];
    const extras: MockQuoteLine[] = [];

    if (declaredValue > 0) {
        const rateLabel = (appliedSurchargeBasisPoints / 100)
            .toFixed(1)
            .replace('.', ',');

        extras.push({
            label: `Majoration valeur (${rateLabel}% sur ${formatFcfaShort(declaredValue)})`,
            amount: Math.round(
                (declaredValue * appliedSurchargeBasisPoints) / 10_000,
            ),
        });
    }

    if (nature === 'fragile') {
        extras.push({
            label: 'Supplément fragile (manutention soignée)',
            amount: 500,
        });
    }

    if (nature === 'perissable') {
        extras.push({
            label: 'Supplément périssable (priorité soute)',
            amount: 300,
        });
    }

    extras.push({
        label: 'Provision douanière',
        amount: international ? 1500 : 0,
        hint: international ? undefined : 'National',
    });

    const ht = tier.price + extras.reduce((sum, e) => sum + e.amount, 0);
    const vat = Math.round(ht * 0.18);

    return {
        baseLabel: `Fret de base (${tier.label})`,
        base: tier.price,
        referenceSurchargeBasisPoints: valueSurchargeBasisPoints(declaredValue),
        appliedSurchargeBasisPoints,
        extras,
        ht,
        vat,
        ttc: ht + vat,
    };
}

export function formatFcfa(amount: number): string {
    return `${Math.round(amount)
        .toLocaleString('fr-FR')
        .replace(/[\u00a0\u202f]/g, ' ')} FCFA`;
}

export function formatFcfaShort(amount: number): string {
    return `${Math.round(amount)
        .toLocaleString('fr-FR')
        .replace(/[\u00a0\u202f]/g, ' ')} F`;
}

const BILLS = [10000, 5000, 2000, 1000, 500];
const COINS = [250, 200, 100, 50, 25];

export function computeChangeBreakdown(change: number): string {
    const parts: string[] = [];
    let rest = change;

    for (const bill of BILLS) {
        const count = Math.floor(rest / bill);

        if (count > 0) {
            parts.push(`${count}× Billet ${bill.toLocaleString('fr-FR')} F`);
            rest -= count * bill;
        }
    }

    for (const coin of COINS) {
        const count = Math.floor(rest / coin);

        if (count > 0) {
            parts.push(`${count}× Pièce ${coin.toLocaleString('fr-FR')} F`);
            rest -= count * coin;
        }
    }

    if (rest > 0) {
        parts.push(`${rest.toLocaleString('fr-FR')} F à arrondir`);
    }

    return parts.join(' + ') || 'Aucune monnaie';
}

export function todayRef(suffix = '00142'): string {
    const d = new Date();
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');

    return `KC-${y}${m}${day}-${suffix}`;
}

export const NATURE_LABELS: Record<ParcelNature, string> = {
    standard: 'Standard',
    fragile: 'Fragile',
    perissable: 'Périssable',
    valeur: 'Valeur déclarée',
};
