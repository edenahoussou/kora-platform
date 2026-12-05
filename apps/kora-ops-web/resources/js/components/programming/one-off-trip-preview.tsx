import {
    BusFront,
    CalendarClock,
    Clock3,
    Flag,
    MapPin,
    Ticket,
    UsersRound,
} from 'lucide-react';
import type { ReactNode } from 'react';
import {
    Surface,
    crewFields,
    dateLabel,
} from '@/components/programming/shared';
import { arrivalLabel, clockLabel, minutes, saleClosesLabel } from './one-off';
import type { OneOffDeparture, saleState } from './one-off';
import { formatTimezoneCountry } from './timezone-utils';

export function OneOffTripPreview({
    departure,
    busName,
    busSeats,
    assigned,
    sale,
}: {
    departure: OneOffDeparture;
    busName?: string;
    busSeats?: number;
    assigned?: number;
    sale?: ReactNode;
}) {
    const stops = departure.stops.filter(Boolean);

    return (
        <aside
            aria-label="Aperçu du départ"
            className="min-w-0 self-start xl:sticky xl:top-24"
        >
            <Surface className="grid gap-5 border-white/15 bg-kora p-5 text-white sm:p-6 dark:border-digital/50 dark:bg-[color-mix(in_srgb,var(--kora)_54%,var(--digital))]">
                <div className="flex flex-wrap items-center justify-between gap-1.5">
                    <h3 className="text-base font-extrabold">
                        Aperçu du départ
                    </h3>
                    <span className="rounded-md border border-gold/30 bg-gold/12 px-2 py-1 text-xs font-bold text-gold">
                        {stops.length === 0
                            ? 'Direct'
                            : `${stops.length} arrêt${stops.length > 1 ? 's' : ''}`}
                    </span>
                </div>
                <ol className="relative grid gap-3 before:absolute before:inset-y-4 before:left-4 before:w-px before:bg-gold/30">
                    <li
                        key={`origin:${departure.origin}`}
                        className="one-off-update relative flex items-center gap-3"
                    >
                        <span className="grid size-8 shrink-0 place-items-center rounded-lg border border-gold/40 bg-kora text-gold dark:bg-[#284e84]">
                            <MapPin
                                size={16}
                                strokeWidth={1.8}
                                aria-hidden="true"
                            />
                        </span>
                        <div className="min-w-0">
                            <p className="text-xs text-white/75">Départ</p>
                            <p className="text-sm font-bold break-words">
                                {departure.origin || 'Point de départ'}
                            </p>
                        </div>
                    </li>
                    {stops.map((stop) => (
                        <li
                            key={stop}
                            className="one-off-update relative flex items-center gap-3 leading-snug text-white/85"
                        >
                            <span className="grid w-8 shrink-0 place-items-center">
                                <span
                                    className="size-2 rounded-full bg-gold"
                                    aria-hidden="true"
                                />
                            </span>
                            <span className="min-w-0 text-xs font-semibold break-words">
                                {stop}
                            </span>
                        </li>
                    ))}
                    <li
                        key={`destination:${departure.destination}`}
                        className="one-off-update relative flex items-center gap-3"
                    >
                        <span className="grid size-8 shrink-0 place-items-center rounded-lg border border-gold/40 bg-kora text-gold dark:bg-[#284e84]">
                            <Flag
                                size={16}
                                strokeWidth={1.8}
                                aria-hidden="true"
                            />
                        </span>
                        <div className="min-w-0">
                            <p className="text-xs text-white/75">Arrivée</p>
                            <p className="text-sm font-bold break-words">
                                {departure.destination || 'Point d’arrivée'}
                            </p>
                        </div>
                    </li>
                </ol>
                <dl className="grid grid-cols-2 gap-x-4 gap-y-2 border-t border-white/20 pt-4 text-xs">
                    <div className="min-w-0">
                        <dt className="flex items-center gap-1 text-white/75">
                            <CalendarClock size={12} className="shrink-0" />{' '}
                            Départ
                        </dt>
                        <dd
                            key={`${departure.date}:${departure.time}:${departure.timezone}`}
                            className="one-off-update mt-1 font-mono text-sm font-bold tabular-nums"
                        >
                            {departure.date && dateLabel(departure.date)}
                            {departure.time
                                ? ` · ${clockLabel(minutes(departure.time))}`
                                : ' · Heure à choisir'}
                        </dd>
                    </div>
                    <div className="min-w-0">
                        <dt className="flex items-center gap-1 text-white/75">
                            <Clock3 size={12} className="shrink-0" /> Arrivée
                            estimée
                        </dt>
                        <dd className="mt-1 font-mono text-sm font-bold tabular-nums">
                            {arrivalLabel(departure)}
                        </dd>
                    </div>
                    {departure.timezone && (
                        <div className="col-span-2">
                            <dt className="sr-only">Fuseau horaire</dt>
                            <dd className="text-white/75">
                                {formatTimezoneCountry(departure.timezone)}
                            </dd>
                        </div>
                    )}
                </dl>
                {assigned !== undefined && (
                    <div className="grid grid-cols-2 gap-3 border-t border-white/20 pt-4">
                        <div className="rounded-xl bg-white/10 p-3">
                            <p className="flex items-center gap-1.5 text-xs text-white/75">
                                <BusFront size={15} className="text-gold" /> Bus
                                retenu
                            </p>
                            <p
                                key={`${departure.bus}:${busSeats}`}
                                className="one-off-update mt-1 text-sm font-bold"
                            >
                                {busName || 'À sélectionner'}
                            </p>
                            {busSeats && (
                                <p className="text-xs text-white/75">
                                    {busSeats} places vendables
                                </p>
                            )}
                        </div>
                        <div className="rounded-xl bg-white/10 p-3">
                            <p className="flex items-center gap-1.5 text-xs text-white/75">
                                <UsersRound size={15} className="text-gold" />{' '}
                                Équipage
                            </p>
                            <p
                                key={assigned}
                                className="one-off-update mt-1 text-sm font-bold"
                            >
                                {assigned} sur {crewFields.length} affectés
                            </p>
                            <div
                                className="mt-2 grid grid-cols-4 gap-1"
                                aria-hidden="true"
                            >
                                {crewFields.map(({ key }, index) => (
                                    <span
                                        key={key}
                                        className={`h-1 rounded-full motion-safe:transition-colors ${index < assigned ? 'bg-gold' : 'bg-white/15'}`}
                                    />
                                ))}
                            </div>
                        </div>
                    </div>
                )}
                {sale}
            </Surface>
        </aside>
    );
}

