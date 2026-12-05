import { FlaskConical, RotateCcw } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { cn } from '@/lib/utils';
import {
    arrivalLabel,
    clockLabel,
    crewAssignments,
    minutes,
    saleState,
    scheduledMinute,
} from './one-off-demo';
import type { DemoDeparture, StopCatalog } from './one-off-demo';
import {
    Confirm,
    ProgrammingButton as Button,
    Surface,
    dateLabel,
} from './shared';
import { formatTimezoneCountry } from './timezone-utils';
import type { References } from './types';

export function OneOffPlanning({
    entries,
    examples,
    routes,
    people,
    date,
    demoNow,
    highlighted,
    onOpen,
    onReset,
}: {
    entries: DemoDeparture[];
    examples: DemoDeparture[];
    routes: StopCatalog['routes'];
    people: References['people'];
    date: string;
    demoNow: number;
    highlighted: { id: string; revision: number } | null;
    onOpen: (entry: DemoDeparture, tariffOnly: boolean) => void;
    onReset: () => void;
}) {
    const [confirmReset, setConfirmReset] = useState(false);
    const [resetError, setResetError] = useState(false);
    const selection = useRef<HTMLLIElement>(null);
    const rows = [...examples, ...entries]
        .filter((entry) => entry.date === date)
        .sort((a, b) => scheduledMinute(a) - scheduledMinute(b));

    useEffect(() => {
        if (highlighted && selection.current) {
            selection.current.focus({ preventScroll: true });
            selection.current.scrollIntoView({ block: 'nearest' });
        }
    }, [date, highlighted]);

    return (
        <Surface className="grid gap-3 p-4 sm:p-5">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 className="flex items-center gap-2 text-sm font-bold">
                        <FlaskConical size={16} strokeWidth={1.5} /> Départs
                        ponctuels de démonstration
                    </h2>
                    <p className="mt-1 text-xs text-muted-foreground">
                        {dateLabel(date)} · Résultats enregistrés dans ce
                        navigateur
                    </p>
                </div>
                <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    onClick={() => setConfirmReset(true)}
                >
                    <RotateCcw strokeWidth={1.5} /> Réinitialiser la démo
                </Button>
            </div>
            {rows.length === 0 && (
                <p className="text-sm text-muted-foreground">
                    Aucun départ de démonstration à cette date.
                </p>
            )}
            <ul className="grid gap-2">
                {rows.map((entry) => {
                    const state = saleState(entry, demoNow, routes);
                    const example = examples.includes(entry);
                    const crew = crewAssignments(entry.crew, people);
                    const assigned = crew.filter(({ person }) => person).length;
                    const isHighlighted = highlighted?.id === entry.id;
                    const status =
                        entry.state === 'draft'
                            ? 'Brouillon · hors vente'
                            : state === 'open'
                              ? 'Publié · vente ouverte'
                              : entry.heldForFare
                                ? 'Publié · tarif à définir'
                                : 'Publié · vente fermée';

                    return (
                        <li
                            key={
                                isHighlighted
                                    ? `${entry.id}:${highlighted.revision}`
                                    : entry.id
                            }
                            ref={isHighlighted ? selection : undefined}
                            tabIndex={-1}
                            className={cn(
                                'grid items-center gap-2 rounded-xl border border-border px-3 py-2.5 sm:grid-cols-[5rem_minmax(0,1fr)_auto]',
                                isHighlighted &&
                                    'one-off-highlight border-gold/60',
                            )}
                        >
                            <time className="font-mono text-sm font-semibold">
                                {clockLabel(minutes(entry.time))}
                            </time>
                            <div className="min-w-0">
                                <p className="text-sm font-semibold break-words">
                                    {entry.origin} → {entry.destination}
                                </p>
                                <p className="text-xs break-words text-muted-foreground">
                                    {entry.stops.join(' → ') || 'Direct'} ·{' '}
                                    {entry.bus || 'Bus à affecter'} · Arrivée{' '}
                                    {arrivalLabel(entry)} ·{' '}
                                    {formatTimezoneCountry(entry.timezone)}
                                </p>
                                {!example && assigned > 0 && (
                                    <p className="mt-1 text-xs break-words text-muted-foreground">
                                        {crew
                                            .filter(({ person }) => person)
                                            .map(
                                                ({ label, person }) =>
                                                    `${label} : ${person!.label}`,
                                            )
                                            .join(' · ')}
                                    </p>
                                )}
                            </div>
                            <div className="flex flex-wrap items-center gap-2 sm:justify-end">
                                <div>
                                    <p className="text-xs font-semibold">
                                        {example
                                            ? 'Départ de référence'
                                            : status}
                                    </p>
                                    {!example && assigned < crew.length && (
                                        <p className="text-xs text-muted-foreground">
                                            Équipage à compléter
                                        </p>
                                    )}
                                </div>
                                {entry.state === 'draft' && (
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={() => onOpen(entry, false)}
                                    >
                                        Reprendre
                                    </Button>
                                )}
                                {entry.state === 'published' &&
                                    entry.heldForFare && (
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={() => onOpen(entry, true)}
                                        >
                                            Compléter le tarif
                                        </Button>
                                    )}
                            </div>
                        </li>
                    );
                })}
            </ul>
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
        </Surface>
    );
}
