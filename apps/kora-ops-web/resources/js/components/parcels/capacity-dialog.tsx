import { CircleAlert, Loader2, Scale, Truck, Weight } from 'lucide-react';
import { useEffect, useState } from 'react';
import {
    ParcelFieldLabel,
    ParcelRequiredNote,
} from '@/components/parcels/field-label';
import { ParcelButton } from '@/components/parcels/parcel-button';
import type {
    CapacityDeparture,
    LaravelValidationErrors,
} from '@/components/parcels/types';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';

export type CapacityPayload = {
    authorized_weight_grams: number;
    empty_weight_grams: number;
    capacity_grams: number;
};

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    departure: CapacityDeparture | null;
    liveDeparture: CapacityDeparture | null;
    busy: boolean;
    generalError: string | null;
    validationErrors: LaravelValidationErrors;
    onSubmit: (payload: CapacityPayload) => Promise<void>;
};

const DEFAULT_AUTHORIZED_GRAMS = 8_000_000;

function firstError(
    errors: LaravelValidationErrors,
    key: string,
): string | undefined {
    return errors[key]?.[0];
}

const numberFr = new Intl.NumberFormat('fr-FR');
const decimalFr = new Intl.NumberFormat('fr-FR', {
    maximumFractionDigits: 1,
});

function formatGrams(value: number | null): string {
    if (value === null) {
        return 'Non renseigné';
    }

    return `${numberFr.format(value)} g`;
}

function formatWeight(value: number): string {
    if (value >= 1_000_000) {
        return `${decimalFr.format(value / 1_000_000)} t`;
    }

    return `${numberFr.format(value / 1000)} kg`;
}

function parseGrams(raw: string): number | null {
    return /^\d+$/.test(raw.trim()) ? Number(raw.trim()) : null;
}

function EstimateRow({
    label,
    value,
    hint,
    tone,
}: {
    label: string;
    value: string;
    hint?: string;
    tone?: 'strong' | 'result' | 'muted';
}) {
    return (
        <div className="flex items-baseline justify-between gap-3 border-t border-border px-3 py-1.5 text-xs first:border-t-0">
            <span className="text-foreground">
                {label}
                {hint && (
                    <small className="block text-[0.625rem] font-medium text-muted-foreground">
                        {hint}
                    </small>
                )}
            </span>
            <span
                className={
                    tone === 'result'
                        ? 'font-mono font-bold whitespace-nowrap text-emerald-700'
                        : tone === 'strong'
                          ? 'font-mono font-bold whitespace-nowrap text-foreground'
                          : tone === 'muted'
                            ? 'font-mono font-semibold whitespace-nowrap text-amber-700'
                            : 'font-mono font-semibold whitespace-nowrap'
                }
            >
                {value}
            </span>
        </div>
    );
}

