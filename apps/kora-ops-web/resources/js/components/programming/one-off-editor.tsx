import { Head, router } from '@inertiajs/react';
import { ArrowLeft, ArrowRight, Info } from 'lucide-react';
import { useEffect, useId, useRef, useState } from 'react';
import {
    EditorActions,
    EditorHelp,
    EditorStepHeading,
    EditorSteps,
} from '@/components/programming/editor-sections';
import {
    ProgrammingButton as Button,
    PrimaryButton,
    Surface,
} from '@/components/programming/shared';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    busConflict,
    crewAssignments,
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
import { OneOffSaleSummary, OneOffTripPreview } from './one-off-trip-preview';
import type { Option, References } from './types';

const steps = ['Trajet et horaire', 'Bus et équipage', 'Vérification'];
const stepDescriptions = [
    'Sélectionnez les arrêts desservis et renseignez l’heure de départ.',
    'Affectez un bus disponible et choisissez les membres d’équipage.',
    'Vérifiez le récapitulatif et l’état de la vente avant de publier.',
];

export function OneOffEditor({
    initial,
    catalog,
    people,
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
    people: References['people'];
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
    const [direction, setDirection] = useState<'forward' | 'back'>('forward');
    const formId = useId();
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
    const crew = crewAssignments(effective.crew, people);
    const assigned = crew.filter(({ person }) => person).length;
    const crewIds = Object.values(effective.crew).filter(Boolean);
    const invalidCrew =
        crew.some(({ invalid }) => invalid) ||
        new Set(crewIds).size !== crewIds.length;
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
        setDirection(next < step ? 'back' : 'forward');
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
                        .filter(({ entered }) => entered !== undefined)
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

        if (!tariffOnly && invalidCrew) {
            setError(
                'Vérifiez les affectations de l’équipage avant de poursuivre.',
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
        <div data-one-off-editor className="grid w-full gap-6 pb-24">
            <Head
                title={
                    tariffOnly
                        ? 'Compléter le tarif'
                        : 'Créer un départ ponctuel'
                }
            />
            <header className="grid gap-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <Button
                        type="button"
                        variant="outline"
                        className="gap-2 px-3.5"
                        onClick={() => (dirty ? setExit(true) : onClose())}
                    >
                        <ArrowLeft size={15} strokeWidth={2} /> Retour à la
                        programmation
                    </Button>
                    <span className="text-xs font-semibold text-muted-foreground">
                        Exploitation / Programmation / Départ ponctuel
                    </span>
                </div>
                <div>
                    <h1 className="text-[clamp(1.8rem,3vw,2.4rem)] font-extrabold tracking-[-0.04em] text-foreground">
                        {tariffOnly
                            ? 'Compléter le tarif'
                            : 'Créer un départ ponctuel'}
                    </h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        {tariffOnly
                            ? 'Définissez le prix des trajets encore sans tarif.'
                            : 'Programmez un départ exceptionnel sur les arrêts du réseau.'}
                    </p>
                </div>
                {!tariffOnly && (
                    <EditorHelp
                        title="Comment fonctionne un départ ponctuel ?"
                        progress={`Étape ${step + 1} / ${steps.length}`}
                    >
                        Choisissez une date et des arrêts pour un seul départ.
                        Enregistrez un brouillon si le bus reste à confirmer, ou
                        publiez depuis l’étape de vérification. Les affectations
                        et la publication sont simulées.
                    </EditorHelp>
                )}
            </header>
            {!tariffOnly && (
                <EditorSteps
                    steps={steps}
                    descriptions={stepDescriptions}
                    step={step}
                    onStep={go}
                    lastEnabled={step}
                    animated
                    className="sm:grid-cols-3"
                />
            )}
            <div className="grid items-start gap-6 xl:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
                <Surface className="grid min-w-0 gap-6 border-digital/15 bg-mist">
                    <EditorStepHeading
                        title={tariffOnly ? 'Tarifs du départ' : steps[step]}
                        description={
                            tariffOnly ? undefined : stepDescriptions[step]
                        }
                        progress={
                            tariffOnly
                                ? undefined
                                : `Étape ${step + 1} sur ${steps.length}`
                        }
                        headingRef={heading}
                        badge={tariffOnly ? undefined : 'Démonstration'}
                    />
                    {invalidStoredStops && !tariffOnly && (
                        <p className="mb-4 flex gap-2 rounded-xl bg-gold/10 p-3 text-sm">
                            <Info size={17} className="mt-0.5 shrink-0" />{' '}
                            Certains points du brouillon ne figurent plus dans
                            le catalogue disponible. Sélectionnez un point actif
                            pour poursuivre.
                        </p>
                    )}
                    <form
                        id={formId}
                        onSubmit={advance}
                        key={step}
                        data-direction={direction}
                        className="one-off-step-enter grid gap-4"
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
                                people={people}
                                update={update}
                            />
                        )}
                        {step === 2 && (
                            <ReviewStep
                                departure={effective}
                                chosen={chosen}
                                tariffOnly={tariffOnly}
                                segments={segments}
                                people={people}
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
                    </form>
                </Surface>
                <OneOffTripPreview
                    departure={effective}
                    busSeats={chosen?.seats}
                    assigned={
                        step >= 1 || assigned > 0 || departure.bus
                            ? assigned
                            : undefined
                    }
                    sale={
                        step === 2 ? (
                            <OneOffSaleSummary
                                departure={effective}
                                state={checkSale}
                                pricedCount={pricedSegments.length}
                                segmentsCount={segments.length}
                                tariffOnly={tariffOnly}
                            />
                        ) : undefined
                    }
                />
            </div>
            <EditorActions
                status={dirty ? 'Modifications en cours' : 'Mode démonstration'}
            >
                {step > 0 && !tariffOnly && (
                    <Button
                        type="button"
                        variant="ghost"
                        onClick={() => go(step - 1)}
                        className="gap-1.5"
                    >
                        <ArrowLeft size={15} /> Retour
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
                <PrimaryButton
                    type="submit"
                    form={formId}
                    className="gap-1.5"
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
                    {step < 2 && <ArrowRight size={15} />}
                </PrimaryButton>
            </EditorActions>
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
