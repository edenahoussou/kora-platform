import {
    ArrowDown,
    ArrowUp,
    Banknote,
    Bus,
    CalendarDays,
    Check,
    ChevronDown,
    Flag,
    Globe2,
    Route,
    Ticket,
    UsersRound,
    Clock3,
    MapPin,
    Plus,
    Trash2,
    UserRound,
    Wrench,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { CSSProperties, ReactNode } from 'react';
import {
    ProgrammingButton as Button,
    ProgrammingInput as Input,
    dateLabel,
    crewFields,
    Field,
    SelectField,
} from '@/components/programming/shared';
import { cn } from '@/lib/utils';
import {
    arrivalLabel,
    clockLabel,
    demoTime,
    minutes,
    crewAssignments,
} from './one-off-demo';
import type {
    DemoDeparture,
    StopOption,
    routeFor,
    fareSegments,
} from './one-off-demo';

import { OneOffSearchPicker, OneOffStopPicker } from './one-off-stop-picker';
import { formatTimezoneCountry } from './timezone-utils';
import type { Option, References } from './types';

type Endpoints = { origin: string; destination: string };
type Update = (patch: Partial<DemoDeparture>) => void;
type BusOption = { code: string; seats: number; conflict?: DemoDeparture };

const money = new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 0 });

function StepSection({
    title,
    icon: Icon,
    description,
    action,
    children,
    order,
}: {
    title: string;
    icon: LucideIcon;
    description?: string;
    action?: ReactNode;
    children: ReactNode;
    order?: number;
}) {
    return (
        <section
            className={cn(
                'grid min-w-0 gap-4 rounded-xl border border-digital/15 bg-digital/5 p-3 sm:p-4 dark:bg-card',
                order !== undefined && 'one-off-reveal',
            )}
            style={
                order === undefined
                    ? undefined
                    : ({
                          '--one-off-delay': `${45 * order}ms`,
                      } as CSSProperties)
            }
        >
            <div className="flex flex-wrap items-center justify-between gap-2.5">
                <div className="flex min-w-0 items-center gap-2.5">
                    <span className="grid size-8 shrink-0 place-items-center rounded-lg bg-gold/15 text-kora dark:text-gold">
                        <Icon size={17} strokeWidth={1.8} aria-hidden="true" />
                    </span>
                    <div>
                        <h3 className="text-sm font-extrabold">{title}</h3>
                        {description && (
                            <p className="mt-0.5 text-xs text-muted-foreground">
                                {description}
                            </p>
                        )}
                    </div>
                </div>
                {action}
            </div>
            {children}
        </section>
    );
}

