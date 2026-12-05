import { Link } from '@inertiajs/react';
import { CalendarPlus } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { cn } from '@/lib/utils';
import departures from '@/routes/departures';
import {
    arrivalLabel,
    busLabel,
    clockLabel,
    crewAssignments,
    minutes,
    saleState,
} from './one-off';
import type { OneOffDeparture } from './one-off';
import { ProgrammingButton as Button, dateLabel } from './shared';
import { formatTimezoneCountry } from './timezone-utils';
import type { References } from './types';

export type OneOffCalendarProps = {
    entries: OneOffDeparture[];
    people: References['people'];
    buses: References['buses'];
    now: number;
    highlighted: { id: string; revision: number } | null;
    onOpen: (entry: OneOffDeparture, tariffOnly: boolean) => void;
};

export function OneOffCalendarCard({
    entry,
    oneOff,
    compact = false,
}: {
    entry: OneOffDeparture;
    oneOff: OneOffCalendarProps;
    compact?: boolean;
}) {
    const selection = useRef<HTMLElement>(null);
    const revision =
        oneOff.highlighted?.id === entry.id
            ? oneOff.highlighted.revision
            : null;
    const state = saleState(entry, oneOff.now, 0);
    const crew = compact ? [] : crewAssignments(entry.crew, oneOff.people);
    const missingFare = Object.keys(entry.prices).length === 0;
    const stopCount = entry.stops.length + 2;
    const incompleteFares =
        Object.keys(entry.prices).length < (stopCount * (stopCount - 1)) / 2;
    const status = entry.cancelled
        ? 'Annulé'
        : entry.state === 'draft'
          ? 'Brouillon · hors vente'
          : state === 'open'
            ? 'Publié · vente ouverte'
            : state === 'missing' && missingFare
              ? 'Publié · tarif à définir'
              : 'Publié · vente fermée';

    useEffect(() => {
        if (
            !compact &&
            revision !== null &&
            selection.current?.getClientRects().length
        ) {
            selection.current.focus({ preventScroll: true });
            selection.current.scrollIntoView({ block: 'nearest' });
        }
    }, [compact, revision]);

    return (
        <article
            key={revision ?? entry.id}
            ref={selection}
            tabIndex={-1}
            className={cn(
                'grid min-w-0 content-start rounded-xl border border-emerald-600/25 bg-emerald-500/5',
                compact ? 'gap-1.5 p-2' : 'gap-2.5 p-3.5',
                revision !== null && 'one-off-highlight border-gold/60',
            )}
            data-one-off-departure={entry.id}
        >
            <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                <time
                    className={cn(
                        'font-mono font-bold tabular-nums',
                        compact ? 'text-xs' : 'text-sm',
                    )}
                >
                    {clockLabel(minutes(entry.time))}
                </time>
                <span className="inline-flex items-center gap-1 rounded bg-emerald-500/12 px-1.5 py-0.5 text-[0.625rem] font-bold text-emerald-800 dark:text-emerald-300">
                    <CalendarPlus size={11} aria-hidden="true" /> Ponctuel
                </span>
                {!compact && (
                    <span className="ml-auto text-xs text-muted-foreground">
                        {dateLabel(entry.date)}
                    </span>
                )}
            </div>
            <p className="text-xs font-extrabold break-words">
                {entry.origin} → {entry.destination}
            </p>
            <p className="text-xs font-semibold text-muted-foreground">
                {status}
            </p>
            {!compact && (
                <>
                    <p className="text-xs break-words text-muted-foreground">
                        {entry.stops.join(' → ') || 'Direct'} ·{' '}
                        {busLabel(entry.bus, oneOff.buses) || 'Bus à affecter'}{' '}
                        · Arrivée {arrivalLabel(entry)} ·{' '}
                        {formatTimezoneCountry(entry.timezone)}
                    </p>
                    {crew.some(({ person }) => person) && (
                        <p className="text-xs break-words text-muted-foreground">
                            {crew
                                .flatMap(({ label, person }) =>
                                    person
                                        ? [`${label} · ${person.label}`]
                                        : [],
                                )
                                .join(' · ')}
                        </p>
                    )}
                    {crew.some(({ person }) => !person) && (
                        <p className="text-xs text-muted-foreground">
                            Équipage à compléter
                        </p>
                    )}
                </>
            )}
            {(entry.state === 'draft' ||
                (entry.operationalStatus === 'scheduled' &&
                    state !== 'departed' &&
                    incompleteFares)) && (
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    className={cn(
                        'w-fit max-w-full cursor-pointer whitespace-normal',
                        compact && 'h-auto min-h-7 px-1.5 py-1 text-[0.625rem]',
                    )}
                    onClick={() =>
                        oneOff.onOpen(entry, entry.state === 'published')
                    }
                >
                    {entry.state === 'draft'
                        ? 'Reprendre'
                        : 'Compléter le tarif'}
                </Button>
            )}
            {!compact && entry.departureUuid && (
                <Button
                    size="sm"
                    variant="ghost"
                    asChild
                    className="w-fit px-0"
                >
                    <Link href={departures.show(entry.departureUuid)}>
                        Voir le départ
                    </Link>
                </Button>
            )}
        </article>
    );
}
