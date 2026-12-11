import { useMemo } from 'react';
import { Mi } from '@/components/parcel-mock/material-icon';
import {
    formatFcfa,
    formatFcfaShort,
    NATURE_LABELS,
} from '@/components/parcel-mock/mock-data';
import type {
    MockDeparture,
    MockDestination,
    MockQuote,
    PaymentMethod,
} from '@/components/parcel-mock/mock-data';
import type { DetailsState } from '@/components/parcel-mock/screen-details';

type ScreenConfirmProps = {
    parcelRef: string;
    destination: MockDestination;
    departure: MockDeparture | null;
    details: DetailsState;
    pickupPointLabel: string;
    quote: MockQuote;
    method: PaymentMethod;
    tendered: number;
    onNewShipment: () => void;
    showToast: (message: string) => void;
};

const METHOD_LABELS: Record<PaymentMethod, string> = {
    cash: 'ESPÈCES',
    momo: 'MOBILE MONEY',
    b2b: 'COMPTE B2B',
    wallet: 'KORA WALLET',
};

const QR_PATTERN = [
    1, 1, 1, 0, 1, 0, 1, 1, 1, 1, 0, 1, 1, 0, 1, 1, 0, 1, 1, 1, 1, 0, 1, 0, 1,
    1, 1, 0, 1, 0, 1, 1, 0, 0, 0, 1, 1, 0, 1, 0, 0, 1, 1, 0, 1, 0, 1, 0, 1, 0,
    1, 0, 1, 1, 0, 1, 1, 1, 0, 1, 0, 1, 0, 1, 0, 0, 1, 0, 0, 1, 1, 1, 1, 0, 1,
    0, 1, 1, 1,
];

function QrMatrix({ seed }: { seed: number }) {
    const cells = useMemo(
        () =>
            QR_PATTERN.map((v, i) =>
                (v + ((i * seed) % 7)) % 2 === 0 ? 0 : 1,
            ),
        [seed],
    );

    return (
        <div className="qr-matrix h-full w-full">
            {cells.map((filled, i) => (
                <div
                    key={i}
                    className={`qr-cell ${filled ? 'bg-graphite' : 'bg-white'}`}
                />
            ))}
        </div>
    );
}