export function RouteStep({
    departure,
    prefill,
    route,
    options,
    duplicate,
    demoDate,
    workspaceTimezone,
    timezones,
    update,
}: {
    departure: DemoDeparture;
    prefill: Endpoints | null;
    route: ReturnType<typeof routeFor>;
    options: StopOption[];
    duplicate: DemoDeparture | undefined;
    demoDate: string;
    workspaceTimezone: string;
    timezones: Option[];
    update: Update;
}) {
    function availableStops(excluded: string[]) {
        return options.filter(({ label }) => !excluded.includes(label));
    }

    function changeStop(index: number, stop: string) {
        update({
            duration: '',
            stops: departure.stops.map((point, i) =>
                i === index ? stop : point,
            ),
        });
    }

    function moveStop(index: number, direction: number) {
        const stops = [...departure.stops];
        [stops[index], stops[index + direction]] = [
            stops[index + direction],
            stops[index],
        ];
        update({ stops, duration: '' });
    }

    return (
        <>
            <StepSection
                title="Desserte"
                icon={Route}
                description="Recherchez un point d’arrêt par son nom ou par le code d’une ligne qui le dessert."
            >
                <div className="grid gap-4 sm:grid-cols-2">
                    <Field label="Point de départ" icon={MapPin} required>
                        {(id) => (
                            <OneOffStopPicker
                                id={id}
                                value={departure.origin}
                                options={availableStops([
                                    departure.destination,
                                    ...departure.stops,
                                ])}
                                onSelect={(origin) =>
                                    update({ origin, duration: '' })
                                }
                            />
                        )}
                    </Field>
                    <Field label="Point d’arrivée" icon={Flag} required>
                        {(id) => (
                            <OneOffStopPicker
                                id={id}
                                value={departure.destination}
                                options={availableStops([
                                    departure.origin,
                                    ...departure.stops,
                                ])}
                                onSelect={(destination) =>
                                    update({ destination, duration: '' })
                                }
                            />
                        )}
                    </Field>
                </div>
                {!options.length && (
                    <p
                        role="status"
                        className="rounded-xl bg-gold/10 p-3 text-sm"
                    >
                        Aucun arrêt actif n’est disponible dans les références
                        de Programmation.
                    </p>
                )}
                {prefill && !departure.origin && !departure.destination && (
                    <Button
                        type="button"
                        variant="outline"
                        className="w-fit text-left whitespace-normal"
                        onClick={() => update({ ...prefill, duration: '' })}
                    >
                        <Route strokeWidth={1.5} /> Reprendre {prefill.origin} →{' '}
                        {prefill.destination}
                    </Button>
                )}
                <div className="grid gap-3 rounded-xl border border-dashed border-border bg-muted/20 p-3.5 sm:p-4">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div className="flex min-w-0 items-start gap-2.5">
                            <span className="grid size-8 shrink-0 place-items-center rounded-lg bg-digital/10 text-kora dark:text-gold">
                                <MapPin size={16} strokeWidth={1.65} />
                            </span>
                            <div>
                                <p className="text-sm font-bold">
                                    {departure.stops.length
                                        ? 'Arrêts intermédiaires'
                                        : 'Trajet direct'}
                                </p>
                                <p className="mt-0.5 text-xs text-muted-foreground">
                                    {departure.stops.length
                                        ? 'Organisez les arrêts dans leur ordre de passage.'
                                        : 'Ajoutez des arrêts uniquement si le bus doit y prendre ou déposer des voyageurs.'}
                                </p>
                            </div>
                        </div>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            disabled={
                                availableStops([
                                    departure.origin,
                                    departure.destination,
                                    ...departure.stops,
                                ]).length === 0 || departure.stops.includes('')
                            }
                            onClick={() =>
                                update({
                                    stops: [...departure.stops, ''],
                                    duration: '',
                                })
                            }
                        >
                            <Plus strokeWidth={1.5} /> Ajouter un arrêt
                        </Button>
                    </div>
                    {route && route.points.length > 2 && (
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            className="w-fit"
                            onClick={() =>
                                update({
                                    stops: route.points.slice(1, -1),
                                    duration: '',
                                })
                            }
                        >
                            <Route strokeWidth={1.5} /> Reprendre les arrêts ·{' '}
                            {route.code}
                        </Button>
                    )}
                    {departure.stops.map((stop, index) => (
                        <div
                            key={index}
                            className="grid gap-2 sm:grid-cols-[1fr_auto] sm:items-end"
                        >
                            <Field
                                label={`Arrêt ${index + 1}`}
                                icon={MapPin}
                                required
                            >
                                {(id) => (
                                    <OneOffStopPicker
                                        id={id}
                                        value={stop}
                                        options={availableStops([
                                            departure.origin,
                                            departure.destination,
                                            ...departure.stops.filter(
                                                (_, i) => index !== i,
                                            ),
                                        ])}
                                        onSelect={(point) =>
                                            changeStop(index, point)
                                        }
                                    />
                                )}
                            </Field>
                            <div className="flex gap-1.5 sm:pb-1">
                                <Button
                                    type="button"
                                    size="icon"
                                    variant="outline"
                                    disabled={index === 0}
                                    aria-label={`Monter l’arrêt ${index + 1}`}
                                    onClick={() => moveStop(index, -1)}
                                >
                                    <ArrowUp />
                                </Button>
                                <Button
                                    type="button"
                                    size="icon"
                                    variant="outline"
                                    disabled={
                                        index === departure.stops.length - 1
                                    }
                                    aria-label={`Descendre l’arrêt ${index + 1}`}
                                    onClick={() => moveStop(index, 1)}
                                >
                                    <ArrowDown />
                                </Button>
                                <Button
                                    type="button"
                                    size="icon"
                                    variant="outline"
                                    aria-label={`Retirer l’arrêt ${index + 1}`}
                                    onClick={() =>
                                        update({
                                            stops: departure.stops.filter(
                                                (_, i) => i !== index,
                                            ),
                                            duration: '',
                                        })
                                    }
                                >
                                    <Trash2 />
                                </Button>
                            </div>
                        </div>
                    ))}
                </div>
            </StepSection>
            <StepSection
                title="Créneau du départ"
                icon={CalendarDays}
                description="Les disponibilités du bus seront calculées sur ce créneau."
            >
                <div className="grid gap-4 sm:grid-cols-2 md:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_minmax(0,1.45fr)]">
                    <Field label="Date du départ" icon={CalendarDays} required>
                        {(id) => (
                            <Input
                                id={id}
                                type="date"
                                required
                                value={departure.date}
                                onChange={(e) =>
                                    update({
                                        date: e.target.value,
                                    })
                                }
                            />
                        )}
                    </Field>
                    <Field label="Heure de départ" icon={Clock3} required>
                        {(id) => (
                            <Input
                                id={id}
                                type="time"
                                required
                                value={departure.time}
                                onChange={(e) =>
                                    update({
                                        time: e.target.value,
                                    })
                                }
                            />
                        )}
                    </Field>
                    <SelectField
                        label="Fuseau horaire"
                        icon={Globe2}
                        required
                        empty="Choisir un fuseau du corridor KORA"
                        value={departure.timezone}
                        options={timezones}
                        onChange={(timezone) => update({ timezone })}
                    />
                </div>
                <p className="text-xs text-muted-foreground">
                    Saisissez l’heure locale du point de départ. Horloge de
                    démonstration à {clockLabel(minutes(demoTime))} le{' '}
                    {dateLabel(demoDate)} (
                    {formatTimezoneCountry(workspaceTimezone)}).
                </p>
                {duplicate && (
                    <p
                        role="status"
                        className="rounded-lg bg-gold/10 p-3 text-sm"
                    >
                        Un départ est déjà prévu à cette heure avec le bus{' '}
                        {duplicate.bus}. Vous pouvez ajouter un renfort avec un
                        autre bus.
                    </p>
                )}
            </StepSection>
        </>
    );
}

