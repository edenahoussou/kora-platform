import { FlaskConical, RotateCcw } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { cn } from '@/lib/utils';
import {
    arrivalLabel,
    clockLabel,
    crewAssignments,
    minutes,
    saleState,
} from './one-off-demo';
import type { DemoDeparture, StopCatalog } from './one-off-demo';
import { Confirm, ProgrammingButton as Button, dateLabel } from './shared';
import { formatTimezoneCountry } from './timezone-utils';
import type { References } from './types';

export type OneOffCalendarProps = {
    entries: DemoDeparture[];
    routes: StopCatalog['routes'];
    people: References['people'];
    demoNow: number;
    highlighted: { id: string; revision: number } | null;
    onOpen: (entry: DemoDeparture, tariffOnly: boolean) => void;
};

export function OneOffCalendarCard({
    entry,
    demo,
    compact = false,
}: {
    entry: DemoDeparture;
    demo: OneOffCalendarProps;
    compact?: boolean;
}) {
    const selection = useRef<HTMLElement>(null);
    const revision =
        demo.highlighted?.id === entry.id ? demo.highlighted.revision : null;
    const state = saleState(entry, demo.demoNow, demo.routes);
    const crew = compact ? [] : crewAssignments(entry.crew, demo.people);
    const status =
        entry.state === 'draft'
            ? 'Brouillon · hors vente'
            : state === 'open'
              ? 'Publié · vente ouverte'
              : entry.heldForFare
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
            data-demo-departure={entry.id}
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
                    <FlaskConical size={11} aria-hidden="true" /> Démo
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
                        {entry.bus || 'Bus à affecter'} · Arrivée{' '}
                        {arrivalLabel(entry)} ·{' '}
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
            {(entry.state === 'draft' || entry.heldForFare) && (
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    className={cn(
                        'w-fit max-w-full cursor-pointer whitespace-normal',
                        compact && 'h-auto min-h-7 px-1.5 py-1 text-[0.625rem]',
                    )}
                    onClick={() =>
                        demo.onOpen(entry, entry.state === 'published')
                    }
                >
                    {entry.state === 'draft'
                        ? 'Reprendre'
                        : 'Compléter le tarif'}
                </Button>
            )}
        </article>
    );
}

export function OneOffCalendarLegend({ onReset }: { onReset: () => void }) {
    const [confirmReset, setConfirmReset] = useState(false);
    const [resetError, setResetError] = useState(false);

    return (
        <>
            <div className="flex flex-wrap items-center justify-between gap-2 px-1 text-xs text-muted-foreground">
                <p className="flex items-center gap-1.5">
                    <FlaskConical size={14} aria-hidden="true" /> Les départs
                    Démo sont enregistrés dans ce navigateur et affichés en plus
                    du planning filtré.
                </p>
                <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    className="cursor-pointer"
                    onClick={() => setConfirmReset(true)}
                >
                    <RotateCcw strokeWidth={1.5} /> Réinitialiser la démo
                </Button>
            </div>
            <Confirm
                open={confirmReset}
                title="Réinitialiser la démonstration ?"
                onClose={() => {
                    setConfirmReset(false);
                    setResetError(false);
                }}
                action={
                    <Button
                        type="button"
                        variant="destructive"
                        onClick={() => {
                            try {
                                onReset();
                                setConfirmReset(false);
                            } catch {
                                setResetError(true);
                            }
                        }}
                    >
                        Réinitialiser
                    </Button>
                }
            >
                <p className="text-sm">
                    Les brouillons et les départs de démonstration enregistrés
                    dans ce navigateur seront supprimés.
                </p>
                {resetError && (
                    <p role="alert" className="text-sm text-destructive">
                        Le navigateur n’a pas pu réinitialiser la démonstration.
                    </p>
                )}
            </Confirm>
        </>
    );
}
