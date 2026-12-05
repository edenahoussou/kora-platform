import { Head, router } from '@inertiajs/react';
import { ArrowLeft, ArrowRight, Check, FlaskConical } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import {
    ProgrammingButton as Button,
    Surface,
    dateLabel,
} from '@/components/programming/shared';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { cn } from '@/lib/utils';
import {
    arrivalLabel,
    busConflict,
    clockLabel,
    demoBuses,
    fareSegments,
    hasDuration,
    minutes,
    normalizedPlace,
    routeFor,
    saleState,
} from './one-off-demo';
import type { DemoDeparture } from './one-off-demo';
import { AssignmentStep, ReviewStep, RouteStep } from './one-off-steps';

const steps = ['Trajet et horaire', 'Bus et équipage', 'Vérification'];
export function OneOffEditor({
    initial,
    prefill,
    entries,
    demoDate,
    timezone,
    tariffOnly,
    onClose,
    onSave,
}: {
    initial: DemoDeparture;
    prefill: { origin: string; destination: string } | null;
    entries: DemoDeparture[];
    demoDate: string;
    timezone: string;
    tariffOnly: boolean;
    onClose: () => void;
    onSave: (entry: DemoDeparture) => void;
}) {
    const [departure, setDeparture] = useState(initial);
    const [step, setStep] = useState(
        tariffOnly ? 2 : initial.bus ? 2 : initial.time ? 1 : 0,
    );
    const [exit, setExit] = useState(false);
    const [error, setError] = useState('');
    const heading = useRef<HTMLHeadingElement>(null);
    const bypass = useRef(false);
    const dirty = JSON.stringify(departure) !== JSON.stringify(initial);
    const route = routeFor(departure.origin, departure.destination);
    const points = [
        departure.origin,
        ...departure.stops,
        departure.destination,
    ];
    const normalized = points.map(normalizedPlace);
    const endpoints =
        Boolean(normalized[0] && normalized.at(-1)) &&
        normalized[0] !== normalized.at(-1);
    const stopsValid =
        normalized.every(Boolean) &&
        new Set(normalized).size === normalized.length;
    const timed =
        /^\d{4}-\d{2}-\d{2}$/.test(departure.date) &&
        /^([01]\d|2[0-3]):[0-5]\d$/.test(departure.time);
    const canDraft = endpoints && timed;
    const knownSchedule =
        route.length > 0 &&
        departure.stops.every((stop) =>
            route.slice(1, -1).includes(stop.trim()),
        );
    const suggestedDuration = knownSchedule ? (route.length - 1) * 120 : null;
    const effective = {
        ...departure,
        origin: departure.origin.trim(),
        destination: departure.destination.trim(),
        stops: departure.stops.map((point) => point.trim()).filter(Boolean),
        duration: departure.duration || String(suggestedDuration ?? ''),
    };
    const duplicate = entries.find(
        (entry) =>
            entry.id !== departure.id &&
            entry.state === 'published' &&
            entry.date === departure.date &&
            entry.time === departure.time &&
            normalizedPlace(entry.origin) === normalized[0] &&
            normalizedPlace(entry.destination) === normalized.at(-1),
    );
    const buses = demoBuses.map((bus) => ({
        ...bus,
        conflict: busConflict(effective, bus.code, entries),
    }));
    const available = buses.filter((bus) => bus.seats > 0 && !bus.conflict);
    const chosen = available.find((bus) => bus.code === departure.bus);
    const validBuses = hasDuration(effective) && timed;
    const checkSale = saleState({ ...effective, heldForFare: false }, demoDate);
    const segments = fareSegments(effective);
    const pricedSegments = segments.filter((segment) => segment.price !== null);
    const validPrices = segments.every(
        ({ entered }) => !entered || /^[1-9][0-9]{0,8}$/.test(entered),
    );

    useEffect(() => {
        heading.current?.focus();
    }, [step]);

    useEffect(() => {
        if (!dirty) {
            return;
        }

        function beforeUnload(event: BeforeUnloadEvent) {
            if (!bypass.current) {
                event.preventDefault();
            }
        }
        window.addEventListener('beforeunload', beforeUnload);
        const unsubscribe = router.on(
            'before',
            ({ detail: { visit } }) =>
                bypass.current ||
                Boolean(visit.only.length) ||
                window.confirm(
                    'Quitter le départ et abandonner les modifications ?',
                ),
        );

        return () => {
            window.removeEventListener('beforeunload', beforeUnload);
            unsubscribe();
        };
    }, [dirty]);

    function update(patch: Partial<DemoDeparture>) {
        setDeparture((entry) => ({ ...entry, ...patch }));
        setError('');
    }

    function go(next: number) {
        setError('');
        setStep(next);
    }

    function save(state: DemoDeparture['state']) {
        if (bypass.current) {
            return;
        }

        try {
            bypass.current = true;
            onSave({
                ...effective,
                state,
                heldForFare:
                    state === 'published' && pricedSegments.length === 0,
                prices: Object.fromEntries(
                    segments
                        .filter(({ entered }) => entered)
                        .map(({ key, entered }) => [key, entered]),
                ),
            });
        } catch {
            bypass.current = false;
            setError(
                'Le navigateur ne permet pas d’enregistrer la démonstration. Votre saisie est toujours affichée.',
            );
        }
    }

    function advance(event: React.FormEvent<HTMLFormElement>) {
        event.preventDefault();

        if (!canDraft || !stopsValid) {
            setError(
                'Renseignez des points distincts et retirez les arrêts vides ou répétés.',
            );

            return;
        }

        if (step === 0) {
            go(1);

            return;
        }

        if (
            !tariffOnly &&
            (checkSale === 'departed' || !validBuses || !chosen)
        ) {
            setError(
                'Vérifiez l’horaire, la durée et la disponibilité du bus avant de publier.',
            );

            return;
        }

        if (step === 1) {
            go(2);

            return;
        }

        if (!validPrices || (tariffOnly && !pricedSegments.length)) {
            setError(
                'Saisissez un prix valide en FCFA pour au moins un trajet.',
            );

            return;
        }

        save('published');
    }

    return (
        <div className="grid gap-5 pb-12">
            <Head
                title={
                    tariffOnly
                        ? 'Compléter le tarif'
                        : 'Créer un départ ponctuel'
                }
            />
            <header className="grid gap-3">
                <Button
                    type="button"
                    variant="ghost"
                    className="w-fit"
                    onClick={() => (dirty ? setExit(true) : onClose())}
                >
                    <ArrowLeft strokeWidth={1.5} /> Programmation
                </Button>
                <div className="flex flex-wrap items-center gap-2.5">
                    <h1 className="text-2xl font-extrabold sm:text-3xl">
                        {tariffOnly
                            ? 'Compléter le tarif'
                            : 'Créer un départ ponctuel'}
                    </h1>
                    <span className="inline-flex items-center gap-1.5 rounded-md bg-digital/10 px-2.5 py-1 text-xs font-semibold text-foreground">
                        <FlaskConical size={14} strokeWidth={1.5} /> Données de
                        démonstration
                    </span>
                </div>
            </header>
            {!tariffOnly && (
                <ol
                    aria-label="Étapes de création"
                    className="grid gap-2 sm:grid-cols-3"
                >
                    {steps.map((label, index) => (
                        <li
                            key={label}
                            aria-current={index === step ? 'step' : undefined}
                            className={cn(
                                'flex items-center gap-2.5 rounded-xl border border-border px-3.5 py-2.5 text-sm font-semibold',
                                index === step
                                    ? 'border-gold/50 bg-gold/10'
                                    : 'text-muted-foreground',
                                index !== step && 'hidden sm:flex',
                            )}
                        >
                            <span className="grid size-6 place-items-center rounded-full bg-muted text-xs">
                                {index < step ? <Check size={14} /> : index + 1}
                            </span>
                            <span className="sm:hidden">
                                Étape {index + 1} sur 3 ·{' '}
                            </span>
                            {label}
                        </li>
                    ))}
                </ol>
            )}
            <div
                className={cn(
                    'grid items-start gap-4',
                    step < 2 &&
                        'lg:grid-cols-[minmax(0,2fr)_minmax(16rem,1fr)]',
                )}
            >
                <Surface
                    className={cn(
                        'grid gap-4 p-4 sm:p-6',
                        step < 2 && 'order-2 lg:order-1',
                    )}
                >
                    <h2
                        ref={heading}
                        tabIndex={-1}
                        className="text-lg font-bold outline-none"
                    >
                        {tariffOnly ? 'Tarifs du départ' : steps[step]}
                    </h2>
                    <form onSubmit={advance} className="grid gap-5">
                        {step === 0 && (
                            <RouteStep
                                departure={departure}
                                prefill={prefill}
                                route={route}
                                duplicate={duplicate}
                                demoDate={demoDate}
                                timezone={timezone}
                                update={update}
                            />
                        )}
                        {step === 1 && (
                            <AssignmentStep
                                departure={departure}
                                suggestedDuration={suggestedDuration}
                                validBuses={validBuses}
                                buses={buses}
                                available={available}
                                chosen={chosen}
                                update={update}
                            />
                        )}
                        {step === 2 && (
                            <ReviewStep
                                effective={effective}
                                chosen={chosen}
                                tariffOnly={tariffOnly}
                                checkSale={checkSale}
                                segments={segments}
                                pricedSegments={pricedSegments}
                                departure={departure}
                                update={update}
                                go={go}
                            />
                        )}
                        {error && (
                            <p
                                role="alert"
                                className="text-sm font-medium text-destructive"
                            >
                                {error}
                            </p>
                        )}
                        <footer className="flex flex-wrap items-center justify-between gap-2 border-t border-border pt-4">
                            <div className="flex flex-wrap gap-2">
                                {step > 0 && !tariffOnly && (
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        onClick={() => go(step - 1)}
                                    >
                                        Retour
                                    </Button>
                                )}
                                {!tariffOnly && (
                                    <Button
                                        type="button"
                                        variant="outline"
                                        disabled={!canDraft}
                                        onClick={() => save('draft')}
                                    >
                                        Enregistrer le brouillon
                                    </Button>
                                )}
                            </div>
                            <Button
                                type="submit"
                                disabled={
                                    (step === 1 && (!validBuses || !chosen)) ||
                                    (step === 2 &&
                                        !tariffOnly &&
                                        (!chosen || checkSale === 'departed'))
                                }
                            >
                                {tariffOnly
                                    ? 'Enregistrer le tarif'
                                    : step === 0
                                      ? 'Continuer'
                                      : step === 1
                                        ? 'Vérifier le départ'
                                        : checkSale === 'open'
                                          ? 'Publier le départ'
                                          : 'Publier hors vente'}
                                <ArrowRight strokeWidth={1.5} />
                            </Button>
                        </footer>
                    </form>
                </Surface>
                {step < 2 && (
                    <Surface className="order-1 grid gap-2 p-4 lg:sticky lg:top-4 lg:order-2 lg:p-5">
                        <h2 className="text-xs font-semibold text-muted-foreground">
                            Votre départ
                        </h2>
                        <p className="font-bold break-words">
                            {effective.origin || 'Point de départ'} →{' '}
                            {effective.destination || 'Point d’arrivée'}
                        </p>
                        <p className="text-sm break-words text-muted-foreground">
                            {effective.stops.join(' → ') || 'Direct'}
                        </p>
                        <p className="text-sm text-muted-foreground">
                            {effective.date
                                ? dateLabel(effective.date)
                                : 'Date à choisir'}{' '}
                            ·{' '}
                            {effective.time
                                ? clockLabel(minutes(effective.time))
                                : 'Heure à choisir'}
                        </p>
                        {arrivalLabel(effective) !== 'À estimer' && (
                            <p className="text-sm text-muted-foreground">
                                Arrivée estimée {arrivalLabel(effective)}
                            </p>
                        )}
                    </Surface>
                )}
            </div>
            <Dialog open={exit} onOpenChange={setExit}>
                <DialogContent showClose={false}>
                    <DialogTitle>Quitter la saisie du départ ?</DialogTitle>
                    <DialogDescription>
                        Vos dernières modifications restent à enregistrer.
                    </DialogDescription>
                    {exit && error && (
                        <p role="alert" className="text-sm text-destructive">
                            {error}
                        </p>
                    )}
                    <div className="flex flex-wrap justify-end gap-2">
                        <Button type="button" variant="ghost" onClick={onClose}>
                            Quitter sans enregistrer
                        </Button>
                        {!tariffOnly && canDraft && (
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => save('draft')}
                            >
                                Enregistrer le brouillon
                            </Button>
                        )}
                        <Button type="button" onClick={() => setExit(false)}>
                            Continuer la saisie
                        </Button>
                    </div>
                </DialogContent>
            </Dialog>
        </div>
    );
}
