import {
    ArrowDown,
    ArrowUp,
    Banknote,
    Bus,
    CalendarDays,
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
    demoPlaces,
    demoTime,
    minutes,
    saleClosesLabel,
} from './one-off-demo';
import type { DemoDeparture, fareSegments, saleState } from './one-off-demo';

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
    duplicate,
    demoDate,
    timezone,
    update,
}: {
    departure: DemoDeparture;
    prefill: Endpoints | null;
    route: string[];
    duplicate: DemoDeparture | undefined;
    demoDate: string;
    timezone: string;
    update: Update;
}) {
    const placesId = useId();

    function changeStop(index: number, stop: string) {
        update({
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
        update({ stops });
    }

    return (
        <>
            <datalist id={placesId}>
                {[
                    ...new Set([
                        ...demoPlaces,
                        ...(prefill
                            ? [prefill.origin, prefill.destination]
                            : []),
                    ]),
                ].map((point) => (
                    <option key={point} value={point} />
                ))}
            </datalist>
            <div className="grid gap-4 sm:grid-cols-2">
                <Field label="Point de départ" icon={MapPin} required>
                    {(id) => (
                        <Input
                            id={id}
                            required
                            list={placesId}
                            value={departure.origin}
                            onChange={(e) =>
                                update({
                                    origin: e.target.value,
                                })
                            }
                            placeholder="Ex. Bohicon"
                            maxLength={100}
                        />
                    )}
                </Field>
                <Field label="Point d’arrivée" icon={MapPin} required>
                    {(id) => (
                        <Input
                            id={id}
                            required
                            list={placesId}
                            value={departure.destination}
                            onChange={(e) =>
                                update({
                                    destination: e.target.value,
                                })
                            }
                            placeholder="Ex. Parakou"
                            maxLength={100}
                        />
                    )}
                </Field>
            </div>
            {prefill && !departure.origin && !departure.destination && (
                <Button
                    type="button"
                    variant="outline"
                    className="w-fit text-left whitespace-normal"
                    onClick={() => update(prefill)}
                >
                    <MapPin strokeWidth={1.5} /> Reprendre {prefill.origin} →{' '}
                    {prefill.destination}
                </Button>
            )}
            <div className="grid gap-3 rounded-xl border border-border p-3 sm:p-4">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <p className="text-sm font-semibold">
                        {departure.stops.length
                            ? 'Arrêts intermédiaires'
                            : 'Trajet direct'}
                    </p>
                    <div className="flex flex-wrap gap-2">
                        {route.length > 2 && (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() =>
                                    update({
                                        stops: route.slice(1, -1),
                                    })
                                }
                            >
                                Reprendre les arrêts de la ligne
                            </Button>
                        )}
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() =>
                                update({
                                    stops: [...departure.stops, ''],
                                })
                            }
                        >
                            <Plus strokeWidth={1.5} /> Ajouter un arrêt
                        </Button>
                    </div>
                </div>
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
                                <Input
                                    id={id}
                                    required
                                    list={placesId}
                                    maxLength={100}
                                    value={stop}
                                    onChange={(e) =>
                                        changeStop(index, e.target.value)
                                    }
                                />
                            )}
                        </Field>
                        <div className="flex gap-1.5">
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
                                disabled={index === departure.stops.length - 1}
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
                                    })
                                }
                            >
                                <Trash2 />
                            </Button>
                        </div>
                    </div>
                ))}
            </div>
            <div className="grid gap-4 sm:grid-cols-2">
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
            </div>
            <p className="text-xs text-muted-foreground">
                Fuseau {timezone} · Heure simulée{' '}
                {clockLabel(minutes(demoTime))} le {dateLabel(demoDate)}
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
                            <strong>{bus.code}</strong>
                            <span className="ml-auto text-muted-foreground">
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
                                                ? `Affecté le ${dateLabel(bus.conflict.date)} de ${clockLabel(minutes(bus.conflict.time))} à ${arrivalLabel(bus.conflict)}`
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
            <div className="grid gap-3 rounded-xl border border-border bg-muted/20 p-4 sm:grid-cols-2">
                <div>
                    <p className="font-semibold break-words">
                        {effective.origin} → {effective.destination}
                    </p>
                    <p className="text-sm break-words text-muted-foreground">
                        {effective.stops.join(' → ') || 'Direct'} ·{' '}
                        {dateLabel(effective.date)} à{' '}
                        {clockLabel(minutes(effective.time))}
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
                <div>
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
                <div
                    role="status"
                    className="rounded-xl bg-digital/10 p-4 text-sm"
                >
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
