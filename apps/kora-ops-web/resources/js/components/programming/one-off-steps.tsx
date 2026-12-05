import {
    ArrowDown,
    ArrowUp,
    Banknote,
    Bus,
    CalendarDays,
    CircleHelp,
    ClipboardCheck,
    Flag,
    Globe2,
    Info,
    Route,
    Ticket,
    UsersRound,
    Clock3,
    MapPin,
    Plus,
    Trash2,
    UserRound,
} from 'lucide-react';
import { useId } from 'react';
import type { ReactNode } from 'react';
import {
    ProgrammingButton as Button,
    ProgrammingInput as Input,
    dateLabel,
} from '@/components/programming/shared';
import { cn } from '@/lib/utils';
import {
    arrivalLabel,
    clockLabel,
    demoTime,
    minutes,
    saleClosesLabel,
} from './one-off-demo';
import type {
    DemoDeparture,
    StopOption,
    routeFor,
    fareSegments,
    saleState,
} from './one-off-demo';

import { OneOffStopPicker } from './one-off-stop-picker';
import { formatTimezoneCountry } from './timezone-utils';
import type { Option } from './types';

type Endpoints = { origin: string; destination: string };
type Update = (patch: Partial<DemoDeparture>) => void;
type BusOption = { code: string; seats: number; conflict?: DemoDeparture };

const selectClass =
    'h-10 w-full rounded-[10px] border border-border bg-background px-3 text-sm focus-visible:ring-2 focus-visible:ring-gold/40 dark:scheme-dark';
const money = new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 0 });

