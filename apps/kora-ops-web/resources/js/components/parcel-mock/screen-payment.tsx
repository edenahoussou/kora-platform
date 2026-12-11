import { Mi } from '@/components/parcel-mock/material-icon';
import {
    computeChangeBreakdown,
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
import { TariffConfirmationPanel } from '@/components/parcel-mock/tariff-confirmation-panel';
import type { MockApprovalStatus } from '@/components/parcel-mock/tariff-confirmation-panel';

type ScreenPaymentProps = {
    method: PaymentMethod;
    onMethodChange: (method: PaymentMethod) => void;
    tendered: number;
    onTenderedChange: (value: number) => void;
    quote: MockQuote;
    parcelRef: string;
    senderName: string;
    destination: MockDestination;
    departure: MockDeparture | null;
    freeDeposit: boolean;
    weight: number;
    nature: string;
    declaredValue: number;
    dimensionLabel: string;
    onBack: () => void;
    onValidate: () => void;
    showToast: (message: string) => void;
    appliedRateBasisPoints: number;
    referenceRateBasisPoints: number;
    reason: string;
    approvalRequired: boolean;
    approvalStatus: MockApprovalStatus;
    chargeConfirmed: boolean;
    showTariffReview: boolean;
    canConfirmCharge: boolean;
    onRateChange: (rateBasisPoints: number) => void;
    onReasonChange: (reason: string) => void;
    onRequestApproval: () => void;
    onApprove: () => void;
    onConfirmCharge: () => void;
    onEditCharge: () => void;
    onResetRate: () => void;
};

const METHODS: {
    key: PaymentMethod;
    label: string;
    hint: string;
    icon: string;
    shortcut: string;
}[] = [
    {
        key: 'cash',
        label: 'Espèces / Cash',
        hint: 'Encaissement direct tiroir-caisse',
        icon: 'payments',
        shortcut: '[1]',
    },
    {
        key: 'momo',
        label: 'Mobile Money (MTN / Moov / Celtiis)',
        hint: 'Validation USSD / QR instantanée',
        icon: 'smartphone',
        shortcut: '[2]',
    },
    {
        key: 'b2b',
        label: 'Compte Entreprise B2B (Différé mensuel)',
        hint: 'Facturation sur relevé mensuel',
        icon: 'domain',
        shortcut: '[3]',
    },
    {
        key: 'wallet',
        label: 'KORA Wallet Passager',
        hint: 'Débit solde client prépayé',
        icon: 'account_balance_wallet',
        shortcut: '[4]',
    },
];

const QUICK_BILLS_OFFSETS = [7000, 10000, 15000, 20000];

export function ScreenPayment({
    method,
    onMethodChange,
    tendered,
    onTenderedChange,
    quote,
    parcelRef,
    senderName,
    destination,
    departure,
    freeDeposit,
    weight,
    nature,
    declaredValue,
    dimensionLabel,
    onBack,
    onValidate,
    showToast,
    appliedRateBasisPoints,
    referenceRateBasisPoints,
    reason,
    approvalRequired,
    approvalStatus,
    chargeConfirmed,
    showTariffReview,
    canConfirmCharge,
    onRateChange,
    onReasonChange,
    onRequestApproval,
    onApprove,
    onConfirmCharge,
    onEditCharge,
    onResetRate,
}: ScreenPaymentProps) {
    const change = tendered - quote.ttc;
    const insufficient = method === 'cash' && change < 0;
    const canValidate =
        chargeConfirmed && (method !== 'cash' || tendered >= quote.ttc);

    return (
        <>
            <div className="w-full flex-1 py-6">
                <div className="grid grid-cols-1 items-start gap-5 lg:grid-cols-12">
                    <div className="flex flex-col gap-5 lg:col-span-8">
                        {(!chargeConfirmed || showTariffReview) && (
                            <TariffConfirmationPanel
                                approvalRequired={approvalRequired}
                                approvalStatus={approvalStatus}
                                appliedRateBasisPoints={appliedRateBasisPoints}
                                canConfirmCharge={canConfirmCharge}
                                chargeConfirmed={chargeConfirmed}
                                declaredValue={declaredValue}
                                onApprove={onApprove}
                                onConfirmCharge={onConfirmCharge}
                                onEditCharge={onEditCharge}
                                onRateChange={onRateChange}
                                onReasonChange={onReasonChange}
                                onRequestApproval={onRequestApproval}
                                onResetRate={onResetRate}
                                reason={reason}
                                referenceRateBasisPoints={
                                    referenceRateBasisPoints
                                }
                                surchargeAmount={
                                    quote.extras.find((line) =>
                                        line.label.startsWith(
                                            'Majoration valeur',
                                        ),
                                    )?.amount ?? 0
                                }
                            />
                        )}
                        {chargeConfirmed && (
                            <div className="flex flex-col gap-5">
                                <section className="rounded-xl border border-pg-line bg-white p-6">
                                    <div className="mb-4 flex items-center justify-between">
                                        <h2 className="text-[18px] leading-[24px] font-semibold text-kora">
                                            1 · Choix du Mode
                                            d&apos;Encaissement
                                        </h2>
                                        <span className="text-[12px] text-pg-ink">
                                            Raccourcis clavier [1] à [4]
                                        </span>
                                    </div>
                                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                        {METHODS.map((tile) => {
                                            const isActive =
                                                method === tile.key;

                                            return (
                                                <button
                                                    key={tile.key}
                                                    className={`relative flex items-start gap-3 rounded-xl p-4 text-left transition-all duration-150 hover:-translate-y-0.5 hover:shadow-sm active:scale-[0.995] ${
                                                        isActive
                                                            ? 'border-2 border-gold bg-gold/5'
                                                            : 'border border-pg-line bg-white hover:bg-pg-low'
                                                    }`}
                                                    onClick={() =>
                                                        onMethodChange(tile.key)
                                                    }
                                                    type="button"
                                                >
                                                    <div
                                                        className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-lg ${
                                                            isActive
                                                                ? 'bg-gold text-kora'
                                                                : 'bg-pg-mid text-kora'
                                                        }`}
                                                    >
                                                        <Mi
                                                            name={tile.icon}
                                                            className="text-[22px]"
                                                        />
                                                    </div>
                                                    <div className="flex-1 pr-6">
                                                        <div className="text-[14px] font-semibold text-kora">
                                                            {tile.label}
                                                        </div>
                                                        <div className="mt-0.5 text-[12px] text-pg-ink">
                                                            {tile.hint}
                                                        </div>
                                                    </div>
                                                    <span
                                                        className={`absolute top-3 right-3 rounded px-1.5 py-0.5 text-[11px] font-bold tabular-nums ${
                                                            isActive
                                                                ? 'bg-kora text-white'
                                                                : 'bg-pg-high text-pg-ink'
                                                        }`}
                                                    >
                                                        {tile.shortcut}
                                                    </span>
                                                    {isActive && (
                                                        <span className="absolute right-3 bottom-3 text-gold">
                                                            <Mi
                                                                name="check_circle"
                                                                fill
                                                                className="text-[20px]"
                                                            />
                                                        </span>
                                                    )}
                                                </button>
                                            );
                                        })}
                                    </div>
                                </section>

                                {method === 'cash' ? (
                                    <section className="rounded-xl border border-pg-line bg-white p-6">
                                        <div className="mb-4 flex flex-wrap items-center justify-between gap-2">
                                            <h2 className="text-[18px] leading-[24px] font-semibold text-kora">
                                                2 · Encaissement Espèces &amp;
                                                Calculateur de Monnaie
                                            </h2>
                                            <div className="rounded-lg bg-kora px-3 py-1 text-[13px] leading-[18px] font-semibold text-white tabular-nums">
                                                Net à payer :{' '}
                                                {formatFcfa(quote.ttc)}
                                            </div>
                                        </div>
                                        <div className="mb-4">
                                            <span className="mb-2 block text-[13px] leading-[18px] font-semibold text-pg-ink">
                                                Coupures rapides
                                            </span>
                                            <div className="flex flex-wrap gap-2">
                                                <button
                                                    className={`rounded-lg px-3.5 py-2 text-[13px] leading-[18px] font-semibold text-kora tabular-nums transition-all duration-150 ${
                                                        tendered === quote.ttc
                                                            ? 'border-2 border-gold bg-gold/15'
                                                            : 'border border-pg-line bg-pg-low hover:bg-pg-mid'
                                                    }`}
                                                    onClick={() =>
                                                        onTenderedChange(
                                                            quote.ttc,
                                                        )
                                                    }
                                                    type="button"
                                                >
                                                    Montant Exact
                                                </button>
                                                {QUICK_BILLS_OFFSETS.map(
                                                    (amount) => (
                                                        <button
                                                            key={amount}
                                                            className={`rounded-lg px-3.5 py-2 text-[13px] leading-[18px] font-semibold text-kora tabular-nums transition-all duration-150 ${
                                                                tendered ===
                                                                amount
                                                                    ? 'border-2 border-gold bg-gold/15'
                                                                    : 'border border-pg-line bg-pg-low hover:bg-pg-mid'
                                                            }`}
                                                            onClick={() =>
                                                                onTenderedChange(
                                                                    amount,
                                                                )
                                                            }
                                                            type="button"
                                                        >
                                                            {formatFcfaShort(
                                                                amount,
                                                            )}
                                                        </button>
                                                    ),
                                                )}
                                            </div>
                                        </div>
                                        <div className="mb-4">
                                            <label
                                                className="mb-1.5 block text-[13px] leading-[18px] font-semibold text-kora"
                                                htmlFor="cash-tendered"
                                            >
                                                Montant reçu du client
                                            </label>
                                            <div className="relative">
                                                <input
                                                    className="w-full rounded-lg border border-pg-line bg-white px-4 py-3 pr-20 text-[22px] leading-[28px] font-bold text-kora tabular-nums outline-none focus:border-digital focus:ring-2 focus:ring-digital/20"
                                                    id="cash-tendered"
                                                    min="0"
                                                    onChange={(e) =>
                                                        onTenderedChange(
                                                            Math.max(
                                                                0,
                                                                Number(
                                                                    e.target
                                                                        .value,
                                                                ) || 0,
                                                            ),
                                                        )
                                                    }
                                                    step="5"
                                                    type="number"
                                                    value={tendered}
                                                />
                                                <span className="absolute top-1/2 right-4 -translate-y-1/2 text-[13px] leading-[18px] font-semibold text-pg-ink">
                                                    FCFA
                                                </span>
                                            </div>
                                        </div>
                                        <div
                                            className={`flex items-start gap-3.5 rounded-xl border p-4 ${
                                                insufficient
                                                    ? 'border-pg-error/25 bg-pg-error/10'
                                                    : 'border-pg-ok/25 bg-pg-ok/10'
                                            }`}
                                        >
                                            <div
                                                className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-white ${
                                                    insufficient
                                                        ? 'bg-pg-error'
                                                        : 'bg-pg-ok'
                                                }`}
                                            >
                                                <Mi
                                                    name="point_of_sale"
                                                    className="text-[22px]"
                                                />
                                            </div>
                                            <div className="flex-1">
                                                <div
                                                    className={`text-[18px] leading-[24px] font-semibold tabular-nums ${
                                                        insufficient
                                                            ? 'text-pg-error'
                                                            : 'text-pg-ok'
                                                    }`}
                                                >
                                                    {insufficient
                                                        ? `Montant insuffisant : il manque ${formatFcfa(-change)}`
                                                        : `Monnaie à rendre au client : ${formatFcfa(change)}`}
                                                </div>
                                                {!insufficient &&
                                                    change > 0 && (
                                                        <div className="mt-1 text-[12px] text-pg-ok/90 tabular-nums">
                                                            {computeChangeBreakdown(
                                                                change,
                                                            )}
                                                        </div>
                                                    )}
                                            </div>
                                        </div>
                                    </section>
                                ) : (
                                    <section className="rounded-xl border border-pg-line bg-white p-6">
                                        <h2 className="mb-4 text-[18px] leading-[24px] font-semibold text-kora">
                                            2 · Validation{' '}
                                            {method === 'momo'
                                                ? 'Mobile Money'
                                                : method === 'b2b'
                                                  ? 'Compte Entreprise'
                                                  : 'KORA Wallet'}
                                        </h2>
                                        <div className="flex items-start gap-3.5 rounded-xl border border-digital/25 bg-digital/5 p-4">
                                            <Mi
                                                name={
                                                    method === 'momo'
                                                        ? 'smartphone'
                                                        : method === 'b2b'
                                                          ? 'domain'
                                                          : 'account_balance_wallet'
                                                }
                                                className="text-[22px] text-digital"
                                            />
                                            <p className="text-[14px] text-graphite">
                                                {method === 'momo' &&
                                                    "Une demande USSD serait poussée sur le téléphone du client en conditions réelles. Aucune transaction n'est lancée dans cette démonstration."}
                                                {method === 'b2b' &&
                                                    "Le montant serait porté au relevé mensuel du compte entreprise. Aucune écriture n'est produite dans cette démonstration."}
                                                {method === 'wallet' &&
                                                    "Le solde du wallet passager serait débité en conditions réelles. Aucun débit n'est effectué dans cette démonstration."}
                                            </p>
                                        </div>
                                    </section>
                                )}

                                <section className="rounded-xl border border-pg-line bg-white p-6">
                                    <div className="mb-4 flex items-center justify-between">
                                        <h2 className="text-[18px] leading-[24px] font-semibold text-kora">
                                            3 · Conformité Fiscale &amp;
                                            Facturation e-MECeF
                                        </h2>
                                        <span className="inline-flex items-center gap-1.5 rounded-full bg-pg-ok/10 px-2.5 py-1 text-[11px] font-bold text-pg-ok">
                                            <Mi
                                                name="verified_user"
                                                className="text-[14px]"
                                            />
                                            e-MECeF simulé
                                        </span>
                                    </div>
                                    <div className="grid grid-cols-1 gap-4 text-[14px] md:grid-cols-2">
                                        <div className="rounded-lg border border-pg-line bg-pg-low p-3.5">
                                            <div className="text-[11px] font-bold tracking-wider text-pg-ink uppercase">
                                                Autorité Fiscale
                                            </div>
                                            <div className="mt-1 font-semibold text-kora">
                                                Direction Générale des Impôts
                                                (DGI Bénin) · e-MECeF simulé
                                            </div>
                                        </div>
                                        <div className="rounded-lg border border-pg-line bg-pg-low p-3.5">
                                            <div className="text-[11px] font-bold tracking-wider text-pg-ink uppercase">
                                                Règle Fiscale Appliquée
                                            </div>
                                            <div className="mt-1 font-semibold text-kora">
                                                TVA 18% (Groupe B · Prestations
                                                de transport &amp; logistique)
                                            </div>
                                        </div>
                                        <div className="rounded-lg border border-pg-line bg-pg-low p-3.5">
                                            <div className="text-[11px] font-bold tracking-wider text-pg-ink uppercase">
                                                Facture Émise À
                                            </div>
                                            <div className="mt-1 font-semibold text-kora">
                                                {senderName || 'Client'} · IFU
                                                non renseigné (Particulier)
                                            </div>
                                        </div>
                                        <div className="rounded-lg border border-pg-line bg-pg-low p-3.5">
                                            <div className="text-[11px] font-bold tracking-wider text-pg-ink uppercase">
                                                Canal de Transmission
                                            </div>
                                            <div className="mt-1 font-semibold text-kora">
                                                Transmission DGI + facture
                                                électronique SMS/WhatsApp
                                                (illustratif)
                                            </div>
                                        </div>
                                    </div>
                                </section>
                            </div>
                        )}
                    </div>

                    <aside className="lg:sticky lg:top-20 lg:col-span-4">
                        <div className="overflow-hidden rounded-xl border border-pg-line bg-white">
                            <div className="flex items-center justify-between bg-kora px-6 py-4 text-white">
                                <div>
                                    <h3 className="text-[18px] leading-[24px] font-semibold">
                                        {chargeConfirmed
                                            ? 'Charge confirmée'
                                            : 'Aperçu du tarif'}
                                    </h3>
                                    <p className="mt-0.5 text-[12px] text-pg-bluefix-dim">
                                        {chargeConfirmed
                                            ? 'Montant figé pour le paiement simulé'
                                            : 'Devis indicatif · non encaissable'}
                                    </p>
                                </div>
                                <Mi
                                    name="receipt_long"
                                    className="text-[24px] text-gold"
                                />
                            </div>
                            <div className="flex flex-col gap-4 p-6">
                                <div className="flex items-center justify-between rounded-lg border border-pg-line bg-pg-low p-3">
                                    <div>
                                        <div className="text-[11px] font-bold text-pg-ink">
                                            Référence Colis
                                        </div>
                                        <div className="text-[14px] font-semibold text-kora tabular-nums">
                                            {parcelRef}
                                        </div>
                                    </div>
                                    <button
                                        className="inline-flex items-center gap-1 rounded-lg border border-pg-line bg-white px-2.5 py-1.5 text-[11px] font-bold text-kora transition-all duration-150 hover:bg-pg-mid active:scale-95"
                                        onClick={() => {
                                            void navigator.clipboard
                                                ?.writeText(parcelRef)
                                                .catch(() => undefined);
                                            showToast(
                                                `Référence ${parcelRef} copiée.`,
                                            );
                                        }}
                                        type="button"
                                    >
                                        <Mi
                                            name="content_copy"
                                            className="text-[15px]"
                                        />
                                        Copier
                                    </button>
                                </div>
                                <div className="flex flex-col gap-2.5 border-b border-pg-line pb-4 text-[12px]">
                                    <div className="flex items-start gap-2.5">
                                        <Mi
                                            name="route"
                                            className="mt-0.5 shrink-0 text-[18px] text-kora"
                                        />
                                        <div>
                                            <div className="text-pg-ink">
                                                Itinéraire
                                            </div>
                                            <div className="text-[14px] font-semibold text-kora">
                                                Cotonou (HUB-COTO-01) →{' '}
                                                {destination.city} (
                                                {destination.id === 'pku'
                                                    ? 'HUB-PKU-01'
                                                    : `HUB-${destination.id.toUpperCase()}-01`}
                                                )
                                            </div>
                                        </div>
                                    </div>
                                    <div className="flex items-start gap-2.5">
                                        <Mi
                                            name="directions_bus"
                                            className="mt-0.5 shrink-0 text-[18px] text-kora"
                                        />
                                        <div>
                                            <div className="text-pg-ink">
                                                Départ Assigné
                                            </div>
                                            <div className="text-[14px] font-semibold text-kora">
                                                {freeDeposit || !departure
                                                    ? 'Dépôt libre · prochain car disponible'
                                                    : `${departure.bus} (Départ ${departure.time})${departure.direct ? ' · Direct' : ''}`}
                                            </div>
                                        </div>
                                    </div>
                                    <div className="flex items-start gap-2.5">
                                        <Mi
                                            name="inventory_2"
                                            className="mt-0.5 shrink-0 text-[18px] text-kora"
                                        />
                                        <div>
                                            <div className="text-pg-ink">
                                                Caractéristiques
                                            </div>
                                            <div className="text-[14px] font-semibold text-kora tabular-nums">
                                                {weight
                                                    .toString()
                                                    .replace('.', ',')}{' '}
                                                kg · {dimensionLabel} ·{' '}
                                                {NATURE_LABELS[
                                                    nature as keyof typeof NATURE_LABELS
                                                ] ?? nature}
                                                {declaredValue > 0
                                                    ? ` · Valeur ${formatFcfaShort(declaredValue)}`
                                                    : ''}
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div className="flex flex-col gap-2.5 text-[14px]">
                                    <div className="flex items-center justify-between">
                                        <span className="text-pg-ink">
                                            Fret de base transport (
                                            {weight
                                                .toString()
                                                .replace('.', ',')}{' '}
                                            kg)
                                        </span>
                                        <span className="font-semibold text-kora tabular-nums">
                                            {formatFcfa(quote.base)}
                                        </span>
                                    </div>
                                    {quote.extras.map((line) => (
                                        <div
                                            key={line.label}
                                            className="flex items-center justify-between"
                                        >
                                            <span className="text-pg-ink">
                                                {line.label}
                                            </span>
                                            <span className="font-semibold text-kora tabular-nums">
                                                {formatFcfa(line.amount)}
                                            </span>
                                        </div>
                                    ))}
                                    <div className="my-1 flex items-center justify-between border-t border-pg-line pt-2.5">
                                        <span className="font-semibold text-kora">
                                            Sous-total Hors Taxes (HT)
                                        </span>
                                        <span className="font-semibold text-kora tabular-nums">
                                            {formatFcfa(quote.ht)}
                                        </span>
                                    </div>
                                    <div className="flex items-center justify-between">
                                        <span className="text-pg-ink">
                                            TVA 18% (e-MECeF Groupe B)
                                        </span>
                                        <span className="font-semibold text-kora tabular-nums">
                                            {formatFcfa(quote.vat)}
                                        </span>
                                    </div>
                                </div>
                                <div className="rounded-xl border-l-4 border-gold bg-kora p-4 text-white">
                                    <div className="text-[11px] font-bold tracking-wider text-gold uppercase">
                                        {chargeConfirmed
                                            ? 'TOTAL À PAYER'
                                            : 'TOTAL ESTIMÉ TTC'}
                                    </div>
                                    <div className="mt-1 text-[28px] leading-[34px] font-extrabold tabular-nums">
                                        {formatFcfa(quote.ttc)}{' '}
                                        <span className="text-[13px] font-semibold text-pg-bluefix-dim">
                                            TTC
                                        </span>
                                    </div>
                                </div>
                                <div className="flex items-center justify-center gap-1.5 pt-1 text-[12px] text-pg-ink">
                                    <Mi
                                        name="verified"
                                        className="text-[15px] text-pg-ok"
                                    />
                                    <span>
                                        {chargeConfirmed
                                            ? 'Charge confirmée · données de démonstration'
                                            : 'Estimation simulée · confirmation requise'}
                                    </span>
                                </div>
                            </div>
                        </div>
                    </aside>
                </div>
            </div>
            <footer className="sticky bottom-0 z-30 border-t border-pg-line bg-white">
                <div className="flex w-full flex-wrap items-center justify-between gap-4 py-3.5">
                    <button
                        className="inline-flex items-center gap-2 rounded-lg border border-pg-line bg-pg-low px-4 py-2.5 text-[13px] leading-[18px] font-semibold text-kora transition-all duration-150 hover:bg-pg-mid active:scale-95"
                        onClick={onBack}
                        type="button"
                    >
                        ← Revenir à la pesée (Étape 2)
                    </button>
                    <div className="flex flex-col items-end gap-1">
                        <button
                            className="inline-flex items-center gap-2 rounded-lg bg-gold px-6 py-3 text-[14px] font-semibold text-kora tabular-nums shadow-sm transition-all duration-150 hover:bg-pg-golddeep active:scale-95 disabled:cursor-not-allowed disabled:opacity-50"
                            disabled={!canValidate}
                            onClick={onValidate}
                            type="button"
                        >
                            {chargeConfirmed
                                ? `Valider l'encaissement de ${formatFcfa(quote.ttc)} (Entrée) →`
                                : 'Paiement bloqué · confirmez d’abord le tarif'}
                        </button>
                        {!chargeConfirmed && (
                            <span className="text-[11px] text-pg-ink">
                                Aucun encaissement possible avant la création de
                                la charge.
                            </span>
                        )}
                    </div>
                </div>
            </footer>
        </>
    );
}
