import {
    ArrowDownLeft,
    ArrowRight,
    ArrowUpRight,
    Clock3,
    FileCheck2,
    MapPin,
    Package,
    Phone,
    Route,
    ScanLine,
    TriangleAlert,
    Truck,
    UserRound,
} from 'lucide-react';
import { QRCodeSVG } from 'qrcode.react';
import { useEffect, useState } from 'react';
import { KoraStatusBadge } from '@/components/kora-status-badge';
import { ParcelTrackingPanel } from '@/components/parcels/parcel-tracking-panel';
import {
    parcelStatusLabel,
    parcelStatusTone,
} from '@/components/parcels/status';
import type { ParcelListItem } from '@/components/parcels/types';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetTitle,
} from '@/components/ui/sheet';
import {
    show as detailRoute,
    tracking as trackingRoute,
} from '@/routes/parcels/data';
import { print as handoffProofRoute } from '@/routes/parcels/handoff';
import type {
    ParcelTracking,
    ParcelTrackingResponse,
} from '@/types/parcel-tracking';

type Props = {
    parcel: ParcelListItem | null;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    onCloseAutoFocus: (event: Event) => void;
};

export function ParcelDetailDrawer({
    parcel,
    open,
    onOpenChange,
    onCloseAutoFocus,
}: Props) {
    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent
                side="right"
                className="w-[calc(100%-1rem)] gap-0 data-[state=closed]:duration-250 data-[state=closed]:ease-in data-[state=open]:duration-300 data-[state=open]:ease-out motion-reduce:data-[state=closed]:animate-none motion-reduce:data-[state=open]:animate-none sm:w-[calc(100%-2rem)] sm:max-w-[45rem] [&>button]:top-4 [&>button]:right-4 [&>button]:grid [&>button]:size-8 [&>button]:place-items-center"
                overlayClassName="bg-kora/35 data-[state=closed]:duration-250 data-[state=open]:duration-300 motion-reduce:data-[state=closed]:animate-none motion-reduce:data-[state=open]:animate-none"
                onOpenAutoFocus={(event) => {
                    const title =
                        event.target instanceof HTMLElement
                            ? event.target.querySelector<HTMLElement>(
                                  '[data-slot="sheet-title"]',
                              )
                            : null;

                    if (title) {
                        event.preventDefault();
                        title.focus({ preventScroll: true });
                    }
                }}
                onCloseAutoFocus={onCloseAutoFocus}
            >
                {parcel && (
                    <ParcelDetails
                        key={parcel.uuid}
                        parcel={parcel}
                        open={open}
                    />
                )}
            </SheetContent>
        </Sheet>
    );
}

function formatGrams(value: number | null): string {
    if (value === null) {
        return '—';
    }

    return `${new Intl.NumberFormat('fr-FR').format(value)} g`;
}

function formatAmount(value: number, currency: string): string {
    return `${new Intl.NumberFormat('fr-FR').format(value)} ${currency}`;
}

function formatDateTime(value: string | null): string {
    if (value === null) {
        return '—';
    }

    return new Intl.DateTimeFormat('fr-FR', {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone: 'Africa/Porto-Novo',
    }).format(new Date(value));
}

type TrackingState = {
    key: string;
    data: ParcelTracking | null;
    error: string | null;
};

type Contacts = { sender_phone: string | null; recipient_phone: string | null };