function Field({
    label,
    icon: Icon,
    required,
    children,
}: {
    label: string;
    icon: typeof MapPin;
    required?: boolean;
    children: (id: string) => ReactNode;
}) {
    const id = useId();

    return (
        <div className="grid min-w-0 gap-1.5">
            <label
                htmlFor={id}
                className="flex items-center gap-1.5 text-sm font-semibold"
            >
                <Icon
                    className="size-4 text-muted-foreground"
                    strokeWidth={1.5}
                />
                {label}
                {required && (
                    <span className="text-destructive" aria-hidden="true">
                        *
                    </span>
                )}
            </label>
            {children(id)}
        </div>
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
            <section className="grid gap-4" aria-label="Points desservis">
                <div>
                    <p className="flex items-center gap-2 text-sm font-extrabold">
                        <Route
                            size={16}
                            strokeWidth={1.65}
                            className="text-kora dark:text-gold"
                        />{' '}
                        Points desservis
                    </p>
                    <p className="mt-1 text-xs leading-relaxed text-muted-foreground">
                        Recherchez un point du réseau par son nom ou par le code
                        d’une ligne qui le dessert.
                    </p>
                </div>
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
            </section>
            <div className="flex items-start gap-2 border-t border-border pt-4">
                <CalendarDays
                    size={17}
                    className="mt-0.5 shrink-0 text-kora dark:text-gold"
                    strokeWidth={1.65}
                />
                <div>
                    <p className="text-sm font-extrabold">Créneau du départ</p>
                    <p className="mt-0.5 text-xs text-muted-foreground">
                        Les disponibilités du bus seront calculées sur ce
                        créneau.
                    </p>
                </div>
            </div>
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
                <Field label="Fuseau horaire" icon={Globe2} required>
                    {(id) => (
                        <select
                            id={id}
                            className={selectClass}
                            required
                            value={departure.timezone}
                            onChange={(event) =>
                                update({ timezone: event.target.value })
                            }
                        >
                            <option value="" disabled>
                                Choisir un fuseau de l’UEMOA
                            </option>
                            {timezones.map(({ uuid, label }) => (
                                <option key={uuid} value={uuid}>
                                    {label}
                                </option>
                            ))}
                        </select>
                    )}
                </Field>
            </div>
            <p className="text-xs text-muted-foreground">
                Saisissez l’heure locale du point de départ. Horloge de
                démonstration à {clockLabel(minutes(demoTime))} le{' '}
                {dateLabel(demoDate)} (
                {formatTimezoneCountry(workspaceTimezone)}).
            </p>
            {duplicate && (
                <p role="status" className="rounded-lg bg-gold/10 p-3 text-sm">
                    Un départ est déjà prévu à cette heure avec le bus{' '}
                    {duplicate.bus}. Vous pouvez ajouter un renfort avec un
                    autre bus.
                </p>
            )}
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
    update,
}: {
    departure: DemoDeparture;
    suggestedDuration: number | null;
    validBuses: boolean;
    buses: BusOption[];
    available: BusOption[];
    chosen: BusOption | undefined;
    update: Update;
}) {
    return (
        <>
            <div className="flex items-start gap-3 rounded-xl border border-digital/20 bg-digital/6 p-3.5">
                <Info
                    size={18}
                    className="mt-0.5 shrink-0 text-digital dark:text-gold"
                    strokeWidth={1.65}
                />
                <div>
                    <p className="text-sm font-bold">
                        Vérifier le créneau du bus
                    </p>
                    <p className="mt-0.5 text-xs leading-relaxed text-muted-foreground">
                        La durée permet de détecter les affectations qui se
                        chevauchent. Ajustez-la selon le trajet prévu.
                    </p>
                </div>
            </div>
            <Field label="Durée estimée (minutes)" icon={Clock3} required>
                {(id) => (
                    <Input
                        id={id}
                        required
                        type="number"
                        min={1}
                        max={4320}
                        step={1}
                        value={departure.duration || suggestedDuration || ''}
                        onChange={(e) =>
                            update({
                                duration: e.target.value,
                            })
                        }
                    />
                )}
            </Field>
            <fieldset className="grid gap-2">
                <legend className="mb-2 flex items-center gap-1.5 text-sm font-semibold">
                    <Bus
                        className="size-4 text-muted-foreground"
                        strokeWidth={1.5}
                    />{' '}
                    Bus disponible{' '}
                    <span className="text-destructive" aria-hidden="true">
                        *
                    </span>
                </legend>
                {!validBuses && (
                    <p className="text-sm text-muted-foreground">
                        Renseignez la durée pour vérifier le créneau du bus.
                    </p>
                )}
                {validBuses && !available.length && (
                    <p className="text-sm">
                        Aucun bus disponible. Modifiez l’horaire ou enregistrez
                        le brouillon.
                    </p>
                )}
                {validBuses &&
                    available.map((bus) => (
                        <label
                            key={bus.code}
                            className={cn(
                                'flex cursor-pointer items-center gap-3 rounded-xl border border-border px-3.5 py-3 text-sm',
                                bus.code === departure.bus &&
                                    'border-gold/50 bg-gold/10',
                            )}
                        >
                            <input
                                type="radio"
                                name="one-off-bus"
                                required
                                checked={bus.code === departure.bus}
                                onChange={() =>
                                    update({
                                        bus: bus.code,
                                    })
                                }
                                className="accent-gold"
                            />
                            <span className="grid size-9 shrink-0 place-items-center rounded-lg bg-digital/10 text-kora dark:text-gold">
                                <Bus size={18} strokeWidth={1.65} />
                            </span>
                            <strong>{bus.code}</strong>
                            <span className="ml-auto text-right text-xs text-muted-foreground sm:text-sm">
                                {bus.seats} places vendables
                            </span>
                        </label>
                    ))}
                {validBuses &&
                    buses.some((bus) => bus.conflict || !bus.seats) && (
                        <details
                            open={chosen ? undefined : true}
                            className="rounded-xl border border-border p-3 text-sm"
                        >
                            <summary className="cursor-pointer font-semibold">
                                Indisponibles
                            </summary>
                            <ul className="mt-2 grid gap-2 text-muted-foreground">
                                {buses
                                    .filter((bus) => bus.conflict || !bus.seats)
                                    .map((bus) => (
                                        <li key={bus.code}>
                                            {bus.code} ·{' '}
                                            {bus.conflict
                                                ? `Affecté le ${dateLabel(bus.conflict.date)} de ${clockLabel(minutes(bus.conflict.time))} à ${arrivalLabel(bus.conflict)} · ${formatTimezoneCountry(bus.conflict.timezone)}`
                                                : 'Aucune place vendable'}
                                        </li>
                                    ))}
                            </ul>
                        </details>
                    )}
                {validBuses && departure.bus && !chosen && (
                    <p role="status" className="text-sm text-destructive">
                        Le bus {departure.bus} sélectionné est indisponible pour
                        ce créneau. Choisissez un autre bus.
                    </p>
                )}
            </fieldset>
            <div className="border-t border-border pt-4">
                <p className="flex items-center gap-2 text-sm font-extrabold">
                    <UsersRound
                        size={17}
                        strokeWidth={1.65}
                        className="text-kora dark:text-gold"
                    />{' '}
                    Équipage
                </p>
                <p className="mt-1 text-xs text-muted-foreground">
                    Vous pouvez publier avec un bus et compléter l’équipage
                    ensuite.
                </p>
            </div>
            <div className="grid gap-3 sm:grid-cols-2">
                <Field label="Chauffeur (facultatif)" icon={UserRound}>
                    {(id) => (
                        <select
                            className={selectClass}
                            id={id}
                            value={departure.driver}
                            onChange={(e) =>
                                update({
                                    driver: e.target.value,
                                })
                            }
                        >
                            <option value="">À affecter</option>
                            <option>Chauffeur démo</option>
                        </select>
                    )}
                </Field>
                <Field label="Convoyeur (facultatif)" icon={UserRound}>
                    {(id) => (
                        <select
                            className={selectClass}
                            id={id}
                            value={departure.conductor}
                            onChange={(e) =>
                                update({
                                    conductor: e.target.value,
                                })
                            }
                        >
                            <option value="">À affecter</option>
                            <option>Convoyeur démo</option>
                        </select>
                    )}
                </Field>
            </div>
        </>
    );
}

