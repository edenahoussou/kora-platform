import {
    ArrowRight,
    Building2,
    BusFront,
    CalendarDays,
    Clock,
    Loader2,
    Lock,
    MapPin,
    Phone,
    Power,
    Scale,
    Store,
    Tag,
    X,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import type { ReactNode } from 'react';
import PhoneInput, { parsePhoneNumber } from 'react-phone-number-input';
import phoneLabels from 'react-phone-number-input/locale/fr.json';
import 'react-phone-number-input/style.css';
import { DepositHubPreview } from '@/components/parcels/deposit-hub-preview';
import type { DepositStop } from '@/components/parcels/deposit-hub-preview';
import { ParcelButton } from '@/components/parcels/parcel-button';
import { SearchSelect } from '@/components/parcels/search-select';
import type {
    DepositHub,
    DepositHubKind,
    DepositHubPayload,
    InternalAgencyOption,
    LaravelValidationErrors,
    PartnerPointOption,
    StopOption,
} from '@/components/parcels/types';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { cn } from '@/lib/utils';

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** Lieu en cours de modification ; null ou absent pour une création. */
    hub?: DepositHub | null;
    internalAgencies: InternalAgencyOption[];
    partnerPoints: PartnerPointOption[];
    stops: StopOption[];
    linkedAgencyUuids: string[];
    linkedPartnerPointUuids: string[];
    busy: boolean;
    generalError: string | null;
    validationErrors: LaravelValidationErrors;
    onSubmit: (payload: DepositHubPayload) => Promise<void>;
};

function firstError(
    errors: LaravelValidationErrors,
    key: string,
): string | undefined {
    return errors[key]?.[0];
}

function Field({
    id,
    label,
    icon: Icon,
    required = false,
    hint,
    error,
    children,
}: {
    id: string;
    label: string;
    icon: LucideIcon;
    required?: boolean;
    hint: string;
    error?: string;
    children: ReactNode;
}) {
    return (
        <div className="field min-w-0 grid-cols-[minmax(0,1fr)]">
            <label htmlFor={id} className="flex items-center gap-1.5">
                <Icon
                    aria-hidden="true"
                    className="size-3.5 shrink-0 text-gold"
                    strokeWidth={2.2}
                />
                <span>{label}</span>
                {required && <b className="font-black text-destructive">*</b>}
            </label>
            {children}
            {error ? (
                <p
                    id={`${id}-message`}
                    role="alert"
                    className="field-error-text"
                >
                    {error}
                </p>
            ) : (
                <p
                    id={`${id}-message`}
                    className="text-[0.6875rem] leading-snug font-normal text-muted-foreground"
                >
                    {hint}
                </p>
            )}
        </div>
    );
}

function SwitchRow({
    id,
    label,
    icon: Icon,
    checked,
    onChange,
    whenOn,
    whenOff,
}: {
    id: string;
    label: string;
    icon: LucideIcon;
    checked: boolean;
    onChange: (checked: boolean) => void;
    whenOn: string;
    whenOff: string;
}) {
    return (
        <div className="flex items-start justify-between gap-5">
            <div>
                <label
                    htmlFor={id}
                    className="flex cursor-pointer items-center gap-1.5 text-[0.8125rem] font-semibold text-foreground"
                >
                    <Icon
                        aria-hidden="true"
                        className="size-3.5 shrink-0 text-gold"
                        strokeWidth={2.2}
                    />
                    {label}
                </label>
                <p
                    id={`${id}-message`}
                    aria-live="polite"
                    className={cn(
                        'mt-0.5 text-xs leading-relaxed',
                        checked
                            ? 'text-muted-foreground'
                            : 'font-medium text-amber-700 dark:text-amber-300',
                    )}
                >
                    {checked ? whenOn : whenOff}
                </p>
            </div>
            <button
                id={id}
                type="button"
                role="switch"
                aria-checked={checked}
                aria-describedby={`${id}-message`}
                onClick={() => onChange(!checked)}
                className={cn(
                    'mt-0.5 h-6 w-11 shrink-0 rounded-full p-0.5 transition-colors outline-none focus-visible:ring-3 focus-visible:ring-gold/40',
                    checked ? 'bg-emerald-600' : 'bg-muted-foreground/40',
                )}
            >
                <span
                    className={cn(
                        'block size-5 rounded-full bg-white shadow-sm transition-transform motion-reduce:transition-none',
                        checked && 'translate-x-5',
                    )}
                />
            </button>
        </div>
    );
}