export function AssignmentStep({
    departure,
    suggestedDuration,
    validBuses,
    buses,
    available,
    chosen,
    people,
    update,
}: {
    departure: DemoDeparture;
    suggestedDuration: number | null;
    validBuses: boolean;
    buses: BusOption[];
    available: BusOption[];
    chosen: BusOption | undefined;
    people: References['people'];
    update: Update;
}) {
    const assignments = crewAssignments(departure.crew, people);
    const assigned = assignments.filter(({ person }) => person).length;
    const unavailable = buses.filter((bus) => bus.conflict || !bus.seats);

    return (
        <>
            <StepSection
                title="Bus et créneau"
                icon={Bus}
                description="Ajustez la durée estimée pour vérifier les disponibilités."
            >
                <div className="max-w-64">
                    <Field
                        label="Durée estimée (minutes)"
                        icon={Clock3}
                        required
                    >
                        <Input
                            required
                            type="number"
                            min={1}
                            max={4320}
                            step={1}
                            value={
                                departure.duration || suggestedDuration || ''
                            }
                            onChange={(e) =>
                                update({ duration: e.target.value })
                            }
                        />
                    </Field>
                </div>
                <fieldset className="grid gap-2.5">
                    <legend className="mb-2 flex items-center gap-1.5 text-xs font-bold">
                        Bus disponible{' '}
                        <span className="text-destructive" aria-hidden="true">
                            *
                        </span>
                    </legend>
                    {!validBuses && (
                        <p className="text-xs text-muted-foreground">
                            Renseignez la durée pour vérifier le créneau du bus.
                        </p>
                    )}
                    {validBuses && !available.length && (
                        <p
                            role="status"
                            className="rounded-lg border border-gold/25 bg-gold/10 p-3 text-sm"
                        >
                            Aucun bus disponible. Modifiez l’horaire ou
                            enregistrez le brouillon.
                        </p>
                    )}
                    {validBuses &&
                        available.map((bus) => {
                            const selected = departure.bus === bus.code;

                            return (
                                <label
                                    key={bus.code}
                                    className={cn(
                                        'one-off-bus group flex min-w-0 cursor-pointer flex-wrap items-center gap-2.5 rounded-xl border bg-card px-3 py-2.5 focus-within:ring-2 focus-within:ring-gold',
                                        selected
                                            ? 'border-gold bg-gold/12'
                                            : 'border-border hover:border-gold/60',
                                    )}
                                >
                                    <input
                                        type="radio"
                                        name="one-off-bus"
                                        required
                                        checked={selected}
                                        onChange={() =>
                                            update({ bus: bus.code })
                                        }
                                        className="accent-gold"
                                    />
                                    <span className="grid size-9 shrink-0 place-items-center rounded-lg bg-digital/10 text-kora dark:text-gold">
                                        <Bus
                                            size={18}
                                            className="one-off-bus-icon"
                                            aria-hidden="true"
                                        />
                                    </span>
                                    <span className="grid gap-0.5">
                                        <strong className="text-sm">
                                            {bus.code}
                                        </strong>
                                        <span className="text-xs text-muted-foreground">
                                            {bus.seats} places vendables
                                        </span>
                                    </span>
                                    {selected && (
                                        <span className="one-off-pop ml-auto inline-flex items-center gap-1 text-xs font-semibold text-kora dark:text-gold">
                                            <Check size={15} /> Sélectionné
                                        </span>
                                    )}
                                </label>
                            );
                        })}
                    {validBuses && unavailable.length > 0 && (
                        <details className="group rounded-xl border border-border bg-card text-xs">
                            <summary className="flex cursor-pointer list-none items-center justify-between gap-2 p-3 font-semibold">
                                Bus indisponibles · {unavailable.length}
                                <ChevronDown
                                    size={14}
                                    className="group-open:rotate-180 motion-safe:transition-transform"
                                />
                            </summary>
                            <ul className="one-off-pop grid gap-2 border-t border-border p-3 text-muted-foreground">
                                {unavailable.map((bus) => (
                                    <li key={bus.code}>
                                        <strong className="text-foreground">
                                            {bus.code}
                                        </strong>{' '}
                                        ·{' '}
                                        {bus.conflict
                                            ? `Affecté le ${dateLabel(bus.conflict.date)} de ${clockLabel(minutes(bus.conflict.time))} à ${arrivalLabel(bus.conflict)} · ${formatTimezoneCountry(bus.conflict.timezone)}`
                                            : 'Aucune place vendable'}
                                    </li>
                                ))}
                            </ul>
                        </details>
                    )}
                    {validBuses && departure.bus && !chosen && (
                        <p
                            role="status"
                            className="text-xs font-semibold text-destructive"
                        >
                            Le bus {departure.bus} est indisponible sur ce
                            créneau. Sélectionnez un autre bus.
                        </p>
                    )}
                </fieldset>
            </StepSection>
            <StepSection
                title="Équipage"
                icon={UsersRound}
                description="Recherchez une personne par nom ou prénom. Les quatre postes sont facultatifs."
                action={
                    <span className="rounded-md bg-gold/15 px-2 py-1 text-xs font-bold text-kora dark:text-gold">
                        {assigned} sur {crewFields.length} affectés
                    </span>
                }
            >
                <div className="grid min-w-0 gap-3 sm:grid-cols-2">
                    {crewFields.map(({ key, label, role }, index) => {
                        const uuid = departure.crew[key] ?? '';
                        const assignment = assignments[index];
                        const Icon = role === 'mechanic' ? Wrench : UserRound;
                        const otherUuids = crewFields
                            .filter((other) => other.key !== key)
                            .map((other) => departure.crew[other.key]);
                        const options = people
                            .filter((person) => person.roles.includes(role))
                            .map((person) => ({
                                value: person.uuid,
                                label: person.label,
                                disabled: otherUuids.includes(person.uuid),
                                detail: otherUuids.includes(person.uuid)
                                    ? 'Déjà affecté à un autre poste'
                                    : undefined,
                            }));

                        return (
                            <div
                                key={key}
                                className={cn(
                                    'grid min-w-0 gap-2 rounded-xl border bg-card p-3',
                                    assignment.person
                                        ? 'border-gold/55'
                                        : 'border-border',
                                )}
                            >
                                <Field label={label} icon={Icon}>
                                    {(id) => (
                                        <OneOffSearchPicker
                                            id={id}
                                            value={uuid}
                                            options={options}
                                            placeholder="Rechercher une personne"
                                            listLabel={label}
                                            icon={Icon}
                                            onSelect={(value) =>
                                                update({
                                                    crew: {
                                                        ...departure.crew,
                                                        [key]: value || null,
                                                    },
                                                })
                                            }
                                        />
                                    )}
                                </Field>
                                {assignment.person && (
                                    <span
                                        key={uuid}
                                        className="one-off-pop inline-flex items-center gap-1 text-xs font-semibold text-emerald-700 dark:text-emerald-400"
                                    >
                                        <Check size={14} /> Affecté
                                    </span>
                                )}
                                {assignment.invalid && (
                                    <p
                                        role="status"
                                        className="text-xs text-destructive"
                                    >
                                        Cette personne n’est plus admissible.
                                        Effacez l’affectation ou choisissez une
                                        autre personne.
                                    </p>
                                )}
                            </div>
                        );
                    })}
                </div>
            </StepSection>
        </>
    );
}