export function ReviewStep({
    effective,
    chosen,
    tariffOnly,
    checkSale,
    segments,
    pricedSegments,
    departure,
    update,
    go,
}: {
    effective: DemoDeparture;
    chosen: BusOption | undefined;
    tariffOnly: boolean;
    checkSale: ReturnType<typeof saleState>;
    segments: ReturnType<typeof fareSegments>;
    pricedSegments: ReturnType<typeof fareSegments>;
    departure: DemoDeparture;
    update: Update;
    go: (step: number) => void;
}) {
    return (
        <>
            <div className="grid gap-4 sm:grid-cols-2">
                <div className="rounded-xl border border-digital/20 bg-digital/6 p-4">
                    <p className="mb-2 flex items-center gap-2 text-xs font-bold text-muted-foreground">
                        <Route size={16} strokeWidth={1.65} /> Trajet prévu
                    </p>
                    <p className="font-semibold break-words">
                        {effective.origin} → {effective.destination}
                    </p>
                    <p className="text-sm break-words text-muted-foreground">
                        {effective.stops.join(' → ') || 'Direct'} ·{' '}
                        {dateLabel(effective.date)} à{' '}
                        {clockLabel(minutes(effective.time))} ·{' '}
                        {formatTimezoneCountry(effective.timezone)}
                    </p>
                    <p className="text-sm text-muted-foreground">
                        Arrivée estimée {arrivalLabel(effective)}
                    </p>
                    {!tariffOnly && (
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            onClick={() => go(0)}
                        >
                            Modifier le trajet
                        </Button>
                    )}
                </div>
                <div className="rounded-xl border border-gold/25 bg-gold/8 p-4">
                    <p className="mb-2 flex items-center gap-2 text-xs font-bold text-muted-foreground">
                        <Bus size={16} strokeWidth={1.65} /> Affectations
                    </p>
                    <p className="font-semibold">
                        Bus {effective.bus}
                        {chosen && ` · ${chosen.seats} places vendables`}
                    </p>
                    <p className="text-sm text-muted-foreground">
                        {!effective.driver || !effective.conductor
                            ? 'Équipage à compléter'
                            : `${effective.driver} · ${effective.conductor}`}
                    </p>
                    {!tariffOnly && (
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            onClick={() => go(1)}
                        >
                            Modifier les affectations
                        </Button>
                    )}
                </div>
            </div>
            <div className="grid gap-3">
                <p className="flex items-center gap-2 text-sm font-extrabold">
                    <Ticket
                        size={17}
                        strokeWidth={1.65}
                        className="text-kora dark:text-gold"
                    />{' '}
                    Vente de billets
                </p>
                <div
                    role="status"
                    className={cn(
                        'rounded-xl border p-3.5 text-sm',
                        checkSale === 'open'
                            ? 'border-emerald-500/25 bg-emerald-500/8'
                            : 'border-gold/30 bg-gold/10',
                    )}
                >
                    <p className="mb-1 flex items-center gap-2 font-bold">
                        {checkSale === 'open' ? (
                            <ClipboardCheck size={17} strokeWidth={1.65} />
                        ) : (
                            <CircleHelp size={17} strokeWidth={1.65} />
                        )}
                        {checkSale === 'open'
                            ? 'Vente disponible à la publication'
                            : 'Publication hors vente'}
                    </p>
                    {checkSale === 'open' &&
                        (tariffOnly
                            ? 'L’enregistrement ouvrira la vente pour les trajets tarifés.'
                            : 'La publication ouvrira la vente pour les trajets tarifés.')}
                    {checkSale === 'missing' &&
                        'Tarif à définir. Vous pouvez renseigner un prix ou publier hors vente.'}
                    {checkSale === 'closed' &&
                        `La vente est fermée depuis ${saleClosesLabel(effective)}. ${tariffOnly ? 'Le tarif pourra être enregistré.' : 'Vous pouvez publier pour l’exploitation.'}`}
                    {checkSale === 'departed' &&
                        'L’heure de départ est passée.'}
                    {checkSale === 'open' && (
                        <p className="mt-1 text-muted-foreground">
                            Fin de vente à {saleClosesLabel(effective)} ·{' '}
                            {pricedSegments.length} sur {segments.length}{' '}
                            trajets tarifés
                        </p>
                    )}
                </div>
                {segments.filter(
                    (segment) => segment.price !== null && !segment.entered,
                ).length > 0 && (
                    <ul className="grid gap-1 text-sm text-muted-foreground">
                        {segments
                            .filter(
                                (segment) =>
                                    segment.price !== null && !segment.entered,
                            )
                            .map(({ key, origin, destination, price }) => (
                                <li key={key}>
                                    {origin} → {destination} ·{' '}
                                    {money.format(price!)} FCFA
                                </li>
                            ))}
                    </ul>
                )}
                {segments.some(
                    (segment) => segment.price === null || segment.entered,
                ) && (
                    <div className="grid gap-3 sm:grid-cols-2">
                        {segments
                            .filter(
                                (segment) =>
                                    segment.price === null || segment.entered,
                            )
                            .map(({ key, origin, destination, entered }) => (
                                <Field
                                    key={key}
                                    label={`Prix ${origin} → ${destination} (FCFA)`}
                                    icon={Banknote}
                                >
                                    {(id) => (
                                        <Input
                                            id={id}
                                            type="number"
                                            min={1}
                                            max={999999999}
                                            step={1}
                                            value={entered ?? ''}
                                            placeholder="Tarif ponctuel"
                                            onChange={(e) =>
                                                update({
                                                    prices: {
                                                        ...departure.prices,
                                                        [key]: e.target.value,
                                                    },
                                                })
                                            }
                                        />
                                    )}
                                </Field>
                            ))}
                    </div>
                )}
            </div>
        </>
    );
}
