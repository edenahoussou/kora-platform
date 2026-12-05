import { CalendarClock, Clock3, Flag, MapPin } from 'lucide-react';
import { Surface, dateLabel } from '@/components/programming/shared';
import { arrivalLabel, clockLabel, minutes } from './one-off-demo';
import type { DemoDeparture } from './one-off-demo';
import { formatTimezoneCountry } from './timezone-utils';

export function OneOffTripPreview({ departure }: { departure: DemoDeparture }) {
    const stops = departure.stops.filter(Boolean);

    return (
        <aside
            aria-label="Aperçu du départ"
            className="min-w-0 xl:sticky xl:top-6"
        >
            <Surface className="grid gap-5 border-white/15 bg-kora p-5 text-white sm:p-6">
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
                    <li className="relative flex items-center gap-3">
                        <span className="grid size-8 shrink-0 place-items-center rounded-lg border border-gold/40 bg-kora text-gold">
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
                            className="relative flex items-center gap-3 leading-snug text-white/85"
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
                    <li className="relative flex items-center gap-3">
                        <span className="grid size-8 shrink-0 place-items-center rounded-lg border border-gold/40 bg-kora text-gold">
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
                        <dd className="mt-1 font-mono text-sm font-bold tabular-nums">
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
            </Surface>
        </aside>
    );
}