export function DepositHubDialog({
    open,
    onOpenChange,
    hub = null,
    internalAgencies,
    partnerPoints,
    stops,
    linkedAgencyUuids,
    linkedPartnerPointUuids,
    busy,
    generalError,
    validationErrors,
    onSubmit,
}: Props) {
    const [kind, setKind] = useState<DepositHubKind>('agency');
    const [agencyUuid, setAgencyUuid] = useState('');
    const [partnerPointUuid, setPartnerPointUuid] = useState('');
    const [stopUuid, setStopUuid] = useState('');
    const [enabled, setEnabled] = useState(true);
    const [supportsWeighing, setSupportsWeighing] = useState(true);
    const [counterLabel, setCounterLabel] = useState('');
    const [address, setAddress] = useState('');
    const [phone, setPhone] = useState('');
    const [hoursWeekday, setHoursWeekday] = useState('');
    const [hoursWeekend, setHoursWeekend] = useState('');

    const linkedAgencies = useMemo(
        () => new Set(linkedAgencyUuids),
        [linkedAgencyUuids],
    );

    const linkedPartnerPoints = useMemo(
        () => new Set(linkedPartnerPointUuids),
        [linkedPartnerPointUuids],
    );

    const availableAgencies = useMemo(
        () =>
            internalAgencies.filter(
                (agency) => !linkedAgencies.has(agency.uuid),
            ),
        [internalAgencies, linkedAgencies],
    );

    const availablePartnerPoints = useMemo(
        () =>
            partnerPoints.filter(
                (point) => !linkedPartnerPoints.has(point.uuid),
            ),
        [linkedPartnerPoints, partnerPoints],
    );

    useEffect(() => {
        if (!open) {
            return;
        }

        // eslint-disable-next-line react-hooks/set-state-in-effect
        setKind(
            hub?.kind ??
                (availableAgencies.length > 0 ? 'agency' : 'partner_point'),
        );
        setAgencyUuid(hub?.agency_uuid ?? '');
        setPartnerPointUuid(hub?.kora_point_uuid ?? '');
        setStopUuid(hub?.stop_uuid ?? '');
        setEnabled(hub?.enabled ?? true);
        setSupportsWeighing(hub?.supports_weighing ?? true);
        setCounterLabel(hub?.counter_label ?? '');
        setAddress(hub?.contact_address ?? '');
        // The phone field only reads international numbers.
        setPhone(
            parsePhoneNumber(hub?.phone ?? '', 'BJ')?.number ??
                hub?.phone ??
                '',
        );
        setHoursWeekday(hub?.hours_weekday ?? '');
        setHoursWeekend(hub?.hours_weekend ?? '');
    }, [open, hub, availableAgencies.length]);

    const selectedAgency = useMemo(
        () => internalAgencies.find((agency) => agency.uuid === agencyUuid),
        [agencyUuid, internalAgencies],
    );

    const selectedPartnerPoint = useMemo(
        () => partnerPoints.find((point) => point.uuid === partnerPointUuid),
        [partnerPointUuid, partnerPoints],
    );

    const selectedCountry =
        hub?.country ??
        (kind === 'agency'
            ? (selectedAgency?.country ?? null)
            : (selectedPartnerPoint?.agency_country ?? null));

    // A physical stop has one record per line serving it, while parcel routing
    // only looks at the physical stop: offer each place once.
    const eligibleStops = useMemo(() => {
        const places = new Map<string, DepositStop>();

        for (const stop of stops) {
            if (
                selectedCountry &&
                stop.country?.toUpperCase() !== selectedCountry.toUpperCase()
            ) {
                continue;
            }

            const key = stop.physical_stop_uuid ?? stop.uuid;
            const known = places.get(key);
            const lines = new Set(known?.lines);

            if (stop.line_code) {
                lines.add(stop.line_code);
            }

            // The record already attached to the location stays the selected one.
            const record =
                !known || stop.uuid === hub?.stop_uuid ? stop : known;
            places.set(key, { ...record, lines: [...lines] });
        }

        return [...places.values()].sort((left, right) =>
            `${left.city} ${left.name}`.localeCompare(
                `${right.city} ${right.name}`,
                'fr',
            ),
        );
    }, [hub, selectedCountry, stops]);

    const selectedStop = useMemo(
        () => eligibleStops.find((stop) => stop.uuid === stopUuid) ?? null,
        [eligibleStops, stopUuid],
    );

    const entityIsValid =
        hub !== null ||
        (kind === 'agency'
            ? agencyUuid !== '' && !linkedAgencies.has(agencyUuid)
            : partnerPointUuid !== '' &&
              !linkedPartnerPoints.has(partnerPointUuid));

    const canSubmit = !busy && selectedStop !== null && entityIsValid;

    const stopChanged =
        hub !== null &&
        selectedStop !== null &&
        selectedStop.uuid !== hub.stop_uuid;

    const currentStopIsInactive =
        hub !== null && !stops.some((stop) => stop.uuid === hub.stop_uuid);

    const entityName =
        (kind === 'agency'
            ? selectedAgency?.name
            : selectedPartnerPoint?.agency_name) ??
        hub?.name ??
        '';

    const stopError =
        firstError(validationErrors, 'stop_uuid') ??
        (currentStopIsInactive && selectedStop === null
            ? `L’arrêt actuel (${hub?.address ?? 'sans nom'}) n’est plus en service. Choisissez-en un autre.`
            : undefined);

    const noStopInCountry = selectedCountry !== null && !eligibleStops.length;

    const entityOptions =
        kind === 'agency'
            ? availableAgencies.map((agency) => ({
                  value: agency.uuid,
                  label: agency.name,
                  detail: agency.city,
                  country: agency.country,
              }))
            : availablePartnerPoints.map((point) => ({
                  value: point.uuid,
                  label: point.agency_name ?? 'Partenaire sans nom',
                  detail: point.address,
                  country: point.agency_country,
              }));

    const fieldProps = (id: string, field: string) => ({
        id,
        'aria-invalid': firstError(validationErrors, field) !== undefined,
        'aria-describedby': `${id}-message`,
    });

    const submit = async () => {
        if (!canSubmit) {
            return;
        }

        await onSubmit({
            ...(hub ? { hub_uuid: hub.uuid } : {}),
            ...(kind === 'agency'
                ? { agency_uuid: agencyUuid }
                : { kora_point_uuid: partnerPointUuid }),
            stop_uuid: stopUuid,
            enabled,
            supports_weighing: supportsWeighing,
            counter_label: counterLabel.trim() === '' ? null : counterLabel,
            address: address.trim() === '' ? null : address,
            phone: phone.trim() === '' ? null : phone,
            hours_weekday: hoursWeekday.trim() === '' ? null : hoursWeekday,
            hours_weekend: hoursWeekend.trim() === '' ? null : hoursWeekend,
        });
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                showClose={false}
                onEscapeKeyDown={(event) => {
                    // Escape first closes an open list, then the dialog.
                    if (
                        document.activeElement?.getAttribute('role') ===
                        'combobox'
                    ) {
                        event.preventDefault();
                    }
                }}
                className="flex max-h-[94dvh] flex-col gap-0 overflow-hidden rounded-[18px] border-0 bg-card p-0 shadow-[0_30px_80px_rgba(0,29,78,0.35)] sm:max-w-[calc(100%-3rem)] lg:grid lg:h-[min(46rem,94dvh)] lg:max-w-[64rem] lg:grid-cols-[22rem_minmax(0,1fr)] lg:grid-rows-[minmax(0,1fr)]"
            >
                <DepositHubPreview
                    kind={kind}
                    counterLabel={counterLabel}
                    entityName={entityName}
                    city={
                        selectedStop?.city ??
                        selectedAgency?.city ??
                        hub?.city ??
                        null
                    }
                    country={selectedStop?.country ?? selectedCountry}
                    stop={selectedStop}
                    address={address || (selectedPartnerPoint?.address ?? '')}
                    phone={phone}
                    hoursWeekday={hoursWeekday}
                    hoursWeekend={hoursWeekend}
                    enabled={enabled}
                    supportsWeighing={supportsWeighing}
                />

                <form
                    noValidate
                    onSubmit={(event) => {
                        event.preventDefault();
                        void submit();
                    }}
                    className="flex min-h-0 flex-1 flex-col"
                >
                    <header className="flex shrink-0 items-start justify-between gap-4 px-5 pt-5 pb-4 sm:px-7 sm:pt-6">
                        <div>
                            <DialogTitle className="text-xl font-extrabold text-foreground">
                                {hub
                                    ? 'Modifier le lieu de dépôt'
                                    : 'Ouvrir un lieu de dépôt'}
                            </DialogTitle>
                            <DialogDescription className="mt-1 text-sm text-muted-foreground">
                                {hub
                                    ? 'L’aperçu montre le guichet tel qu’il sera enregistré.'
                                    : 'Le guichet où l’on remet et retire les colis.'}
                            </DialogDescription>
                        </div>
                        <button
                            type="button"
                            onClick={() => onOpenChange(false)}
                            disabled={busy}
                            aria-label="Fermer"
                            className="-mt-1 -mr-1.5 grid size-10 shrink-0 place-items-center rounded-xl text-muted-foreground transition-colors outline-none hover:bg-muted hover:text-foreground focus-visible:ring-3 focus-visible:ring-gold/40"
                        >
                            <X className="size-5" />
                        </button>
                    </header>

                    <div className="min-h-0 flex-1 space-y-5 overflow-y-auto border-y border-border bg-[color-mix(in_srgb,var(--muted)_35%,var(--card))] px-5 py-5 sm:px-7">
                        <div className="space-y-4">
                            {hub ? (
                                <p className="flex items-center gap-2 text-sm font-semibold text-foreground">
                                    <Lock
                                        aria-hidden="true"
                                        className="size-3.5 text-muted-foreground"
                                    />
                                    {entityName || '—'}
                                    <span className="font-normal text-muted-foreground">
                                        non modifiable
                                    </span>
                                </p>
                            ) : (
                                <>
                                    <div className="grid gap-3 sm:grid-cols-2">
                                        <button
                                            type="button"
                                            aria-pressed={kind === 'agency'}
                                            onClick={() => {
                                                setKind('agency');
                                                setPartnerPointUuid('');
                                                setStopUuid('');
                                            }}
                                            className={cn(
                                                'rounded-2xl border p-4 text-left transition',
                                                kind === 'agency'
                                                    ? 'border-kora bg-kora text-white shadow-[0_12px_30px_rgba(0,29,78,0.18)]'
                                                    : 'border-border bg-card hover:border-gold/60',
                                            )}
                                        >
                                            <span
                                                className={cn(
                                                    'mb-3 grid size-10 place-items-center rounded-xl',
                                                    kind === 'agency'
                                                        ? 'bg-white/10 text-gold'
                                                        : 'bg-gold/10 text-gold',
                                                )}
                                            >
                                                <Building2 className="size-5" />
                                            </span>
                                            <strong className="block text-sm">
                                                Agence interne
                                            </strong>
                                            <small
                                                className={cn(
                                                    'mt-1 block text-xs',
                                                    kind === 'agency'
                                                        ? 'text-white/65'
                                                        : 'text-muted-foreground',
                                                )}
                                            >
                                                L’agence KORA EXPRESS est
                                                l’entité commerciale et le lieu
                                                physique.
                                            </small>
                                        </button>

                                        <button
                                            type="button"
                                            aria-pressed={
                                                kind === 'partner_point'
                                            }
                                            onClick={() => {
                                                setKind('partner_point');
                                                setAgencyUuid('');
                                                setStopUuid('');
                                            }}
                                            className={cn(
                                                'rounded-2xl border p-4 text-left transition',
                                                kind === 'partner_point'
                                                    ? 'border-kora bg-kora text-white shadow-[0_12px_30px_rgba(0,29,78,0.18)]'
                                                    : 'border-border bg-card hover:border-gold/60',
                                            )}
                                        >
                                            <span
                                                className={cn(
                                                    'mb-3 grid size-10 place-items-center rounded-xl',
                                                    kind === 'partner_point'
                                                        ? 'bg-white/10 text-gold'
                                                        : 'bg-gold/10 text-gold',
                                                )}
                                            >
                                                <Store className="size-5" />
                                            </span>
                                            <strong className="block text-sm">
                                                Point partenaire
                                            </strong>
                                            <small
                                                className={cn(
                                                    'mt-1 block text-xs',
                                                    kind === 'partner_point'
                                                        ? 'text-white/65'
                                                        : 'text-muted-foreground',
                                                )}
                                            >
                                                Une agence partenaire active
                                                porte le KORA POINT utilisé
                                                comme lieu de dépôt.
                                            </small>
                                        </button>
                                    </div>
                                    <Field
                                        id="deposit-entity"
                                        icon={
                                            kind === 'agency'
                                                ? Building2
                                                : Store
                                        }
                                        label={
                                            kind === 'agency'
                                                ? 'Agence'
                                                : 'Partenaire'
                                        }
                                        required
                                        error={firstError(
                                            validationErrors,
                                            kind === 'agency'
                                                ? 'agency_uuid'
                                                : 'kora_point_uuid',
                                        )}
                                        hint={
                                            entityOptions.length === 0
                                                ? kind === 'agency'
                                                    ? 'Toutes les agences actives ont déjà un lieu de dépôt.'
                                                    : 'Aucun point partenaire actif sans lieu de dépôt.'
                                                : kind === 'agency'
                                                  ? 'Celle qui reçoit et remet les colis.'
                                                  : 'Celui qui reçoit et remet les colis.'
                                        }
                                    >
                                        <SearchSelect
                                            key={kind}
                                            id="deposit-entity"
                                            label={
                                                kind === 'agency'
                                                    ? 'Agence'
                                                    : 'Partenaire'
                                            }
                                            value={
                                                kind === 'agency'
                                                    ? agencyUuid
                                                    : partnerPointUuid
                                            }
                                            onChange={
                                                kind === 'agency'
                                                    ? setAgencyUuid
                                                    : setPartnerPointUuid
                                            }
                                            options={entityOptions}
                                            placeholder={
                                                kind === 'agency'
                                                    ? 'Choisir une agence'
                                                    : 'Choisir un partenaire'
                                            }
                                            emptyText="Aucun choix disponible."
                                            disabled={
                                                entityOptions.length === 0
                                            }
                                            describedBy="deposit-entity-message"
                                        />
                                    </Field>
                                </>
                            )}
                            <Field
                                id="deposit-counter-label"
                                icon={Tag}
                                label="Nom affiché"
                                error={firstError(
                                    validationErrors,
                                    'counter_label',
                                )}
                                hint="Sans nom, l’expéditeur voit celui de l’arrêt."
                            >
                                <input
                                    {...fieldProps(
                                        'deposit-counter-label',
                                        'counter_label',
                                    )}
                                    value={counterLabel}
                                    maxLength={120}
                                    onChange={(event) =>
                                        setCounterLabel(event.target.value)
                                    }
                                    className="control"
                                    placeholder="Guichet Dantokpa"
                                />
                            </Field>
                        </div>

                        <div className="space-y-3">
                            <Field
                                id="deposit-stop"
                                icon={BusFront}
                                label="Arrêt de bus"
                                required
                                error={stopError}
                                hint={
                                    noStopInCountry
                                        ? 'Aucun arrêt en service dans le pays de ce lieu.'
                                        : 'Là où le bus prend et dépose les colis.'
                                }
                            >
                                <SearchSelect
                                    id="deposit-stop"
                                    label="Arrêt de bus"
                                    value={stopUuid}
                                    onChange={setStopUuid}
                                    options={eligibleStops.map((stop) => ({
                                        value: stop.uuid,
                                        label: stop.name,
                                        detail: stop.city,
                                        country: stop.country,
                                        codes: stop.lines,
                                    }))}
                                    placeholder="Choisir un arrêt"
                                    emptyText="Aucun arrêt en service."
                                    disabled={eligibleStops.length === 0}
                                    invalid={stopError !== undefined}
                                    describedBy="deposit-stop-message"
                                />
                            </Field>

                            {stopChanged && (
                                <div
                                    role="status"
                                    className="border-l-3 border-gold pl-4 motion-safe:animate-in motion-safe:duration-300 motion-safe:fade-in"
                                >
                                    <p className="flex flex-wrap items-center gap-x-2.5 gap-y-1 text-sm font-semibold text-foreground">
                                        <span className="text-muted-foreground line-through">
                                            {hub?.address ?? 'Ancien arrêt'}
                                        </span>
                                        <ArrowRight
                                            aria-label="devient"
                                            className="size-4 text-gold"
                                        />
                                        {selectedStop?.name}
                                    </p>
                                    <p className="mt-1 text-xs leading-relaxed text-muted-foreground">
                                        Les colis déjà créés restent attachés à
                                        l’ancien arrêt. Les prochains partiront
                                        du nouveau.
                                    </p>
                                </div>
                            )}
                        </div>

                        <div className="min-w-0">
                            <div className="grid gap-4 sm:grid-cols-2">
                                <Field
                                    id="deposit-address"
                                    icon={MapPin}
                                    hint="Rue, quartier ou repère connu."
                                    label="Adresse"
                                    error={firstError(
                                        validationErrors,
                                        'address',
                                    )}
                                >
                                    <input
                                        {...fieldProps(
                                            'deposit-address',
                                            'address',
                                        )}
                                        value={address}
                                        maxLength={255}
                                        onChange={(event) =>
                                            setAddress(event.target.value)
                                        }
                                        className="control"
                                        placeholder="Rue, quartier"
                                    />
                                </Field>
                                <Field
                                    id="deposit-phone"
                                    icon={Phone}
                                    hint="Numéro que l’expéditeur peut appeler."
                                    label="Téléphone"
                                    error={firstError(
                                        validationErrors,
                                        'phone',
                                    )}
                                >
                                    <PhoneInput
                                        {...fieldProps(
                                            'deposit-phone',
                                            'phone',
                                        )}
                                        className="control phone-field-control"
                                        defaultCountry="BJ"
                                        international
                                        labels={phoneLabels}
                                        value={phone || undefined}
                                        onChange={(value) =>
                                            setPhone(value ?? '')
                                        }
                                        autoComplete="off"
                                    />
                                </Field>
                                <Field
                                    id="deposit-hours-weekday"
                                    icon={Clock}
                                    hint="Du lundi au vendredi."
                                    label="Horaires en semaine"
                                    error={firstError(
                                        validationErrors,
                                        'hours_weekday',
                                    )}
                                >
                                    <input
                                        {...fieldProps(
                                            'deposit-hours-weekday',
                                            'hours_weekday',
                                        )}
                                        value={hoursWeekday}
                                        maxLength={120}
                                        onChange={(event) =>
                                            setHoursWeekday(event.target.value)
                                        }
                                        className="control"
                                        placeholder="08h00 – 19h00"
                                    />
                                </Field>
                                <Field
                                    id="deposit-hours-weekend"
                                    icon={CalendarDays}
                                    hint="Écrivez « Fermé » si besoin."
                                    label="Horaires le week-end"
                                    error={firstError(
                                        validationErrors,
                                        'hours_weekend',
                                    )}
                                >
                                    <input
                                        {...fieldProps(
                                            'deposit-hours-weekend',
                                            'hours_weekend',
                                        )}
                                        value={hoursWeekend}
                                        maxLength={120}
                                        onChange={(event) =>
                                            setHoursWeekend(event.target.value)
                                        }
                                        className="control"
                                        placeholder="09h00 – 14h00"
                                    />
                                </Field>
                            </div>
                        </div>

                        <div className="space-y-4 border-t border-border pt-5">
                            <SwitchRow
                                id="deposit-enabled"
                                icon={Power}
                                label="Ouvert aux dépôts"
                                checked={enabled}
                                onChange={setEnabled}
                                whenOn="Le guichet est proposé aux nouveaux colis."
                                whenOff="Aucun colis ne pourra être enregistré ni pesé ici."
                            />
                            <SwitchRow
                                id="deposit-weighing"
                                icon={Scale}
                                label="Balance vérifiée"
                                checked={supportsWeighing}
                                onChange={setSupportsWeighing}
                                whenOn="Les colis peuvent être pesés sur place."
                                whenOff="Sans balance, aucun colis ne pourra être pesé ici."
                            />
                        </div>
                    </div>

                    <footer className="shrink-0 px-5 py-4 sm:px-7">
                        {generalError && (
                            <p
                                role="alert"
                                className="mb-3 text-sm font-semibold text-destructive"
                            >
                                {generalError}
                            </p>
                        )}
                        <div className="flex items-center justify-end gap-3">
                            <ParcelButton
                                type="button"
                                variant="ghost"
                                onClick={() => onOpenChange(false)}
                                disabled={busy}
                            >
                                Annuler
                            </ParcelButton>
                            <ParcelButton
                                type="submit"
                                variant="primary"
                                disabled={!canSubmit}
                            >
                                {busy && (
                                    <Loader2 className="size-4 animate-spin" />
                                )}
                                {busy
                                    ? 'Enregistrement…'
                                    : hub
                                      ? 'Enregistrer les modifications'
                                      : 'Ouvrir le lieu de dépôt'}
                            </ParcelButton>
                        </div>
                    </footer>
                </form>
            </DialogContent>
        </Dialog>
    );
}