function ParcelDetails({
    parcel,
    open,
}: {
    parcel: ParcelListItem;
    open: boolean;
}) {
    const [retryNonce, setRetryNonce] = useState(0);
    const [trackingState, setTrackingState] = useState<TrackingState | null>(
        null,
    );
    const [contacts, setContacts] = useState<Contacts | null>();
    const [contactError, setContactError] = useState(false);

    const parcelUuid = parcel.uuid;
    const trackingKey = `${parcelUuid}:${retryNonce}`;
    const currentState =
        trackingState?.key === trackingKey ? trackingState : null;
    const tracking = currentState?.data ?? null;
    const trackingLoading = currentState === null;
    const trackingError = currentState?.error ?? null;

    useEffect(() => {
        if (!open) {
            return;
        }

        const controller = new AbortController();
        fetch(detailRoute.url(parcelUuid), {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
            signal: controller.signal,
        })
            .then(async (response) => {
                if (!response.ok) {
                    throw new Error(
                        'Les numéros de téléphone sont indisponibles.',
                    );
                }

                const payload = (await response.json()) as {
                    contacts: Contacts | null;
                };

                if (!controller.signal.aborted) {
                    setContacts(payload.contacts ?? null);
                    setContactError(false);
                }
            })
            .catch(() => {
                if (!controller.signal.aborted) {
                    setContactError(true);
                }
            });

        return () => controller.abort();
    }, [open, parcelUuid]);

    useEffect(() => {
        if (!open) {
            return;
        }

        const controller = new AbortController();
        const requestKey = trackingKey;

        fetch(trackingRoute.url(parcelUuid), {
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            signal: controller.signal,
        })
            .then(async (response) => {
                if (!response.ok) {
                    throw new Error(
                        response.status === 403
                            ? 'Droits insuffisants pour consulter le suivi de ce colis.'
                            : 'Le suivi du colis est momentanément indisponible.',
                    );
                }

                const payload =
                    (await response.json()) as ParcelTrackingResponse;

                if (!controller.signal.aborted) {
                    setTrackingState({
                        key: requestKey,
                        data: payload.data,
                        error: null,
                    });
                }
            })
            .catch((reason: unknown) => {
                if (controller.signal.aborted) {
                    return;
                }

                setTrackingState({
                    key: requestKey,
                    data: null,
                    error:
                        reason instanceof Error
                            ? reason.message
                            : 'Le suivi du colis est momentanément indisponible.',
                });
            });

        return () => controller.abort();
    }, [open, parcelUuid, trackingKey]);

    const deposit =
        parcel.deposit_hub?.name ??
        parcel.selling_agency?.name ??
        parcel.origin;
    const pickup = parcel.destination_hub?.name ?? parcel.destination;
    const handoff = parcel.handoff;

    return (
        <>
            <header className="shrink-0 border-b border-border bg-card px-4 py-4 sm:px-6">
                <div className="flex items-start gap-3 pr-9">
                    <span className="grid size-9 shrink-0 place-items-center rounded-xl bg-gold/15 text-kora dark:text-gold">
                        <Package aria-hidden="true" className="size-4.5" />
                    </span>
                    <div className="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1.5 pt-1">
                        <SheetTitle
                            tabIndex={-1}
                            className="min-w-0 text-lg font-extrabold tracking-tight wrap-anywhere tabular-nums sm:text-xl"
                        >
                            Colis {parcel.reference}
                        </SheetTitle>
                        <KoraStatusBadge
                            label={parcelStatusLabel(parcel.status)}
                            tone={parcelStatusTone(parcel.status)}
                        />
                    </div>
                </div>
                <SheetDescription className="sr-only">
                    Informations et suivi du colis {parcel.reference}
                </SheetDescription>
                <div className="mt-3 flex flex-wrap items-center gap-x-2 gap-y-1 rounded-lg border border-border bg-background/70 px-3 py-2 text-xs font-semibold text-foreground">
                    <Route
                        aria-hidden="true"
                        className="size-4 shrink-0 text-muted-foreground"
                    />
                    <span>{parcel.origin ?? '—'}</span>
                    <ArrowRight
                        aria-hidden="true"
                        className="size-4 shrink-0 text-gold"
                    />
                    <span>{parcel.destination ?? '—'}</span>
                    {parcel.eta && (
                        <span className="inline-flex flex-wrap items-center gap-1.5 text-muted-foreground sm:ml-auto">
                            <Clock3 aria-hidden="true" className="size-3.5" />
                            Arrivée estimée {formatDateTime(parcel.eta)}
                        </span>
                    )}
                </div>
            </header>

            <div className="min-h-0 flex-1 overflow-y-auto overscroll-contain px-4 pt-4 pb-6 motion-safe:animate-in motion-safe:duration-300 motion-safe:fade-in-0 motion-safe:slide-in-from-bottom-1 sm:px-6">
                {parcel.incident_open && (
                    <div className="mb-5 flex items-center gap-2 rounded-lg border border-destructive/25 bg-destructive/10 px-3 py-2.5 text-sm text-destructive">
                        <TriangleAlert
                            aria-hidden="true"
                            className="size-4 shrink-0"
                        />
                        Un incident est ouvert sur ce colis.
                    </div>
                )}

                <section aria-label="Contacts du colis" className="mb-4">
                    <h3 className="mb-2 flex items-center gap-2 text-sm font-bold">
                        <UserRound
                            aria-hidden="true"
                            className="size-4 text-muted-foreground"
                        />
                        Contacts
                    </h3>
                    <div className="grid gap-2 min-[480px]:grid-cols-2">
                        <Contact
                            role="sender"
                            name={parcel.sender_name}
                            phone={contacts?.sender_phone}
                        />
                        <Contact
                            role="recipient"
                            name={parcel.recipient_name}
                            phone={contacts?.recipient_phone}
                        />
                    </div>
                    {contactError ? (
                        <p
                            className="mt-2 text-xs text-muted-foreground"
                            role="status"
                        >
                            Les numéros de téléphone sont indisponibles.
                        </p>
                    ) : (
                        contacts === undefined && (
                            <p
                                className="mt-2 text-xs text-muted-foreground"
                                role="status"
                            >
                                Chargement des numéros de téléphone…
                            </p>
                        )
                    )}
                </section>

                <div className="grid min-w-0 gap-x-5 gap-y-4 min-[640px]:grid-cols-2">
                    <section aria-label="Personnes et lieux">
                        <h3 className="flex items-center gap-2 text-sm font-bold">
                            <MapPin
                                aria-hidden="true"
                                className="size-4 text-muted-foreground"
                            />
                            Dépôt et retrait
                        </h3>
                        <dl className="mt-2 divide-y divide-border border-y border-border">
                            <DetailRow label="Point de dépôt" value={deposit} />
                            <DetailRow
                                label="Point de retrait"
                                value={pickup}
                            />
                        </dl>
                    </section>

                    <section aria-label="Caractéristiques du colis">
                        <h3 className="flex items-center gap-2 text-sm font-bold">
                            <Package
                                aria-hidden="true"
                                className="size-4 text-muted-foreground"
                            />
                            Caractéristiques du colis
                        </h3>
                        <dl className="mt-2 divide-y divide-border border-y border-border">
                            <DetailRow
                                label="Contenu déclaré"
                                value={parcel.contents}
                            />
                            <DetailRow
                                label="Poids pesé / déclaré"
                                value={`${formatGrams(parcel.weight_grams)} / ${formatGrams(parcel.declared_grams)}`}
                            />
                            <DetailRow
                                label="Montant TTC"
                                value={
                                    parcel.quote === null
                                        ? 'Calculé à la pesée'
                                        : formatAmount(
                                              parcel.quote.total,
                                              parcel.quote.currency,
                                          )
                                }
                            />
                            <DetailRow
                                label="Dernière mise à jour"
                                value={formatDateTime(
                                    parcel.tracking_updated_at ??
                                        parcel.updated_at,
                                )}
                            />
                            {parcel.inspection?.state === 'refused' && (
                                <DetailRow
                                    label="Motif du refus"
                                    value={parcel.inspection.refusal_reason}
                                />
                            )}
                        </dl>
                    </section>

                    <section
                        aria-label="Transport et retrait"
                        className="min-w-0 min-[640px]:col-span-2"
                    >
                        <h3 className="flex items-center gap-2 text-sm font-bold">
                            <Truck
                                aria-hidden="true"
                                className="size-4 text-muted-foreground"
                            />
                            Transport et remise
                        </h3>
                        <dl className="mt-2 grid min-w-0 gap-x-5 border-t border-border min-[640px]:grid-cols-2">
                            <DetailRow
                                className="border-b border-border"
                                label="Départ"
                                value={
                                    parcel.departure_uuid
                                        ? 'Affecté'
                                        : 'Non affecté'
                                }
                            />
                            {parcel.withdraw_by && (
                                <DetailRow
                                    className="border-b border-border"
                                    label="Retrait avant"
                                    value={formatDateTime(parcel.withdraw_by)}
                                />
                            )}
                            {handoff?.received_at && (
                                <DetailRow
                                    className="border-b border-border"
                                    label="Réception physique"
                                    value={[
                                        formatDateTime(handoff.received_at),
                                        handoff.received_by,
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                />
                            )}
                            {handoff?.delivered_at && (
                                <DetailRow
                                    className="border-b border-border"
                                    label="Remise"
                                    value={[
                                        formatDateTime(handoff.delivered_at),
                                        handoff.method === 'identity'
                                            ? 'Pièce d’identité'
                                            : handoff.method === 'code'
                                              ? 'Code de retrait'
                                              : null,
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                />
                            )}
                        </dl>
                        {parcel.assigned_departures &&
                            parcel.assigned_departures.length > 0 && (
                                <ol
                                    aria-label="Étapes du transport"
                                    className="mt-2 grid gap-1.5 text-xs"
                                >
                                    {parcel.assigned_departures.map(
                                        (leg, index) => (
                                            <li
                                                key={`${leg.departure_uuid ?? 'leg'}-${index}`}
                                                className="flex flex-wrap items-center gap-1 rounded-md bg-muted/50 px-2.5 py-2"
                                            >
                                                <Route
                                                    aria-hidden="true"
                                                    className="mr-1 size-3.5 shrink-0 text-muted-foreground"
                                                />
                                                <span className="font-medium">
                                                    {leg.origin_city ?? 'Arrêt'}{' '}
                                                    →{' '}
                                                    {leg.destination_city ??
                                                        'Arrêt'}
                                                </span>
                                                {leg.line_code && (
                                                    <span className="text-muted-foreground">
                                                        {' '}
                                                        · {leg.line_code}
                                                    </span>
                                                )}
                                            </li>
                                        ),
                                    )}
                                </ol>
                            )}
                        {parcel.can_print_handoff_proof && (
                            <a
                                href={handoffProofRoute.url(parcel.uuid)}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="btn btn-ghost btn-sm mt-3"
                            >
                                <FileCheck2
                                    aria-hidden="true"
                                    className="size-4"
                                />
                                Preuve de remise
                            </a>
                        )}
                    </section>
                </div>

                <section
                    aria-labelledby="parcel-detail-tracking-title"
                    className="mt-4 min-w-0 border-t border-border"
                >
                    <div className="mb-3 flex flex-wrap items-center justify-between gap-3">
                        <h3
                            id="parcel-detail-tracking-title"
                            className="flex items-center gap-2 py-3 text-sm font-bold"
                        >
                            <ScanLine
                                aria-hidden="true"
                                className="size-4 text-muted-foreground"
                            />
                            Suivi du colis
                        </h3>
                        {parcel.qr_payload && (
                            <div className="flex items-center gap-2 text-sm font-medium text-muted-foreground">
                                <QRCodeSVG
                                    value={parcel.qr_payload}
                                    size={88}
                                    bgColor="#ffffff"
                                    fgColor="#001D4E"
                                    level="M"
                                    marginSize={4}
                                    aria-hidden="true"
                                />
                                <span>QR de suivi</span>
                            </div>
                        )}
                    </div>
                    <ParcelTrackingPanel
                        tracking={tracking}
                        loading={trackingLoading}
                        error={trackingError}
                        onRetry={() => setRetryNonce((value) => value + 1)}
                    />
                </section>
            </div>
        </>
    );
}

function Contact({
    role,
    name,
    phone,
}: {
    role: 'sender' | 'recipient';
    name: string;
    phone?: string | null;
}) {
    const isSender = role === 'sender';
    const label = isSender ? 'Expéditeur' : 'Destinataire';
    const Icon = isSender ? ArrowUpRight : ArrowDownLeft;

    return (
        <div
            className={`flex min-w-0 items-start gap-2.5 rounded-lg border px-3 py-2.5 ${
                isSender
                    ? 'border-digital/25 bg-digital/10 dark:bg-digital/15'
                    : 'border-gold/35 bg-gold/15 dark:bg-gold/12'
            }`}
        >
            <span
                className={`grid size-7 shrink-0 place-items-center rounded-md ${
                    isSender
                        ? 'bg-digital/15 text-digital dark:text-blue-200'
                        : 'bg-gold/25 text-amber-900 dark:text-amber-200'
                }`}
            >
                <Icon aria-hidden="true" className="size-4" />
            </span>
            <div className="min-w-0">
                <p className="text-xs font-medium text-muted-foreground">
                    {label}
                </p>
                <p className="mt-0.5 text-sm font-semibold wrap-anywhere">
                    {name}
                </p>
                {phone && (
                    <a
                        href={`tel:${phone.replace(/[^\d+]/g, '')}`}
                        aria-label={`Appeler : ${label.toLowerCase()}, ${phone}`}
                        className="mt-1 inline-flex max-w-full items-center gap-1.5 rounded text-xs font-medium text-foreground tabular-nums transition-colors hover:underline focus-visible:ring-2 focus-visible:ring-ring"
                    >
                        <Phone aria-hidden="true" className="size-3 shrink-0" />
                        <span className="wrap-anywhere">{phone}</span>
                    </a>
                )}
            </div>
        </div>
    );
}

function DetailRow({
    label,
    value,
    className,
}: {
    label: string;
    value: string | null;
    className?: string;
}) {
    return (
        <div
            className={`grid min-w-0 grid-cols-[minmax(0,2fr)_minmax(0,3fr)] items-baseline gap-2 py-2 text-xs ${className ?? ''}`}
        >
            <dt className="text-muted-foreground">{label}</dt>
            <dd className="font-semibold wrap-anywhere tabular-nums">
                {value || '—'}
            </dd>
        </div>
    );
}
