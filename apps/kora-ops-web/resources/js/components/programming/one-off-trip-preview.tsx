import {
    BusFront,
    CalendarClock,
    Circle,
    Clock3,
    FilePenLine,
    Flag,
    Info,
    MapPin,
} from 'lucide-react';
import { dateLabel } from '@/components/programming/shared';
import { arrivalLabel, clockLabel, minutes } from './one-off-demo';
import type { DemoDeparture } from './one-off-demo';
import { formatTimezoneCountry } from './timezone-utils';

export function OneOffTripPreview({
    departure,
    step,
    canDraft,
}: {
    departure: DemoDeparture;
    step: number;
    canDraft: boolean;
}) {
    const stops = departure.stops.filter(Boolean);
    const arrival = arrivalLabel(departure);

    return (
        <aside className="grid min-w-0 gap-3 lg:sticky lg:top-4">
            <section
                aria-label="Aperçu du départ"
                className="overflow-hidden rounded-2xl border border-kora/70 bg-kora text-white shadow-sm dark:border-white/12"
            >
                <div className="border-b border-white/12 bg-linear-to-br from-white/10 to-transparent px-4 py-4 sm:px-5">
                    <div className="flex items-center justify-between gap-3">
                        <div className="flex items-center gap-2.5">
                            <span className="grid size-8 place-items-center rounded-lg bg-white/12 text-gold">
                                <BusFront size={17} strokeWidth={1.65} />
                            </span>
                            <h2 className="text-sm font-extrabold">
                                Aperçu du départ
                            </h2>
                        </div>
                        <span className="rounded-lg bg-white/12 px-2 py-1 text-xs font-semibold text-white">
                            {stops.length
                                ? `${stops.length} arrêt${stops.length > 1 ? 's' : ''}`
                                : 'Direct'}
                        </span>
                    </div>
                </div>
                <div className="px-4 py-4 sm:px-5">
                    <ol className="relative grid gap-4 before:absolute before:inset-y-3 before:left-2.5 before:w-px before:bg-white/25">
                        <li className="relative flex items-start gap-3">
                            <MapPin
                                className="size-5 shrink-0 bg-kora text-gold"
                                strokeWidth={1.75}
                                aria-hidden="true"
                            />
                            <div className="min-w-0">
                                <p className="text-xs text-white/70">Départ</p>
                                <p className="text-base leading-snug font-bold break-words">
                                    {departure.origin ||
                                        'Sélectionner un point de départ'}
                                </p>
                            </div>
                        </li>
                        {stops.map((stop) => (
                            <li
                                key={stop}
                                className="relative flex items-center gap-3"
                            >
                                <Circle
                                    size={20}
                                    className="shrink-0 bg-kora p-1.5 text-white/75"
                                    aria-hidden="true"
                                />
                                <p className="text-sm font-medium break-words text-white/85">
                                    {stop}
                                </p>
                            </li>
                        ))}
                        <li className="relative flex items-start gap-3">
                            <Flag
                                className="size-5 shrink-0 bg-kora text-gold"
                                strokeWidth={1.75}
                                aria-hidden="true"
                            />
                            <div className="min-w-0">
                                <p className="text-xs text-white/70">Arrivée</p>
                                <p className="text-base leading-snug font-bold break-words">
                                    {departure.destination ||
                                        'Sélectionner un point d’arrivée'}
                                </p>
                            </div>
                        </li>
                    </ol>
                </div>
                <dl className="grid grid-cols-2 gap-3 border-t border-white/12 bg-white/6 px-4 py-3.5 sm:px-5">
                    <div>
                        <dt className="flex items-center gap-1.5 text-xs text-white/75">
                            <CalendarClock size={14} /> Départ prévu
                        </dt>
                        <dd className="mt-1 font-mono text-xs font-bold">
                            {departure.date && dateLabel(departure.date)}
                            {departure.time
                                ? ` · ${clockLabel(minutes(departure.time))}`
                                : ' · Heure à choisir'}
                            {departure.timezone && (
                                <span className="mt-0.5 block font-sans font-medium text-white/75">
                                    {formatTimezoneCountry(departure.timezone)}
                                </span>
                            )}
                        </dd>
                    </div>
                    <div>
                        <dt className="flex items-center gap-1.5 text-xs text-white/75">
                            <Clock3 size={14} /> Arrivée estimée
                        </dt>
                        <dd className="mt-1 font-mono text-xs font-bold">
                            {arrival}
                        </dd>
                    </div>
                </dl>
            </section>
            <div className="flex gap-3 rounded-2xl border border-border bg-card p-3.5">
                <span className="grid size-8 shrink-0 place-items-center rounded-lg bg-gold/15 text-kora dark:text-gold">
                    {canDraft ? (
                        <FilePenLine size={16} strokeWidth={1.65} />
                    ) : (
                        <Info size={16} strokeWidth={1.65} />
                    )}
                </span>
                <div>
                    <p className="text-sm font-bold">
                        {step === 1
                            ? 'Affecter le bus plus tard'
                            : 'Continuer plus tard'}
                    </p>
                    <p className="mt-0.5 text-xs leading-relaxed text-muted-foreground">
                        {canDraft
                            ? 'Enregistrez le brouillon pour le retrouver au créneau choisi dans Programmation.'
                            : 'Sélectionnez les deux points puis renseignez la date et l’heure pour obtenir un brouillon enregistrable.'}
                    </p>
                </div>
            </div>
        </aside>
    );
}
