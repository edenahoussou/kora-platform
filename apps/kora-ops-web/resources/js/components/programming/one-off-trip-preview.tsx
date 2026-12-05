import { CalendarClock, Clock3, Flag, MapPin } from 'lucide-react';
import { Surface, dateLabel } from '@/components/programming/shared';
import { arrivalLabel, clockLabel, minutes } from './one-off-demo';
import type { DemoDeparture } from './one-off-demo';
import { formatTimezoneCountry } from './timezone-utils';

export function OneOffTripPreview({ departure }: { departure: DemoDeparture }) {
    const stops = departure.stops.filter(Boolean);

    return (
        <aside aria-label="Aperçu du départ" className="xl:sticky xl:top-6">
            <Surface>
                <span className="text-[0.6875rem] font-extrabold tracking-wider text-gold uppercase">
                    Aperçu du départ
                </span>
                <h3 className="mt-2 text-base font-extrabold text-foreground">
                    {stops.length ? 'Desserte avec arrêts' : 'Trajet direct'}
                </h3>
                <div className="mt-4 grid gap-3 rounded-xl border border-digital/20 bg-digital/5 p-3.5">
                    <ol className="grid gap-2.5 text-xs">
                        <li className="flex items-center gap-2 font-extrabold text-foreground">
                            <MapPin
                                size={14}
                                strokeWidth={2}
                                className="shrink-0 text-digital"
                            />
                            {departure.origin || 'Point de départ à renseigner'}
                        </li>
                        {stops.map((stop) => (
                            <li
                                key={stop}
                                className="ml-1 border-l border-digital/30 pl-3 font-medium text-muted-foreground"
                            >
                                {stop}
                            </li>
                        ))}
                        <li className="flex items-center gap-2 font-extrabold text-foreground">
                            <Flag
                                size={14}
                                strokeWidth={2}
                                className="shrink-0 text-digital"
                            />
                            {departure.destination ||
                                'Point d’arrivée à renseigner'}
                        </li>
                    </ol>
                    <dl className="grid grid-cols-2 gap-3 border-t border-border pt-3 text-xs">
                        <div>
                            <dt className="flex items-center gap-1.5 font-medium text-muted-foreground">
                                <CalendarClock size={13} /> Départ prévu
                            </dt>
                            <dd className="mt-1 font-bold text-foreground tabular-nums">
                                {departure.date && dateLabel(departure.date)}
                                {departure.time
                                    ? ` · ${clockLabel(minutes(departure.time))}`
                                    : ' · Heure à choisir'}
                            </dd>
                            {departure.timezone && (
                                <dd className="mt-0.5 text-[0.6875rem] text-muted-foreground">
                                    {formatTimezoneCountry(departure.timezone)}
                                </dd>
                            )}
                        </div>
                        <div>
                            <dt className="flex items-center gap-1.5 font-medium text-muted-foreground">
                                <Clock3 size={13} /> Arrivée estimée
                            </dt>
                            <dd className="mt-1 font-bold text-foreground tabular-nums">
                                {arrivalLabel(departure)}
                            </dd>
                        </div>
                    </dl>
                </div>
            </Surface>
        </aside>
    );
}