export function ScreenConfirm({
    parcelRef,
    destination,
    departure,
    details,
    pickupPointLabel,
    quote,
    method,
    tendered,
    onNewShipment,
    showToast,
}: ScreenConfirmProps) {
    const change = tendered - quote.ttc;
    const weightLabel = details.weight.toString().replace('.', ',');
    const routeShort = `COTONOU (CTN) → ${destination.city.toUpperCase()} (${
        destination.id === 'pku' ? 'PKU' : destination.id.toUpperCase()
    })`;

    return (
        <>
            <div className="flex w-full flex-1 flex-col gap-5 py-6 pb-24">
                <section className="flex flex-col items-start justify-between gap-4 rounded-xl border border-pg-line bg-pg-ok p-6 text-white lg:flex-row lg:items-center">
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
                                    {formatFcfa(quote.ttc)}
                                </strong>{' '}
                                en {METHOD_LABELS[method]} validé
                                {method === 'cash' && (
                                    <>
                                        {' '}
                                        (Monnaie rendue :{' '}
                                        <strong className="font-mono-tabular">
                                            {formatFcfa(change)}
                                        </strong>
                                        )
                                    </>
                                )}{' '}
                                · Facture certifiée e-MECeF DGI (simulation) ·
                                Affecté au départ{' '}
                                <strong className="font-mono-tabular">
                                    {departure?.time ?? 'prochain car'}
                                    {departure ? ` (Bus ${departure.bus})` : ''}
                                </strong>
                            </p>
                        </div>
                    </div>
                    <button
                        className="flex shrink-0 items-center gap-2 rounded-lg bg-gold px-6 py-3 text-[13px] leading-[18px] font-bold text-kora transition-all duration-150 hover:bg-pg-golddeep active:scale-95"
                        onClick={onNewShipment}
                        type="button"
                    >
                        <Mi name="add" className="text-[20px]" />
                        <span>+ Nouvel Envoi (Alt+N)</span>
                    </button>
                </section>

                <div className="grid grid-cols-1 items-start gap-5 lg:grid-cols-12">
                    <section className="flex flex-col gap-4 rounded-xl border border-pg-line bg-white p-6 lg:col-span-7">
                        <div className="flex flex-wrap items-center justify-between gap-2 border-b border-pg-line pb-4">
                            <div className="flex items-center gap-2">
                                <Mi name="qr_code_2" className="text-kora" />
                                <h2 className="text-[18px] leading-[24px] font-semibold text-kora">
                                    Étiquette Thermique Autocollante (Format 100
                                    × 150 mm)
                                </h2>
                            </div>
                            <button
                                className="flex items-center gap-1 rounded-lg border border-pg-line bg-pg-mid px-4 py-2 text-[13px] leading-[18px] font-semibold text-kora transition-all duration-150 hover:bg-pg-high active:scale-95"
                                onClick={() =>
                                    showToast(
                                        'Impression simulée : Étiquette Thermique 100×150 mm.',
                                    )
                                }
                                type="button"
                            >
                                <Mi name="print" className="text-[18px]" />
                                <span>Imprimer (Alt+P)</span>
                            </button>
                        </div>
                        <div className="flex justify-center rounded-xl bg-pg-low p-6">
                            <div className="font-mono-tabular flex w-full max-w-[540px] flex-col gap-4 rounded-lg border-2 border-graphite bg-white p-6 text-graphite">
                                <div className="flex items-center justify-between border-b-2 border-graphite pb-2">
                                    <span className="text-[11px] font-bold tracking-wider">
                                        KORA EXPRESS · SERVICE COLIS INTERURBAIN
                                        · DIRECT
                                    </span>
                                    <span className="rounded-sm bg-graphite px-2 py-0.5 text-[11px] font-bold text-white">
                                        100×150
                                    </span>
                                </div>
                                <div className="border-b-2 border-graphite pb-4">
                                    <div className="text-[28px] leading-[34px] font-extrabold tracking-tight text-graphite">
                                        {routeShort}
                                    </div>
                                    <div className="mt-1 text-[14px] font-semibold text-graphite">
                                        {pickupPointLabel}
                                    </div>
                                </div>
                                <div className="grid grid-cols-1 items-center gap-4 border-b-2 border-graphite pb-4 sm:grid-cols-12">
                                    <div className="flex flex-col items-center justify-center rounded border border-graphite p-2 sm:col-span-5">
                                        <div className="h-28 w-28 border border-graphite bg-white p-1.5">
                                            <QrMatrix seed={7} />
                                        </div>
                                        <span className="mt-2 text-center text-[10px] font-bold tracking-tight">
                                            SCANNER POUR ÉMARGER P501
                                        </span>
                                        <span className="text-center text-[9px] text-pg-ink">
                                            Ed25519 signature payload (fictif)
                                        </span>
                                    </div>
                                    <div className="flex flex-col gap-2 sm:col-span-7">
                                        <span className="text-[11px] font-bold text-pg-ink">
                                            RÉFÉRENCE DE SUIVI
                                        </span>
                                        <div className="rounded border border-graphite bg-pg-low p-2">
                                            <div className="text-[18px] leading-[24px] font-extrabold tracking-tight text-graphite">
                                                N° SUIVI : {parcelRef}
                                            </div>
                                        </div>
                                        <div className="mt-1 flex items-center gap-1">
                                            <span className="rounded-sm bg-graphite px-2 py-0.5 text-[11px] font-bold text-white">
                                                {NATURE_LABELS[
                                                    details.nature
                                                ].toUpperCase()}
                                            </span>
                                            <span className="rounded-sm border border-graphite px-2 py-0.5 text-[11px] font-bold text-graphite">
                                                {weightLabel} KG
                                            </span>
                                        </div>
                                    </div>
                                </div>
                                <div className="flex flex-col gap-1 border-b-2 border-graphite pb-4 text-[12px]">
                                    <div>
                                        <strong>Expéditeur :</strong>{' '}
                                        {details.senderName} (
                                        {details.senderPhone})
                                    </div>
                                    <div>
                                        <strong>Destinataire :</strong>{' '}
                                        {details.recipientName} (
                                        {details.recipientPhone})
                                    </div>
                                </div>
                                <div className="text-[12px] leading-relaxed text-graphite">
                                    <strong>Poids Réel :</strong> {weightLabel}{' '}
                                    kg · <strong>Nature :</strong>{' '}
                                    {NATURE_LABELS[details.nature]} ·{' '}
                                    <strong>Car :</strong>{' '}
                                    {departure
                                        ? `Bus ${departure.bus} (Départ ${departure.time})`
                                        : 'Dépôt libre'}{' '}
                                    · <strong>Guichetier :</strong> Eden A.
                                </div>
                            </div>
                        </div>
                    </section>

                    <aside className="flex flex-col gap-5 lg:col-span-5">
                        <div className="flex flex-col gap-4 rounded-xl border border-pg-line bg-white p-6">
                            <h2 className="text-[18px] leading-[24px] font-semibold text-kora">
                                Actions Guichet Immédiates
                            </h2>
                            <div className="flex flex-col gap-2">
                                <button
                                    className="flex w-full items-center justify-between rounded-lg bg-kora px-4 py-3 text-[13px] leading-[18px] font-semibold text-white transition-all duration-150 hover:bg-[#00255f] active:scale-95"
                                    onClick={() =>
                                        showToast(
                                            'Impression simulée : Étiquette Thermique.',
                                        )
                                    }
                                    type="button"
                                >
                                    <span className="flex items-center gap-2">
                                        <Mi
                                            name="print"
                                            className="text-gold"
                                        />
                                        <span>
                                            Imprimer l&apos;étiquette thermique
                                            (Alt+P)
                                        </span>
                                    </span>
                                    <span className="rounded bg-white/10 px-2 py-0.5 text-[11px]">
                                        100×150
                                    </span>
                                </button>
                                <button
                                    className="flex w-full items-center justify-between rounded-lg border border-kora bg-white px-4 py-3 text-[13px] leading-[18px] font-semibold text-kora transition-all duration-150 hover:bg-pg-low active:scale-95"
                                    onClick={() =>
                                        showToast(
                                            'Impression simulée : Reçu Client e-MECeF.',
                                        )
                                    }
                                    type="button"
                                >
                                    <span className="flex items-center gap-2">
                                        <Mi name="receipt_long" />
                                        <span>
                                            Imprimer le reçu client e-MECeF
                                        </span>
                                    </span>
                                    <span className="text-[11px] text-pg-ink">
                                        80 mm
                                    </span>
                                </button>
                                <button
                                    className="flex w-full items-center justify-between rounded-lg bg-pg-ok px-4 py-3 text-[13px] leading-[18px] font-semibold text-white transition-all duration-150 hover:opacity-95 active:scale-95"
                                    onClick={() =>
                                        showToast(
                                            `Notification WhatsApp simulée vers ${details.recipientPhone}.`,
                                        )
                                    }
                                    type="button"
                                >
                                    <span className="flex items-center gap-2">
                                        <Mi name="chat" />
                                        <span>
                                            Notifier par WhatsApp au
                                            destinataire
                                        </span>
                                    </span>
                                    <Mi
                                        name="open_in_new"
                                        className="text-[18px]"
                                    />
                                </button>
                            </div>
                        </div>

                        <div className="flex flex-col gap-4 rounded-xl border border-pg-line bg-white p-6">
                            <div className="flex items-center justify-between">
                                <h2 className="text-[18px] leading-[24px] font-semibold text-kora">
                                    Aperçu Facture / Reçu e-MECeF (DGI Bénin)
                                </h2>
                                <span className="rounded-full bg-pg-ok/10 px-2.5 py-0.5 text-[11px] font-bold text-pg-ok">
                                    SIMULÉ
                                </span>
                            </div>
                            <div className="font-mono-tabular flex flex-col gap-1 rounded-lg border border-pg-line bg-pg-low p-4 text-[12px] text-graphite">
                                <div className="border-b border-dashed border-[#c5c6d0] pb-1 text-center font-bold">
                                    KORA EXPRESS LOGISTIQUE SAS · IFU
                                    3201948291048
                                </div>
                                <div className="flex justify-between pt-1">
                                    <span className="text-pg-ink">
                                        Facture Fiscale N° :
                                    </span>
                                    <span className="font-semibold">
                                        MECeF-20261211-88492
                                    </span>
                                </div>
                                <div className="flex justify-between">
                                    <span className="text-pg-ink">
                                        Code NIM :
                                    </span>
                                    <span className="font-semibold">
                                        2026-MC-BJ-991823
                                    </span>
                                </div>
                                <div className="my-1 border-t border-dashed border-[#c5c6d0]" />
                                <div className="flex justify-between font-bold text-kora">
                                    <span>Total TTC :</span>
                                    <span>
                                        {formatFcfa(quote.ttc)} (TVA 18% :{' '}
                                        {formatFcfa(quote.vat)})
                                    </span>
                                </div>
                                <div className="flex justify-between">
                                    <span className="text-pg-ink">
                                        Paiement :
                                    </span>
                                    <span>
                                        {METHOD_LABELS[method]}
                                        {method === 'cash'
                                            ? ` (Reçu ${formatFcfaShort(tendered)} / Rendu ${formatFcfaShort(change)})`
                                            : ''}
                                    </span>
                                </div>
                                <div className="mt-1 flex items-center justify-between border-t border-dashed border-[#c5c6d0] pt-1">
                                    <span className="text-[11px] text-pg-ink">
                                        Validation e-MECeF QR (illustratif)
                                    </span>
                                    <div className="h-10 w-10 border border-graphite bg-white p-0.5">
                                        <QrMatrix seed={3} />
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div className="flex flex-col gap-2 rounded-xl border border-pg-line bg-white p-6">
                            <h2 className="text-[18px] leading-[24px] font-semibold text-kora">
                                Récépissé Numérique &amp; Suivi Public
                            </h2>
                            <div className="flex items-center justify-between gap-2 rounded-lg border border-pg-line bg-pg-low px-4 py-2">
                                <span className="font-mono-tabular truncate text-[12px] font-semibold text-digital">
                                    kora.express/track/{parcelRef}
                                </span>
                                <button
                                    className="rounded p-1.5 text-kora transition-all duration-150 hover:bg-pg-mid active:scale-95"
                                    onClick={() => {
                                        void navigator.clipboard
                                            ?.writeText(
                                                `kora.express/track/${parcelRef}`,
                                            )
                                            .catch(() => undefined);
                                        showToast(
                                            'Lien de suivi copié (fictif).',
                                        );
                                    }}
                                    title="Copier le lien"
                                    type="button"
                                >
                                    <Mi
                                        name="content_copy"
                                        className="text-[18px]"
                                    />
                                </button>
                            </div>
                            <div className="mt-1 flex items-start gap-2 rounded-lg border border-gold/40 bg-pg-goldsoft/30 p-2">
                                <Mi
                                    name="info"
                                    className="mt-0.5 text-[18px] text-pg-warn"
                                />
                                <p className="text-[12px] text-graphite">
                                    Déposer le colis dans la zone de tri{' '}
                                    <strong>Quai 2</strong> avant{' '}
                                    <strong>
                                        {departure?.time ?? 'le départ'}
                                    </strong>{' '}
                                    pour chargement soute.
                                </p>
                            </div>
                        </div>
                    </aside>
                </div>
            </div>
            <footer className="sticky bottom-0 z-20 mt-auto border-t border-pg-line bg-white">
                <div className="flex h-16 w-full items-center justify-between">
                    <div className="flex items-center gap-2 text-[14px] text-pg-ink">
                        <span className="h-2.5 w-2.5 rounded-full bg-pg-ok" />
                        <span>Tiroir-caisse ouvert · Transaction simulée</span>
                    </div>
                    <button
                        className="flex items-center gap-2 rounded-lg bg-gold px-6 py-2.5 text-[13px] leading-[18px] font-bold text-kora transition-all duration-150 hover:bg-pg-golddeep active:scale-95"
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
