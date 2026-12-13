import { Loader2, Truck } from 'lucide-react';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';
import { ParcelButton } from '@/components/parcels/parcel-button';
import type {
    ParcelAssignmentItinerary,
    ParcelAssignmentOptions,
    ParcelAssignmentOptionsResponse,
    ParcelListItem,
} from '@/components/parcels/types';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';

type Props = {
    open: boolean;
    parcel: ParcelListItem | null;
    onOpenChange: (open: boolean) => void;
    onAssigned: () => void;
};

function xsrfToken(): string {
    const value = document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '';

    return decodeURIComponent(value);
}

function responseMessage(payload: unknown, fallback: string): string {
    if (
        payload !== null &&
        typeof payload === 'object' &&
        'message' in payload &&
        typeof payload.message === 'string'
    ) {
        return payload.message;
    }

    return fallback;
}

function formatGrams(value: number | null): string {
    if (value === null) {
        return '—';
    }

    return `${new Intl.NumberFormat('fr-FR').format(value)} g`;
}

function formatDateTime(value: string | null): string {
    if (value === null) {
        return 'Arrivée à confirmer';
    }

    const parsed = new Date(value);

    if (Number.isNaN(parsed.getTime())) {
        return value;
    }

    return new Intl.DateTimeFormat('fr-FR', {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone: 'Africa/Porto-Novo',
    }).format(parsed);
}

function capacityLabel(itinerary: ParcelAssignmentItinerary): string {
    if (itinerary.capacity_status === 'available') {
        return 'Capacité disponible sur chaque tronçon';
    }

    if (itinerary.capacity_status === 'unknown') {
        return 'Capacité à confirmer sur au moins un tronçon';
    }

    return 'Capacité insuffisante sur au moins un tronçon';
}

