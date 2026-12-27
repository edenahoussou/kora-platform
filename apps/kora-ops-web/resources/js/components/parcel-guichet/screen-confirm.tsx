import { useState } from 'react';
import {
    describeApiError,
    formatFcfa,
    notifyParcelRecipient,
} from '@/components/parcel-guichet/api';
import { Mi } from '@/components/parcel-guichet/material-icon';
import type {
    ApiItinerary,
    DirectSaleResponse,
} from '@/components/parcel-guichet/types';

type ScreenConfirmProps = {
    result: DirectSaleResponse;
    departure: ApiItinerary | null;
    onNewShipment: () => void;
    showToast: (message: string) => void;
};

export function ScreenConfirm({
    result,
    departure,
    onNewShipment,
    showToast,
}: ScreenConfirmProps) {
    const parcelRef = result.parcel.reference;
    const totalTtc = result.quote.total;
    const method = result.payment.method;
    const change = result.payment.change_amount;
    const weightLabel = (result.parcel.weight_grams / 1000).toLocaleString(
        'fr-FR',
    );
    const routeShort = `${result.parcel.origin_city} → ${result.parcel.destination_city}`;

    const handlePrintReceipt = () => {
        window.open(
            `${result.documents.thermal_receipt_url}?print=1`,
            '_blank',
            'noopener',
        );
    };

    const handlePrintPdf = () => {
        if (result.documents.label_pdf_url) {
            window.open(result.documents.label_pdf_url, '_blank');
        } else {
            showToast('Bordereau PDF indisponible.');
        }
    };

    const [notification, setNotification] = useState<
        'idle' | 'sending' | 'queued' | 'sent'
    >('idle');

    const handleWhatsAppNotify = async () => {
        if (notification !== 'idle') {
            return;
        }

        setNotification('sending');

        try {
            const status = await notifyParcelRecipient(result.parcel.uuid);
            setNotification(status);
            showToast(
                status === 'sent'
                    ? 'Le destinataire a déjà été notifié.'
                    : 'La notification au destinataire est en file d’envoi.',
            );
        } catch (error) {
            setNotification('idle');
            showToast(describeApiError(error));
        }
    };

    return (
        <>
            <div className="flex w-full flex-1 flex-col gap-5 py-6 pb-24">
                <section className="flex flex-col items-start justify-between gap-4 rounded-xl border border-border bg-emerald-600 p-6 text-white lg:flex-row lg:items-center">
                    <div className="flex items-start gap-4">
                        <div className="mt-0.5 flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-white/15">
                            <Mi
                                name="check_circle"
                                fill
                                className="text-[28px] text-white"
                            />
                        </div>
                        <div className="flex flex-col gap-1">
                            <h1 className="text-[22px] leading-[28px] font-bold tracking-tight text-white">
                                Colis {parcelRef} Enregistré &amp; Encaissé avec
                                Succès
                            </h1>
                            <p className="text-[14px] text-white/90">
                                Règlement de{' '}
                                <strong className="font-mono-tabular">
                                    {formatFcfa(totalTtc)}
                                </strong>{' '}
                                en{' '}
                                {method === 'cash' ? 'espèces' : 'Mobile Money'}{' '}
                                validé
                                {method === 'cash' && change > 0 && (
                                    <>
                                        {' '}
                                        (Monnaie rendue :{' '}
                                        <strong className="font-mono-tabular">
                                            {formatFcfa(change)}
                                        </strong>
                                        )
                                    </>
                                )}{' '}
                                ·{' '}
                                {result.parcel.status === 'assigned' &&
                                departure
                                    ? `Affecté au départ ${departure.legs[0]?.line_code ?? ''}`
                                    : result.assignment_warning
                                      ? `Non affecté à un car : ${result.assignment_warning}`
                                      : 'Prêt à expédier'}
                            </p>
                        </div>
                    </div>
                    <button
                        className="flex shrink-0 items-center gap-2 rounded-lg bg-gold px-6 py-3 text-[13px] leading-[18px] font-bold text-kora transition-all duration-150 hover:bg-amber-500 active:scale-95"
                        onClick={onNewShipment}
                        type="button"
                    >
                        <Mi name="add" className="text-[20px]" />
                        <span>+ Nouvel Envoi (Alt+N)</span>
                    </button>
                </section>

                <div className="grid grid-cols-1 items-start gap-5 lg:grid-cols-12">
                    <section className="flex flex-col gap-4 rounded-xl border border-border bg-card p-6 lg:col-span-7">
                        <h2 className="flex items-center gap-2 border-b border-border pb-4 text-[18px] font-semibold text-foreground">
                            <Mi name="description" /> Bordereau d’envoi
                        </h2>
                        <div className="rounded-xl border border-border bg-muted p-4">
                            <p className="text-xl font-bold text-foreground">
                                {routeShort}
                            </p>
                            <p className="mt-1 font-mono text-sm font-semibold text-foreground">
                                {parcelRef}
                            </p>
                            <dl className="mt-4 grid gap-2 text-sm">
                                <div>
                                    <dt className="text-muted-foreground">
                                        Agence / point de dépôt
                                    </dt>
                                    <dd className="font-semibold">
                                        {result.parcel.deposit_hub_name}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground">
                                        Point de retrait
                                    </dt>
                                    <dd className="font-semibold">
                                        {result.parcel.destination_hub_name}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground">
                                        Destinataire
                                    </dt>
                                    <dd className="font-semibold">
                                        {result.parcel.recipient_name}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground">
                                        Poids
                                    </dt>
                                    <dd className="font-semibold">
                                        {weightLabel} kg
                                    </dd>
                                </div>
                            </dl>
                        </div>
                        <p className="text-sm text-muted-foreground">
                            Le PDF A4 contient l’étiquette à coller sur le colis
                            et la souche à conserver à l’agence.
                        </p>
                    </section>

                    <aside className="flex flex-col gap-5 lg:col-span-5">
                        <div className="flex flex-col gap-4 rounded-xl border border-border bg-card p-6">
                            <h2 className="text-[18px] leading-[24px] font-semibold text-foreground">
                                Actions Guichet Immédiates
                            </h2>
                            <div className="flex flex-col gap-2">
                                <button
                                    className="flex w-full items-center justify-between rounded-lg bg-kora px-4 py-3 text-[13px] leading-[18px] font-semibold text-white transition-all duration-150 hover:bg-kora/90 active:scale-95"
                                    onClick={handlePrintReceipt}
                                    type="button"
                                >
                                    <span className="flex items-center gap-2">
                                        <Mi
                                            name="print"
                                            className="text-gold"
                                        />
                                        <span>Imprimer le reçu thermique</span>
                                    </span>
                                    <span className="rounded bg-white/10 px-2 py-0.5 text-[11px]">
                                        80 mm
                                    </span>
                                </button>
                                <button
                                    className="flex w-full items-center justify-between rounded-lg border border-foreground bg-card px-4 py-3 text-[13px] leading-[18px] font-semibold text-foreground transition-all duration-150 hover:bg-muted active:scale-95"
                                    onClick={handlePrintPdf}
                                    type="button"
                                >
                                    <span className="flex items-center gap-2">
                                        <Mi name="receipt_long" />
                                        <span>
                                            Télécharger le bordereau PDF
                                        </span>
                                    </span>
                                    <span className="text-[11px] text-muted-foreground">
                                        A4 · 2 volets
                                    </span>
                                </button>
                                <button
                                    className="flex w-full items-center justify-between rounded-lg bg-emerald-600 px-4 py-3 text-[13px] leading-[18px] font-semibold text-white transition-all duration-150 hover:opacity-95 active:scale-95"
                                    disabled={notification !== 'idle'}
                                    onClick={handleWhatsAppNotify}
                                    type="button"
                                >
                                    <span className="flex items-center gap-2">
                                        <Mi name="chat" />
                                        <span>
                                            {notification === 'idle'
                                                ? 'Notifier par WhatsApp au destinataire'
                                                : notification === 'sending'
                                                  ? 'Mise en file…'
                                                  : notification === 'queued'
                                                    ? 'Notification en file d’envoi'
                                                    : 'Destinataire notifié'}
                                        </span>
                                    </span>
                                    <Mi name="send" className="text-[18px]" />
                                </button>
                            </div>
                        </div>

                        <div className="flex flex-col gap-2 rounded-xl border border-border bg-card p-6">
                            <h2 className="text-[18px] leading-[24px] font-semibold text-foreground">
                                Suivi du colis
                            </h2>
                            <a
                                className="text-sm font-semibold break-all text-digital underline"
                                href={result.documents.tracking_url}
                                target="_blank"
                                rel="noreferrer"
                            >
                                {result.documents.tracking_url}
                            </a>
                        </div>
                    </aside>
                </div>
            </div>
            <footer className="sticky bottom-0 z-20 mt-auto border-t border-border bg-card">
                <div className="flex h-16 w-full items-center justify-between">
                    <div className="flex items-center gap-2 text-[14px] text-muted-foreground">
                        <span className="h-2.5 w-2.5 rounded-full bg-emerald-600" />
                        <span>
                            Enregistrement terminé · Colis prêt pour
                            acheminement
                        </span>
                    </div>
                    <button
                        className="flex items-center gap-2 rounded-lg bg-gold px-6 py-2.5 text-[13px] leading-[18px] font-bold text-kora transition-all duration-150 hover:bg-amber-500 active:scale-95"
                        onClick={onNewShipment}
                        type="button"
                    >
                        <span>Client Suivant / Nouvel Envoi (Alt+N) →</span>
                    </button>
                </div>
            </footer>
        </>
    );
}