export function OneOffSaleSummary({
    departure,
    state,
    pricedCount,
    segmentsCount,
    tariffOnly,
    cutoffMinutes,
}: {
    departure: OneOffDeparture;
    state: ReturnType<typeof saleState>;
    pricedCount: number;
    segmentsCount: number;
    tariffOnly: boolean;
    cutoffMinutes: number;
}) {
    const summary = {
        open: {
            title: tariffOnly
                ? 'Vente ouverte à l’enregistrement'
                : 'Vente ouverte à la publication',
            text: `La vente des trajets tarifés est possible jusqu’à ${saleClosesLabel(departure, cutoffMinutes)}.`,
        },
        missing: {
            title: 'Tarif à définir',
            text: tariffOnly
                ? 'Renseignez au moins un tarif pour ouvrir la vente.'
                : 'Renseignez un tarif maintenant ou publiez ce départ hors vente.',
        },
        closed: {
            title: 'Vente fermée',
            text: `La limite de vente est passée à ${saleClosesLabel(departure, cutoffMinutes)}. ${tariffOnly ? 'Vous pouvez enregistrer le tarif.' : 'Vous pouvez publier ce départ pour l’exploitation.'}`,
        },
        departed: {
            title: 'Heure de départ passée',
            text: tariffOnly
                ? 'Vous pouvez enregistrer le tarif.'
                : 'Modifiez le créneau avant de publier.',
        },
    }[state];

    return (
        <section
            aria-label="Effet sur la vente"
            className="one-off-reveal grid gap-3 rounded-xl border border-white/15 bg-white/10 p-4"
        >
            <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
                <p className="flex items-center gap-2 text-xs font-extrabold text-gold">
                    <Ticket size={16} aria-hidden="true" /> Vente de billets
                </p>
                <p className="flex items-center gap-1.5 text-xs text-white/80">
                    <strong
                        key={pricedCount}
                        className="one-off-update font-mono text-gold"
                    >
                        {pricedCount}/{segmentsCount}
                    </strong>{' '}
                    trajets tarifés
                </p>
            </div>
            <div role="status">
                <div key={state} className="one-off-update">
                    <h4 className="text-base font-extrabold">
                        {summary.title}
                    </h4>
                    <p className="mt-1 text-xs leading-relaxed text-white/85">
                        {summary.text}
                    </p>
                </div>
            </div>
        </section>
    );
}