export function ParcelAssignmentDialog({
    open,
    parcel,
    onOpenChange,
    onAssigned,
}: Props) {
    const [options, setOptions] = useState<ParcelAssignmentOptions | null>(
        null,
    );
    const [selected, setSelected] = useState<string[]>([]);
    const [loading, setLoading] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        if (!open || parcel === null) {
            return;
        }

        let cancelled = false;

        // Reset dialog state when a new parcel is opened; external fetch follows.
        // eslint-disable-next-line react-hooks/set-state-in-effect
        setLoading(true);
        setError(null);
        setOptions(null);
        setSelected([]);

        const load = async () => {
            try {
                const response = await fetch(
                    `/parcels/data/${parcel.uuid}/assignment-options`,
                    {
                        headers: { Accept: 'application/json' },
                        credentials: 'same-origin',
                    },
                );
                const payload = (await response.json().catch(() => null)) as
                    | ParcelAssignmentOptionsResponse
                    | { message?: string }
                    | null;

                if (!response.ok) {
                    throw new Error(
                        responseMessage(
                            payload,
                            'Impossible de charger les départs compatibles.',
                        ),
                    );
                }

                if (cancelled) {
                    return;
                }

                const data = (payload as ParcelAssignmentOptionsResponse).data;
                setOptions(data);
                const current = data.itineraries.find(
                    (itinerary) =>
                        itinerary.itinerary_uuid ===
                        data.current_itinerary_uuid,
                );
                const firstEligible = data.itineraries.find(
                    (itinerary) => itinerary.eligible,
                );
                setSelected(
                    current?.departure_uuids ??
                        firstEligible?.departure_uuids ??
                        [],
                );
            } catch (reason) {
                if (!cancelled) {
                    setError(
                        reason instanceof Error
                            ? reason.message
                            : 'Erreur de chargement des départs.',
                    );
                }
            } finally {
                if (!cancelled) {
                    setLoading(false);
                }
            }
        };

        void load();

        return () => {
            cancelled = true;
        };
    }, [open, parcel]);

    const confirm = async () => {
        if (parcel === null || selected.length === 0) {
            return;
        }

        setSubmitting(true);
        setError(null);

        try {
            const response = await fetch(
                `/parcels/data/${parcel.uuid}/assign`,
                {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-XSRF-TOKEN': xsrfToken(),
                    },
                    body: JSON.stringify({ departure_uuids: selected }),
                },
            );
            const payload = await response.json().catch(() => null);

            if (!response.ok) {
                throw new Error(
                    responseMessage(
                        payload,
                        'Affectation impossible pour ce départ.',
                    ),
                );
            }

            toast.success('Itinéraire du colis confirmé.');
            onOpenChange(false);
            onAssigned();
        } catch (reason) {
            setError(
                reason instanceof Error
                    ? reason.message
                    : 'Erreur lors de l’affectation.',
            );
        } finally {
            setSubmitting(false);
        }
    };

    const selectedItinerary = options?.itineraries.find(
        (itinerary) =>
            itinerary.departure_uuids.join('|') === selected.join('|'),
    );

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[86vh] max-w-2xl overflow-y-auto">
                <DialogHeader>
                    <DialogTitle className="flex items-center gap-2">
                        <Truck className="size-4 text-kora" />
                        Confirmer l’itinéraire du colis
                    </DialogTitle>
                    <DialogDescription>
                        {parcel?.reference ?? '—'} ·{' '}
                        {formatGrams(options?.required_grams ?? null)} à
                        réserver. Choisissez un parcours complet ; chaque
                        tronçon est contrôlé avant confirmation.
                    </DialogDescription>
                </DialogHeader>

                {loading ? (
                    <div className="flex items-center justify-center gap-2 py-10 text-sm text-muted-foreground">
                        <Loader2 className="size-4 animate-spin" />
                        Recherche des itinéraires et capacités…
                    </div>
                ) : error !== null && options === null ? (
                    <div className="rounded-xl border border-destructive/20 bg-destructive/5 px-4 py-3 text-sm text-destructive">
                        {error}
                    </div>
                ) : options === null || options.itineraries.length === 0 ? (
                    <div className="rounded-xl border border-black/[0.06] bg-muted/30 px-4 py-5 text-sm text-muted-foreground">
                        Aucun itinéraire programmé ne relie ces lieux dans la
                        fenêtre de planification.
                    </div>
                ) : (
                    <div className="space-y-2">
                        {options.itineraries.map((itinerary) => (
                            <button
                                key={itinerary.itinerary_uuid}
                                type="button"
                                disabled={!itinerary.eligible}
                                onClick={() =>
                                    setSelected(itinerary.departure_uuids)
                                }
                                className={[
                                    'w-full rounded-xl border px-4 py-3 text-left transition-colors',
                                    itinerary.eligible
                                        ? 'cursor-pointer border-black/[0.08] hover:border-kora/40 hover:bg-kora/[0.03]'
                                        : 'cursor-not-allowed border-black/[0.04] bg-muted/20 opacity-60',
                                    selected.join('|') ===
                                    itinerary.departure_uuids.join('|')
                                        ? 'border-kora/60 bg-kora/[0.05]'
                                        : '',
                                ].join(' ')}
                            >
                                <div className="flex items-start justify-between gap-4">
                                    <strong className="text-sm font-bold text-foreground">
                                        {formatDateTime(itinerary.departure_at)}{' '}
                                        → {formatDateTime(itinerary.arrival_at)}
                                    </strong>
                                    <span className="text-right text-xs text-muted-foreground">
                                        {itinerary.connections_count === 0
                                            ? 'Direct'
                                            : `${itinerary.connections_count} correspondance(s)`}
                                    </span>
                                </div>
                                <ol className="mt-3 space-y-2 border-l-2 border-kora/20 pl-3">
                                    {itinerary.legs.map((leg, index) => (
                                        <li
                                            key={leg.departure_uuid}
                                            className="text-xs text-muted-foreground"
                                        >
                                            <strong className="text-foreground">
                                                {index + 1}.{' '}
                                                {leg.origin_stop.city} →{' '}
                                                {leg.destination_stop.city}
                                            </strong>
                                            <span className="block">
                                                {leg.line_code ??
                                                    leg.line_name ??
                                                    'Ligne'}{' '}
                                                ·{' '}
                                                {formatDateTime(
                                                    leg.departure_at,
                                                )}{' '}
                                                · Capacité{' '}
                                                {leg.capacity_status ===
                                                'available'
                                                    ? formatGrams(
                                                          leg.available_grams,
                                                      )
                                                    : leg.capacity_status ===
                                                        'unknown'
                                                      ? 'à confirmer'
                                                      : 'insuffisante'}
                                            </span>
                                        </li>
                                    ))}
                                </ol>
                                <small className="mt-2 block text-xs text-muted-foreground">
                                    {capacityLabel(itinerary)}
                                    {itinerary.transfer_wait_minutes.length > 0
                                        ? ` · Attente en correspondance : ${itinerary.transfer_wait_minutes.map((minutes) => `${minutes} min`).join(', ')}`
                                        : ''}
                                </small>
                            </button>
                        ))}
                    </div>
                )}

                {error !== null && options !== null && (
                    <div className="rounded-xl border border-destructive/20 bg-destructive/5 px-4 py-3 text-sm text-destructive">
                        {error}
                    </div>
                )}

                {selectedItinerary !== undefined && (
                    <div className="rounded-xl border border-kora/15 bg-kora/[0.04] px-4 py-3 text-xs text-muted-foreground">
                        Le parcours complet est réservé dans une seule
                        opération. Si un tronçon n’a pas de capacité suffisante
                        au moment de la confirmation, aucune partie du parcours
                        ne sera affectée.
                    </div>
                )}

                <DialogFooter>
                    <ParcelButton
                        variant="ghost"
                        onClick={() => onOpenChange(false)}
                    >
                        Annuler
                    </ParcelButton>
                    <ParcelButton
                        variant="primary"
                        disabled={
                            submitting ||
                            loading ||
                            selected.length === 0 ||
                            selectedItinerary?.eligible !== true
                        }
                        onClick={() => void confirm()}
                    >
                        {submitting ? (
                            <Loader2 className="size-3.5 animate-spin" />
                        ) : (
                            <Truck className="size-3.5" />
                        )}
                        Confirmer le parcours
                    </ParcelButton>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