export function CapacityDialog({
    open,
    onOpenChange,
    departure: initialDeparture,
    liveDeparture,
    busy,
    generalError,
    validationErrors,
    onSubmit,
}: Props) {
    const [authorized, setAuthorized] = useState('');
    const [empty, setEmpty] = useState('');
    const [capacity, setCapacity] = useState('');

    useEffect(() => {
        if (!open) {
            return;
        }

        // eslint-disable-next-line react-hooks/set-state-in-effect
        setAuthorized(
            String(
                initialDeparture?.authorized_weight_grams ??
                    DEFAULT_AUTHORIZED_GRAMS,
            ),
        );
        setEmpty(
            initialDeparture?.empty_weight_grams === null ||
                initialDeparture?.empty_weight_grams === undefined
                ? ''
                : String(initialDeparture.empty_weight_grams),
        );
        setCapacity(
            initialDeparture?.capacity_grams === null ||
                initialDeparture?.capacity_grams === undefined
                ? initialDeparture?.estimated_maximum_grams === null ||
                  initialDeparture?.estimated_maximum_grams === undefined
                    ? ''
                    : String(initialDeparture.estimated_maximum_grams)
                : String(initialDeparture.capacity_grams),
        );
    }, [initialDeparture, open]);

    const departure = liveDeparture ?? initialDeparture;
    const authorizedValue = parseGrams(authorized);
    const emptyValue = empty.trim() === '' ? null : parseGrams(empty);
    const capacityValue = parseGrams(capacity);

    const reserved = departure?.reserved_grams ?? 0;
    const projectedLoad =
        emptyValue === null || departure === null
            ? null
            : emptyValue +
              (departure.passenger_weight_grams ?? 0) +
              (departure.baggage_grams ?? 0) +
              (departure.crew_weight_grams ?? 0) +
              (departure.safety_margin_grams ?? 0);
    const estimatedMax =
        authorizedValue === null || projectedLoad === null
            ? null
            : Math.max(0, authorizedValue - projectedLoad);
    const savedMax = departure?.estimated_maximum_grams ?? null;
    const busChanged =
        departure?.bus_registration !== initialDeparture?.bus_registration;
    const gap =
        departure !== null &&
        departure.capacity_grams !== null &&
        savedMax !== null &&
        departure.capacity_grams > savedMax
            ? departure.capacity_grams - savedMax
            : 0;

    const fieldError =
        capacityValue !== null &&
        estimatedMax !== null &&
        capacityValue > estimatedMax
            ? `La capacité dépasse le maximum estimé de ${formatWeight(estimatedMax)} (${formatGrams(estimatedMax)}).`
            : capacityValue !== null && capacityValue < reserved
              ? `${formatWeight(reserved)} de colis sont déjà affectés : la capacité ne peut pas descendre en dessous.`
              : null;

    const submitDisabled =
        busy ||
        authorizedValue === null ||
        capacityValue === null ||
        emptyValue === null ||
        emptyValue <= 0 ||
        emptyValue >= authorizedValue ||
        busChanged ||
        !['scheduled', 'boarding'].includes(departure?.status ?? '') ||
        fieldError !== null;

    const submit = async () => {
        if (
            submitDisabled ||
            authorizedValue === null ||
            emptyValue === null ||
            capacityValue === null
        ) {
            return;
        }

        await onSubmit({
            authorized_weight_grams: authorizedValue,
            empty_weight_grams: emptyValue,
            capacity_grams: capacityValue,
        });
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[88vh] overflow-y-auto sm:max-w-[38rem]">
                <DialogHeader>
                    <DialogTitle>Capacité Colis du départ</DialogTitle>
                    <DialogDescription>
                        Plafond de charge autorisé, poids du bus à vide et
                        capacité Colis, saisis en grammes.
                    </DialogDescription>
                    <ParcelRequiredNote />
                </DialogHeader>

                {departure && (
                    <div className="grid gap-2 rounded-2xl border border-border bg-muted/25 p-4 text-sm">
                        <div className="flex items-center gap-2">
                            <Truck className="size-4 text-gold" />
                            <strong className="text-foreground">
                                {departure.line_code ?? 'Ligne'} ·{' '}
                                {departure.line_name ?? 'Sans nom'}
                            </strong>
                        </div>
                        <p className="text-xs text-muted-foreground">
                            {new Intl.DateTimeFormat('fr-FR', {
                                dateStyle: 'long',
                                timeStyle: 'short',
                            }).format(new Date(departure.departure_at))}
                            {departure.bus_registration
                                ? ` · ${departure.bus_registration}`
                                : ''}
                        </p>
                    </div>
                )}

                {departure && (
                    <div className="grid gap-1.5">
                        <div className="flex items-center justify-between gap-2 px-1 text-[0.6875rem] font-bold tracking-wide text-muted-foreground uppercase">
                            <span>Estimation de charge</span>
                            <span>pas un relevé certifié</span>
                        </div>
                        <div className="overflow-hidden rounded-xl border border-border">
                            <EstimateRow
                                label="Plafond autorisé de référence"
                                value={formatGrams(
                                    authorizedValue ??
                                        departure.authorized_weight_grams,
                                )}
                            />
                            <EstimateRow
                                label="Poids du bus à vide"
                                value={formatGrams(emptyValue)}
                                hint={departure.bus_registration ?? undefined}
                                tone={emptyValue === null ? 'muted' : undefined}
                            />
                            <EstimateRow
                                label="Passagers retenus pour l’estimation"
                                value={
                                    departure.expected_passengers === null
                                        ? 'Non renseigné'
                                        : `${numberFr.format(departure.estimated_passengers)} sur le tronçon le plus chargé`
                                }
                                hint={
                                    departure.boarded_passengers === null
                                        ? undefined
                                        : `${numberFr.format(departure.expected_passengers)} attendus sur le départ, dont ${numberFr.format(departure.boarded_passengers)} billets validés`
                                }
                            />
                            <EstimateRow
                                label="Poids des passagers"
                                value={formatGrams(
                                    departure.passenger_weight_grams,
                                )}
                            />
                            <EstimateRow
                                label="Bagages passagers"
                                value={formatGrams(departure.baggage_grams)}
                                hint="franchises enregistrées lors de la vente"
                            />
                            <EstimateRow
                                label="Équipage"
                                value={formatGrams(departure.crew_weight_grams)}
                            />
                            <EstimateRow
                                label="Marge de sécurité"
                                value={formatGrams(
                                    departure.safety_margin_grams,
                                )}
                            />
                            <EstimateRow
                                label="Charge totale estimée"
                                value={
                                    projectedLoad === null
                                        ? 'Non calculable'
                                        : formatGrams(projectedLoad)
                                }
                                hint="avant colis, marge incluse"
                                tone={
                                    projectedLoad === null ? 'muted' : 'strong'
                                }
                            />
                            <EstimateRow
                                label="Capacité Colis maximale estimée"
                                value={
                                    estimatedMax === null
                                        ? 'Non calculable'
                                        : formatGrams(estimatedMax)
                                }
                                tone={
                                    estimatedMax === null ? 'muted' : 'result'
                                }
                            />
                        </div>
                        <p className="px-1 text-[0.6875rem] text-muted-foreground">
                            Colis déjà affectés sur ce départ :{' '}
                            {formatGrams(reserved)}.
                        </p>
                    </div>
                )}

                {gap > 0 && (
                    <div className="flex items-start gap-2 rounded-xl border border-amber-500/40 bg-amber-500/10 px-3.5 py-3 text-xs leading-5 font-semibold text-amber-800">
                        <CircleAlert className="mt-0.5 size-4 shrink-0" />
                        <p>
                            Le plafond défini (
                            {formatWeight(departure?.capacity_grams ?? 0)})
                            dépasse le maximum estimé (
                            {formatWeight(savedMax ?? 0)}) de{' '}
                            {formatWeight(gap)}. Le disponible reste borné à{' '}
                            {formatWeight(departure?.available_grams ?? 0)} ;
                            reprenez l’estimation ou abaissez la capacité.
                        </p>
                    </div>
                )}

                <div className="grid gap-4">
                    <div className="field">
                        <ParcelFieldLabel
                            htmlFor="cap-authorized"
                            icon={Scale}
                            required
                            hint="Limite autorisée de référence pour ce départ."
                        >
                            Limite autorisée (grammes)
                        </ParcelFieldLabel>
                        <input
                            id="cap-authorized"
                            type="number"
                            min={0}
                            step={1}
                            value={authorized}
                            onChange={(event) =>
                                setAuthorized(event.target.value)
                            }
                            aria-required="true"
                            className="control"
                        />
                        {authorizedValue !== null && (
                            <p className="mt-1 text-[0.6875rem] text-muted-foreground">
                                soit {formatWeight(authorizedValue)}
                            </p>
                        )}
                        {firstError(
                            validationErrors,
                            'authorized_weight_grams',
                        ) && (
                            <p className="field-error-text">
                                {firstError(
                                    validationErrors,
                                    'authorized_weight_grams',
                                )}
                            </p>
                        )}
                    </div>

                    <div className="field">
                        <ParcelFieldLabel
                            htmlFor="cap-empty"
                            icon={Truck}
                            required
                            hint="Renseignez le poids du véhicule à vide pour calculer la capacité estimée."
                        >
                            Poids du bus à vide (grammes)
                        </ParcelFieldLabel>
                        <input
                            id="cap-empty"
                            type="number"
                            min={1}
                            aria-required="true"
                            step={1}
                            value={empty}
                            onChange={(event) => setEmpty(event.target.value)}
                            className="control"
                        />
                        {emptyValue !== null && (
                            <p className="mt-1 text-[0.6875rem] text-muted-foreground">
                                soit {formatWeight(emptyValue)}
                            </p>
                        )}
                        {firstError(validationErrors, 'empty_weight_grams') && (
                            <p className="field-error-text">
                                {firstError(
                                    validationErrors,
                                    'empty_weight_grams',
                                )}
                            </p>
                        )}
                    </div>

                    <div className="field">
                        <ParcelFieldLabel
                            htmlFor="departure-capacity"
                            icon={Weight}
                            required
                            hint="Plafond Colis fixé par l’exploitant, borné par le maximum estimé et par les colis déjà affectés."
                        >
                            Capacité Colis définie (grammes)
                        </ParcelFieldLabel>
                        <input
                            id="departure-capacity"
                            type="number"
                            min={0}
                            step={1}
                            value={capacity}
                            onChange={(event) =>
                                setCapacity(event.target.value)
                            }
                            aria-required="true"
                            className="control"
                        />
                        {capacityValue !== null && (
                            <p className="mt-1 text-[0.6875rem] text-muted-foreground">
                                soit {formatWeight(capacityValue)}
                            </p>
                        )}
                        {fieldError && (
                            <p className="field-error-text">{fieldError}</p>
                        )}
                        {firstError(validationErrors, 'capacity_grams') && (
                            <p className="field-error-text">
                                {firstError(validationErrors, 'capacity_grams')}
                            </p>
                        )}
                    </div>
                </div>

                {busChanged && (
                    <p role="alert" className="text-xs text-destructive">
                        Le bus a changé. Rouvrez cette fenêtre pour configurer
                        la capacité du nouveau véhicule.
                    </p>
                )}

                {generalError && (
                    <div
                        role="alert"
                        className="rounded-xl border border-destructive/30 bg-destructive/10 px-4 py-3 text-sm text-destructive"
                    >
                        {generalError}
                    </div>
                )}

                <DialogFooter>
                    <ParcelButton
                        type="button"
                        variant="ghost"
                        disabled={
                            busy ||
                            busChanged ||
                            estimatedMax === null ||
                            estimatedMax < reserved
                        }
                        onClick={() =>
                            estimatedMax !== null &&
                            setCapacity(String(estimatedMax))
                        }
                    >
                        Reprendre l’estimation
                    </ParcelButton>

                    <ParcelButton
                        type="button"
                        variant="ghost"
                        onClick={() => onOpenChange(false)}
                        disabled={busy}
                    >
                        Annuler
                    </ParcelButton>
                    <ParcelButton
                        type="button"
                        variant="primary"
                        onClick={() => void submit()}
                        disabled={submitDisabled}
                    >
                        {busy ? (
                            <>
                                <Loader2 className="size-4 animate-spin" />
                                Enregistrement…
                            </>
                        ) : (
                            'Enregistrer la capacité'
                        )}
                    </ParcelButton>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
