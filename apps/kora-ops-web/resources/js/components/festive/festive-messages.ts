import type { FestiveSeason } from '@/types/festive';

export type FestiveMessages = {
    /** Login panel. */
    eyebrow: string;
    title: string;
    titleAccent: string;
    lead: string;
    /** Dashboard hero: `{greeting} {firstName}, {dashboardAccent}`. */
    greeting: string;
    dashboardAccent: string;
};

export function festiveMessages({ key, year }: FestiveSeason): FestiveMessages {
    switch (key) {
        case 'christmas':
            return {
                eyebrow: 'La route des fêtes',
                title: 'Joyeux Noël',
                titleAccent: "à toute l'équipe.",
                lead: 'Derrière chaque billet, il y a une famille qui se retrouve. Merci de rendre ces voyages possibles.',
                greeting: 'Joyeux Noël',
                dashboardAccent: 'merci de rapprocher les familles.',
            };
        case 'holidays':
            return {
                eyebrow: 'La route des fêtes',
                title: 'Belles fêtes',
                titleAccent: "à toute l'équipe.",
                lead: "L'année se termine, les voyages continuent. Merci pour votre engagement sur chaque départ.",
                greeting: 'Belles fêtes',
                dashboardAccent: "merci d'être sur la route avec nous.",
            };
        case 'new_year':
            return {
                eyebrow: 'La route continue',
                title: 'Bonne année',
                titleAccent: `${year} à tous.`,
                lead: "Merci pour le chemin parcouru ensemble. Que cette nouvelle année soit belle, sur la route comme à l'arrivée.",
                greeting: 'Bonne année',
                dashboardAccent: 'en route pour de nouveaux trajets.',
            };
    }
}
