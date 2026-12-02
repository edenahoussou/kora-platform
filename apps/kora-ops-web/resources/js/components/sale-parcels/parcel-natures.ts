import type { ParcelNatureOption } from './types';

/**
 * Nature catalogue shown at the counter.
 *
 * Amounts are display placeholders only: every quoted price comes from
 * `GET /parcels/data/quote`. Nothing here is ever charged.
 */
export const PARCEL_NATURE_OPTIONS: ParcelNatureOption[] = [
    {
        id: 'standard',
        label: 'Colis Standard',
        badge: 'Courant',
        description: 'Carton, sac, vêtements ou effets personnels emballés',
        basePrice: 0,
        pricePerKg: 0,
    },
    {
        id: 'documents',
        label: 'Courrier & Pli',
        badge: 'Pochette scellée',
        description: 'Documents officiels, contrats, dossiers, passeports',
        basePrice: 0,
        pricePerKg: 0,
    },
    {
        id: 'fragile',
        label: 'Fragile / Électronique',
        badge: 'Manutention +',
        description: 'Équipements sensibles, verrerie, petit électroménager',
        basePrice: 0,
        pricePerKg: 0,
    },
    {
        id: 'express_valeur',
        label: 'Colis Assuré / Valeur',
        badge: 'Sceau & Assurance',
        description:
            'Biens à haute valeur (> 100k FCFA) couverts contre valeur déclarée',
        basePrice: 0,
        pricePerKg: 0,
    },
];
