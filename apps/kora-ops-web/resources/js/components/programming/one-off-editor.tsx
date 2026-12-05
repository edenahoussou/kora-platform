import { Head, router } from '@inertiajs/react';
import {
    ArrowLeft,
    ArrowRight,
    BusFront,
    Check,
    ClipboardCheck,
    FilePlus2,
    FlaskConical,
    Info,
    Route,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import {
    ProgrammingButton as Button,
    Surface,
} from '@/components/programming/shared';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { cn } from '@/lib/utils';
import {
    busConflict,
    demoBuses,
    fareSegments,
    hasDuration,
    normalizedPlace,
    routeFor,
    saleState,
    scheduledMinute,
} from './one-off-demo';
import type { DemoDeparture, StopCatalog } from './one-off-demo';
import { AssignmentStep, ReviewStep, RouteStep } from './one-off-steps';
import { OneOffTripPreview } from './one-off-trip-preview';
import type { Option } from './types';

const steps = [
    {
        title: 'Trajet et horaire',
        icon: Route,
        subtitle: 'Points desservis et heure de départ',
    },
    {
        title: 'Bus et équipage',
        icon: BusFront,
        subtitle: 'Disponibilités sur le créneau',
    },
    {
        title: 'Vérification',
        icon: ClipboardCheck,
        subtitle: 'Récapitulatif et mise en vente',
    },
];
export function OneOffEditor({
    initial,
    catalog,
    prefill,
    entries,
    demoDate,
    workspaceTimezone,
    timezones,
    demoNow,
    tariffOnly,
    onClose,
    onSave,
}: {
    initial: DemoDeparture;
    catalog: StopCatalog;
    prefill: { origin: string; destination: string } | null;
    entries: DemoDeparture[];
    demoDate: string;
    workspaceTimezone: string;
    timezones: Option[];
    demoNow: number;
    tariffOnly: boolean;
    onClose: () => void;
    onSave: (entry: DemoDeparture) => void;
}) {
    const catalogLabels = new Set(
        catalog.options.map((option) => option.label),
    );
    const initialRouteValid = [
        initial.origin,
        ...initial.stops,
        initial.destination,
    ].every((label) => catalogLabels.has(label));
    const initialTimezoneValid = timezones.some(
        ({ uuid }) => uuid === initial.timezone,
    );
    const [departure, setDeparture] = useState(() => ({
        ...initial,
        timezone: initialTimezoneValid || tariffOnly ? initial.timezone : '',
    }));
    const [step, setStep] = useState(
        tariffOnly
            ? 2
            : !initialRouteValid || !initial.time || !initialTimezoneValid
              ? 0
              : initial.bus
                ? 2
                : 1,
    );
    const StepIcon = tariffOnly ? ClipboardCheck : steps[step].icon;
    const [exit, setExit] = useState(false);
    const [error, setError] = useState('');
    const heading = useRef<HTMLHeadingElement>(null);
    const bypass = useRef(false);
    const dirty = JSON.stringify(departure) !== JSON.stringify(initial);
    const route = routeFor(
        departure.origin,
        departure.destination,
        catalog.routes,
    );
    const points = [
        departure.origin,
        ...departure.stops,
        departure.destination,
    ];
    const normalized = points.map(normalizedPlace);
    const endpoints =
        catalogLabels.has(departure.origin) &&
        catalogLabels.has(departure.destination) &&
        normalized[0] !== normalized.at(-1);
    const stopsValid =
        points.every((point) => catalogLabels.has(point)) &&
        new Set(normalized).size === normalized.length;
    const timed =
        /^\d{4}-\d{2}-\d{2}$/.test(departure.date) &&
        /^([01]\d|2[0-3]):[0-5]\d$/.test(departure.time) &&
        timezones.some(({ uuid }) => uuid === departure.timezone);
    const invalidStoredStops = points.some(
        (point) => Boolean(point) && !catalogLabels.has(point),
    );
    const selectedPoints = normalized.filter(Boolean);
    const canDraft =
        endpoints &&
        timed &&
        !invalidStoredStops &&
        new Set(selectedPoints).size === selectedPoints.length;
    const suggestedDuration =
        route &&
        departure.stops.every((stop) =>
            route.points.slice(1, -1).includes(stop),
        )
            ? route.duration
            : null;
    const effective = {
        ...departure,
        origin: departure.origin.trim(),
        destination: departure.destination.trim(),
        stops: departure.stops.map((point) => point.trim()).filter(Boolean),
        duration: departure.duration || String(suggestedDuration ?? ''),
    };
    const departureMinute = scheduledMinute(effective);
    const duplicate = entries.find(
        (entry) =>
            entry.id !== departure.id &&
            entry.state === 'published' &&
            scheduledMinute(entry) === departureMinute &&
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
    const checkSale = saleState(
        { ...effective, heldForFare: false },
        demoNow,
        catalog.routes,
    );
    const segments = fareSegments(effective, catalog.routes);
    const pricedSegments = segments.filter((segment) => segment.price !== null);
    const validPrices = segments.every(
        ({ entered }) => !entered || /^[1-9][0-9]{0,8}$/.test(entered),
    );

    useEffect(() => {
        heading.current?.focus({ preventScroll: true });
        heading.current?.scrollIntoView({ block: 'nearest' });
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

        if (!tariffOnly && (!canDraft || !stopsValid)) {
            setError(
                'Sélectionnez des points distincts dans le catalogue et retirez les arrêts vides ou répétés.',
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
            <header className="grid gap-4">
                <nav
                    aria-label="Fil d’Ariane"
                    className="flex items-center gap-2 text-xs font-semibold text-muted-foreground"
                >
                    <span className="hidden sm:inline">
                        KORA OPS / Exploitation /
                    </span>
                    <button
                        type="button"
                        onClick={() => (dirty ? setExit(true) : onClose())}
                        className="inline-flex items-center gap-1.5 rounded-sm hover:text-foreground focus-visible:ring-2 focus-visible:ring-gold"
                    >
                        <ArrowLeft size={14} strokeWidth={1.65} /> Programmation
                    </button>
                </nav>
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="flex min-w-0 items-center gap-3.5">
                        <span className="grid size-12 shrink-0 place-items-center rounded-2xl bg-gold/15 text-kora dark:text-gold">
                            <FilePlus2 size={23} strokeWidth={1.5} />
                        </span>
                        <div>
                            <h1 className="text-[clamp(1.55rem,3vw,2.35rem)] leading-tight font-extrabold tracking-tight">
                                {tariffOnly
                                    ? 'Compléter le tarif'
                                    : 'Créer un départ ponctuel'}
                            </h1>
                            <p className="mt-1 text-sm text-muted-foreground">
                                {tariffOnly
                                    ? 'Définissez le prix des trajets encore sans tarif.'
                                    : 'Ajoutez un voyage unique au planning depuis les points d’arrêt du réseau.'}
                            </p>
                        </div>
                    </div>
                    <span className="inline-flex items-center gap-1.5 rounded-lg border border-digital/20 bg-digital/8 px-2.5 py-1.5 text-xs font-semibold text-foreground">
                        <FlaskConical size={14} strokeWidth={1.5} /> Mode
                        démonstration
                    </span>
                </div>
            </header>
            {!tariffOnly && (
                <nav
                    aria-label="Étapes de création"
                    className="rounded-2xl border border-border bg-card p-2"
                >
                    <ol className="grid grid-cols-3 gap-1.5 sm:gap-2">
                        {steps.map(({ title, subtitle, icon: Icon }, index) => (
                            <li key={title} className="min-w-0">
                                <button
                                    type="button"
                                    aria-current={
                                        index === step ? 'step' : undefined
                                    }
                                    disabled={index > step}
                                    onClick={() => go(index)}
                                    className={cn(
                                        'flex h-full w-full items-center justify-center gap-2 rounded-xl px-1.5 py-2.5 text-left outline-none focus-visible:ring-2 focus-visible:ring-gold sm:justify-start sm:gap-3 sm:px-3',
                                        index === step
                                            ? 'bg-gold/12 ring-1 ring-gold/35'
                                            : 'text-muted-foreground enabled:hover:bg-muted/70',
                                    )}
                                >
                                    <span
                                        className={cn(
                                            'grid size-8 shrink-0 place-items-center rounded-lg sm:size-9',
                                            index === step
                                                ? 'bg-gold text-kora'
                                                : index < step
                                                  ? 'bg-emerald-500/12 text-emerald-700 dark:text-emerald-400'
                                                  : 'bg-muted',
                                        )}
                                    >
                                        {index < step ? (
                                            <Check size={17} strokeWidth={2} />
                                        ) : (
                                            <Icon
                                                size={17}
                                                strokeWidth={1.65}
                                            />
                                        )}
                                    </span>
                                    <span className="min-w-0">
                                        <span className="block text-[0.7rem] leading-tight font-bold text-foreground sm:text-sm">
                                            {title}
                                        </span>
                                        <span className="mt-0.5 hidden text-xs text-muted-foreground sm:block">
                                            {subtitle}
                                        </span>
                                    </span>
                                </button>
                            </li>
                        ))}
                    </ol>
                </nav>
            )}
            <div
                className={cn(
                    'grid items-start gap-5',
                    step < 2 &&
                        'lg:grid-cols-[minmax(0,1fr)_clamp(16rem,29%,22rem)]',
                )}
            >
                <Surface className="min-w-0 p-4 sm:p-6">
                    <div className="mb-5 flex items-center gap-3 border-b border-border pb-4">
                        <span className="grid size-10 shrink-0 place-items-center rounded-xl bg-digital/10 text-kora dark:text-gold">
                            <StepIcon size={19} strokeWidth={1.65} />
                        </span>
                        <div>
                            {!tariffOnly && (
                                <p className="text-[0.6875rem] font-bold tracking-wider text-muted-foreground uppercase">
                                    Étape {step + 1} sur {steps.length}
                                </p>
                            )}
                            <h2
                                ref={heading}
                                tabIndex={-1}
                                className="text-lg font-extrabold tracking-tight outline-none"
                            >
                                {tariffOnly
                                    ? 'Tarifs du départ'
                                    : steps[step].title}
                            </h2>
                        </div>
                    </div>
                    {invalidStoredStops && !tariffOnly && (
                        <p className="mb-4 flex gap-2 rounded-xl bg-gold/10 p-3 text-sm">
                            <Info size={17} className="mt-0.5 shrink-0" />{' '}
                            Certains points du brouillon ne figurent plus dans
                            le catalogue disponible. Sélectionnez un point actif
                            pour poursuivre.
                        </p>
                    )}
                    <form
                        onSubmit={advance}
                        key={step}
                        className="grid gap-5 motion-safe:animate-in motion-safe:duration-200 motion-safe:[animation-timing-function:cubic-bezier(0.22,1,0.36,1)] motion-safe:fade-in motion-safe:slide-in-from-bottom-1"
                    >
                        {step === 0 && (
                            <RouteStep
                                departure={departure}
                                prefill={prefill}
                                route={route}
                                options={catalog.options}
                                duplicate={duplicate}
                                demoDate={demoDate}
                                workspaceTimezone={workspaceTimezone}
                                timezones={timezones}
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
                    <OneOffTripPreview
                        departure={effective}
                        step={step}
                        canDraft={canDraft}
                    />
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