export function ReviewStep({
    departure,
    chosen,
    tariffOnly,
    segments,
    people,
    update,
    go,
}: {
    departure: DemoDeparture;
    chosen: BusOption | undefined;
    tariffOnly: boolean;
    segments: ReturnType<typeof fareSegments>;
    people: References['people'];
    update: Update;
    go: (step: number) => void;
}) {
    const crew = crewAssignments(departure.crew, people);
    function updatePrice(key: string, value?: string) {
        const prices = { ...departure.prices };

        if (value === undefined) {
            delete prices[key];
        } else {
            prices[key] = value;
        }

        update({ prices });
    }

    return (
        <>
            <StepSection
                order={0}
                title="Prix de vente"
                icon={Ticket}
                description="Saisissez ou modifiez le prix de chaque trajet pour ce départ. Un champ vide laisse le trajet concerné hors vente."
            >
                <div className="grid min-w-0 gap-3 sm:grid-cols-2">
                    {segments.map(
                        ({
                            key,
                            origin,
                            destination,
                            entered,
                            suggestedPrice,
                        }) => (
                            <div
                                key={key}
                                className="grid min-w-0 content-start gap-2 rounded-xl border border-border bg-card p-3"
                            >
                                <Field
                                    label={`Prix de vente ${origin} → ${destination} (FCFA)`}
                                    icon={Banknote}
                                    hint={
                                        suggestedPrice === null
                                            ? undefined
                                            : `Prix proposé · ${money.format(suggestedPrice)} FCFA`
                                    }
                                >
                                    <Input
                                        type="number"
                                        min={1}
                                        max={999999999}
                                        step={1}
                                        value={entered ?? suggestedPrice ?? ''}
                                        placeholder="Saisir un montant"
                                        onChange={(event) =>
                                            updatePrice(key, event.target.value)
                                        }
                                    />
                                </Field>
                                {suggestedPrice !== null &&
                                    entered !== undefined &&
                                    entered !== String(suggestedPrice) && (
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="sm"
                                            className="w-fit"
                                            onClick={() => updatePrice(key)}
                                        >
                                            Rétablir le prix proposé
                                        </Button>
                                    )}
                            </div>
                        ),
                    )}
                </div>
            </StepSection>
            <StepSection
                order={1}
                title="Trajet et horaire"
                icon={Route}
                action={
                    !tariffOnly && (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => go(0)}
                        >
                            Modifier le trajet
                        </Button>
                    )
                }
            >
                <p className="text-base font-extrabold break-words">
                    {departure.origin} → {departure.destination}
                </p>
                <dl className="grid gap-2 text-xs sm:grid-cols-2">
                    <div>
                        <dt className="text-muted-foreground">Desserte</dt>
                        <dd className="mt-1 font-semibold break-words">
                            {departure.stops.join(' → ') || 'Direct'}
                        </dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground">
                            Départ et arrivée estimée
                        </dt>
                        <dd className="mt-1 font-semibold">
                            {dateLabel(departure.date)} ·{' '}
                            {clockLabel(minutes(departure.time))} →{' '}
                            {arrivalLabel(departure)}
                        </dd>
                        <dd className="text-muted-foreground">
                            {formatTimezoneCountry(departure.timezone)}
                        </dd>
                    </div>
                </dl>
            </StepSection>
            <StepSection
                order={2}
                title="Bus et équipage"
                icon={Bus}
                action={
                    !tariffOnly && (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => go(1)}
                        >
                            Modifier les affectations
                        </Button>
                    )
                }
            >
                <p className="text-sm font-extrabold">
                    Bus {departure.bus}
                    {chosen && ` · ${chosen.seats} places vendables`}
                </p>
                <dl className="grid gap-2 sm:grid-cols-2">
                    {crew.map(({ key, label, person, invalid }) => (
                        <div
                            key={key}
                            className="rounded-lg border border-border bg-card p-2.5"
                        >
                            <dt className="text-xs text-muted-foreground">
                                {label}
                            </dt>
                            <dd className="mt-0.5 flex items-start gap-1.5 text-xs font-semibold break-words">
                                {person && (
                                    <Check
                                        size={14}
                                        className="shrink-0 text-emerald-600 dark:text-emerald-400"
                                        aria-hidden="true"
                                    />
                                )}
                                <span className="min-w-0">
                                    {person?.label ??
                                        (invalid
                                            ? 'Affectation à corriger'
                                            : 'À affecter')}
                                </span>
                            </dd>
                        </div>
                    ))}
                </dl>
            </StepSection>
        </>
    );
}
