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
            <Surface className="grid gap-3 border-white/15 bg-kora p-4 text-white">
                <div className="flex flex-wrap items-center justify-between gap-1.5">
                    <h3 className="text-xs font-extrabold">Aperçu du départ</h3>
                    <span className="rounded-md bg-white/10 px-1.5 py-0.5 text-[0.625rem] font-bold text-white">
                        {stops.length === 0
                            ? 'Direct'
                            : `${stops.length} arrêt${stops.length > 1 ? 's' : ''}`}
                    </span>
                </div>
                <ol className="grid gap-1.5 text-xs">
                    <li className="flex items-start gap-2 font-bold break-words">
                        <MapPin
                            size={14}
                            strokeWidth={2}
                            className="mt-0.5 shrink-0 text-gold"
                        />
                        <span className="min-w-0">
                            {departure.origin || 'Point de départ'}
                        </span>
                    </li>
                    {stops.map((stop) => (
                        <li
                            key={stop}
                            className="ml-1.5 border-l border-white/25 pl-3 leading-snug break-words text-white/80"
                        >
                            {stop}
                        </li>
                    ))}
                    <li className="flex items-start gap-2 font-bold break-words">
                        <Flag
                            size={14}
                            strokeWidth={2}
                            className="mt-0.5 shrink-0 text-gold"
                        />
                        <span className="min-w-0">
                            {departure.destination || 'Point d’arrivée'}
                        </span>
                    </li>
                </ol>
                <dl className="grid grid-cols-2 gap-2 border-t border-white/20 pt-2.5 text-[0.6875rem]">
                    <div className="min-w-0">
                        <dt className="flex items-center gap-1 text-white/75">
                            <CalendarClock size={12} className="shrink-0" />{' '}
                            Départ
                        </dt>
                        <dd className="mt-0.5 font-bold tabular-nums">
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
                        <dd className="mt-0.5 font-bold tabular-nums">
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
