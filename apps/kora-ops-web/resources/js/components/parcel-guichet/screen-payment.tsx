import { useState } from 'react';
import { CashOpeningDialog } from '@/components/cash/cash-opening-dialog';
import {
    computeChangeBreakdown,
    formatFcfa,
    formatFcfaShort,
} from '@/components/parcel-guichet/api';
import { Mi } from '@/components/parcel-guichet/material-icon';
import { ParcelChoiceButton } from '@/components/parcel-guichet/parcel-choice-button';
import { TariffConfirmationPanel } from '@/components/parcel-guichet/tariff-confirmation-panel';
import type { ApprovalStatus } from '@/components/parcel-guichet/tariff-confirmation-panel';
import type {
    ApiItinerary,
    CashSessionInfo,
    HubItem,
    LiveQuote,
    PaymentMethod,
} from '@/components/parcel-guichet/types';
import { usePaymentMetrics } from '@/lib/sales-analytics';

type ScreenPaymentProps = {
    method: PaymentMethod;
    onMethodChange: (method: PaymentMethod) => void;
    tendered: number;
    onTenderedChange: (value: number) => void;
    selectedAccountUuid: string | null;
    onAccountUuidChange: (uuid: string) => void;
    providerReference: string;
    onProviderReferenceChange: (ref: string) => void;
    cashSession: CashSessionInfo;
    quote: LiveQuote | null;
    destination: HubItem;
    depositHub: HubItem;
    departure: ApiItinerary | null;
    freeDeposit: boolean;
    weightKg: number;
    nature: string;
    declaredValue: number;
    dimensionLabel: string;
    appliedRateBasisPoints: number;
    referenceRateBasisPoints: number;
    reason: string;
    approvalRequired: boolean;
    approvalStatus: ApprovalStatus;
    isAgencyManager: boolean;
    chargeConfirmed: boolean;
    showTariffReview: boolean;
    canConfirmCharge: boolean;
    canCollectPayment: boolean;
    canValidate: boolean;
    submitting: boolean;
    highValueThresholdFcfa: number;
    onRateChange: (rateBasisPoints: number) => void;
    onReasonChange: (reason: string) => void;
    onRequestApproval: () => void;
    onApprove: () => void;
    onConfirmCharge: () => void;
    onEditCharge: () => void;
    onResetRate: () => void;
    onBack: () => void;
    onValidate: () => void;
    showToast: (message: string) => void;
};

const METHODS: {
    key: PaymentMethod;
    label: string;
    hint: string;
}[] = [
    {
        key: 'cash',
        label: 'Espèces / Cash',
        hint: 'Encaissement direct tiroir-caisse',
    },
    {
        key: 'mobile_money',
        label: 'Mobile Money (MTN / Moov / Celtiis)',
        hint: 'Validation et référence de transfert agence',
    },
];

const QUICK_BILLS_OFFSETS = [7000, 10000, 15000, 20000];

export function ScreenPayment({
    method,
    onMethodChange,
    tendered,
    onTenderedChange,
    selectedAccountUuid,
    onAccountUuidChange,
    providerReference,
    onProviderReferenceChange,
    cashSession,
    quote,
    destination,
    depositHub,
    departure,
    freeDeposit,
    weightKg,
    nature,
    declaredValue,
    dimensionLabel,
    appliedRateBasisPoints,
    referenceRateBasisPoints,
    reason,
    approvalRequired,
    approvalStatus,
    isAgencyManager,
    chargeConfirmed,
    showTariffReview,
    canConfirmCharge,
    canCollectPayment,
    canValidate,
    submitting,
    highValueThresholdFcfa,
    onRateChange,
    onReasonChange,
    onRequestApproval,
    onApprove,
    onConfirmCharge,
    onEditCharge,
    onResetRate,
    onBack,
    onValidate,
}: Omit<ScreenPaymentProps, 'showToast'>) {
    const selectedMetric = usePaymentMetrics(
        canCollectPayment ? METHODS.map((m) => m.key) : [],
    );
    const [cashOpening, setCashOpening] = useState(false);
    const openingBalance =
        method === 'cash'
            ? cashSession.cash_opening_balance
            : (cashSession.payment_accounts.find(
                  (account) => account.uuid === selectedAccountUuid,
              )?.opening_balance ?? null);
    const totalTtc = quote?.total ?? 0;
    const change = tendered - totalTtc;
    const insufficient = method === 'cash' && change < 0;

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
                                highValueThresholdFcfa={highValueThresholdFcfa}
                                isAgencyManager={isAgencyManager}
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
                                    quote?.components.value_surcharge ?? 0
                                }
                            />
                        )}

                        {chargeConfirmed && (
                            <div className="flex flex-col gap-5">
                                {canCollectPayment && !cashSession.is_open ? (
                                    <div
                                        className="cash-required-card"
                                        role="status"
                                    >
                                        <span className="cash-required-icon">
                                            <Mi
                                                name="point_of_sale"
                                                className="text-xl"
                                            />
                                        </span>
                                        <div className="cash-required-copy">
                                            <strong>
                                                Votre caisse est fermée
                                            </strong>
                                            <p>
                                                Déclarez les soldes d’ouverture
                                                de votre caisse et de vos
                                                comptes Mobile Money pour
                                                encaisser.
                                            </p>
                                        </div>
                                        {cashSession.can_open ? (
                                            <button
                                                className="cash-required-action"
                                                type="button"
                                                onClick={() =>
                                                    setCashOpening(true)
                                                }
                                            >
                                                Ouvrir la caisse
                                            </button>
                                        ) : (
                                            <span className="cash-required-help">
                                                Contactez votre responsable
                                            </span>
                                        )}
                                    </div>
                                ) : null}
                                {openingBalance !== null ? (
                                    <p className="rounded-xl border border-border bg-card px-4 py-3 text-[13px] text-muted-foreground">
                                        Solde d’ouverture{' '}
                                        {method === 'cash'
                                            ? 'espèces'
                                            : 'Mobile Money'}{' '}
                                        <strong className="ml-2 text-foreground tabular-nums">
                                            {formatFcfa(openingBalance)}
                                        </strong>
                                    </p>
                                ) : null}
                                <section className="rounded-xl border border-border bg-card p-6">
                                    <div className="mb-4 flex items-center justify-between">
                                        <h2 className="text-[18px] leading-[24px] font-semibold text-foreground">
                                            1 · Choix du Mode
                                            d&apos;Encaissement
                                        </h2>
                                    </div>
                                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                        {METHODS.map((tile) => {
                                            const isActive =
                                                method === tile.key;

                                            return (
                                                <ParcelChoiceButton
                                                    hint={tile.hint}
                                                    aria-pressed={isActive}
                                                    key={tile.key}
                                                    className={`relative flex items-start gap-3 rounded-xl p-4 text-left transition-all duration-150 ${
                                                        isActive
                                                            ? 'border-2 border-gold bg-gold/5'
                                                            : 'border border-border bg-card hover:bg-muted active:scale-[0.995]'
                                                    }`}
                                                    onClick={() => {
                                                        selectedMetric(
                                                            tile.key,
                                                        );
                                                        onMethodChange(
                                                            tile.key,
                                                        );
                                                    }}
                                                    type="button"
                                                >
                                                    <div
                                                        className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-lg ${
                                                            isActive
                                                                ? 'bg-gold text-kora'
                                                                : 'bg-muted text-foreground'
                                                        }`}
                                                    >
                                                        <Mi
                                                            name="touch_app"
                                                            className="text-[22px]"
                                                        />
                                                    </div>
                                                    <div className="flex-1 pr-6">
                                                        <div className="flex items-center gap-2">
                                                            <span className="text-[14px] font-semibold text-foreground">
                                                                {tile.label}
                                                            </span>
                                                        </div>
                                                        <div className="mt-0.5 text-[12px] text-muted-foreground">
                                                            {tile.hint}
                                                        </div>
                                                    </div>
                                                    {isActive && (
                                                        <span className="absolute right-3 bottom-3 text-gold">
                                                            <Mi
                                                                name="check_circle"
                                                                fill
                                                                className="text-[20px]"
                                                            />
                                                        </span>
                                                    )}
                                                </ParcelChoiceButton>
                                            );
                                        })}
                                    </div>
                                </section>

                                {method === 'cash' ? (
                                    <section className="rounded-xl border border-border bg-card p-6">
                                        <div className="mb-4 flex flex-wrap items-center justify-between gap-2">
                                            <h2 className="text-[18px] leading-[24px] font-semibold text-foreground">
                                                2 · Encaissement Espèces &amp;
                                                Calculateur de Monnaie
                                            </h2>
                                            <div className="rounded-lg bg-kora px-3 py-1 text-[13px] leading-[18px] font-semibold text-white tabular-nums">
                                                Net à payer :{' '}
                                                {formatFcfa(totalTtc)}
                                            </div>
                                        </div>

                                        <div className="mb-4">
                                            <span className="mb-2 block text-[13px] leading-[18px] font-semibold text-muted-foreground">
                                                Coupures rapides
                                            </span>
                                            <div className="flex flex-wrap gap-2">
                                                <button
                                                    className={`rounded-lg px-3.5 py-2 text-[13px] leading-[18px] font-semibold text-foreground tabular-nums transition-all duration-150 ${
                                                        tendered === totalTtc
                                                            ? 'border-2 border-gold bg-gold/15'
                                                            : 'border border-border bg-muted hover:bg-muted'
                                                    }`}
                                                    onClick={() =>
                                                        onTenderedChange(
                                                            totalTtc,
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
                                                            className={`rounded-lg px-3.5 py-2 text-[13px] leading-[18px] font-semibold text-foreground tabular-nums transition-all duration-150 ${
                                                                tendered ===
                                                                amount
                                                                    ? 'border-2 border-gold bg-gold/15'
                                                                    : 'border border-border bg-muted hover:bg-muted'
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
                                                className="mb-1.5 block text-[13px] leading-[18px] font-semibold text-foreground"
                                                htmlFor="cash-tendered"
                                            >
                                                Montant reçu du client
                                            </label>
                                            <div className="relative">
                                                <input
                                                    className="w-full rounded-lg border border-border bg-card px-4 py-3 pr-20 text-[22px] leading-[28px] font-bold text-foreground tabular-nums outline-none focus:border-digital focus:ring-2 focus:ring-digital/20"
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
                                                <span className="absolute top-1/2 right-4 -translate-y-1/2 text-[13px] leading-[18px] font-semibold text-muted-foreground">
                                                    FCFA
                                                </span>
                                            </div>
                                        </div>
                                        <div
                                            className={`flex items-start gap-3.5 rounded-xl border p-4 ${
                                                insufficient
                                                    ? 'border-destructive/40 bg-destructive/10'
                                                    : 'border-emerald-500/30 bg-emerald-500/10'
                                            }`}
                                        >
                                            <div
                                                className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-white ${
                                                    insufficient
                                                        ? 'bg-destructive'
                                                        : 'bg-emerald-600'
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
                                                            ? 'text-destructive'
                                                            : 'text-emerald-600 dark:text-emerald-400'
                                                    }`}
                                                >
                                                    {insufficient
                                                        ? `Montant insuffisant : il manque ${formatFcfa(-change)}`
                                                        : `Monnaie à rendre au client : ${formatFcfa(change)}`}
                                                </div>
                                                {!insufficient &&
                                                    change > 0 && (
                                                        <div className="mt-1 text-[12px] text-emerald-600 tabular-nums dark:text-emerald-400/90">
                                                            {computeChangeBreakdown(
                                                                change,
                                                            )}
                                                        </div>
                                                    )}
                                            </div>
                                        </div>
                                    </section>
                                ) : method === 'mobile_money' ? (
                                    <section className="rounded-xl border border-border bg-card p-6">
                                        <h2 className="mb-4 text-[18px] leading-[24px] font-semibold text-foreground">
                                            2 · Encaissement Mobile Money
                                        </h2>
                                        {canCollectPayment &&
                                        cashSession.is_open &&
                                        cashSession.payment_accounts.length ===
                                            0 ? (
                                            <p className="mb-3 text-[13px] text-muted-foreground">
                                                Aucun compte Mobile Money actif
                                                avec un solde d’ouverture dans
                                                cette caisse.
                                            </p>
                                        ) : null}
                                        <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                                            <div>
                                                <label
                                                    className="mb-1.5 block text-[13px] font-semibold text-foreground"
                                                    htmlFor="momo-account"
                                                >
                                                    Compte Agence
                                                    d&apos;encaissement
                                                </label>
                                                <select
                                                    className="w-full rounded-lg border border-border bg-card px-3.5 py-2.5 text-[14px] font-semibold text-foreground outline-none focus:border-digital focus:ring-2 focus:ring-digital"
                                                    disabled={
                                                        !cashSession.is_open ||
                                                        cashSession
                                                            .payment_accounts
                                                            .length === 0
                                                    }
                                                    id="momo-account"
                                                    onChange={(e) =>
                                                        onAccountUuidChange(
                                                            e.target.value,
                                                        )
                                                    }
                                                    value={
                                                        selectedAccountUuid ??
                                                        ''
                                                    }
                                                >
                                                    <option value="">
                                                        Sélectionner un compte
                                                        agence...
                                                    </option>
                                                    {cashSession.payment_accounts.map(
                                                        (acc) => (
                                                            <option
                                                                key={acc.uuid}
                                                                value={acc.uuid}
                                                            >
                                                                {acc.label ||
                                                                    acc.network ||
                                                                    'Compte MoMo'}
                                                            </option>
                                                        ),
                                                    )}
                                                </select>
                                            </div>
                                            <div>
                                                <label
                                                    className="mb-1.5 block text-[13px] font-semibold text-foreground"
                                                    htmlFor="momo-reference"
                                                >
                                                    Référence de Transaction
                                                    Opérateur (ID Transfert)
                                                </label>
                                                <input
                                                    className="w-full rounded-lg border border-border bg-card px-3.5 py-2.5 text-[14px] font-semibold text-foreground outline-none focus:border-digital focus:ring-2 focus:ring-digital"
                                                    id="momo-reference"
                                                    onChange={(e) =>
                                                        onProviderReferenceChange(
                                                            e.target.value,
                                                        )
                                                    }
                                                    placeholder="Ex: TXN-8941829"
                                                    type="text"
                                                    value={providerReference}
                                                />
                                            </div>
                                        </div>
                                    </section>
                                ) : null}
                            </div>
                        )}
                    </div>

                    <aside className="lg:sticky lg:top-20 lg:col-span-4">
                        <div className="overflow-hidden rounded-xl border border-border bg-card">
                            <div className="flex items-center justify-between bg-kora px-6 py-4 text-white">
                                <div>
                                    <h3 className="text-[18px] leading-[24px] font-semibold">
                                        {chargeConfirmed
                                            ? 'Charge confirmée'
                                            : 'Aperçu du tarif'}
                                    </h3>
                                    <p className="mt-0.5 text-[12px] text-blue-300">
                                        {chargeConfirmed
                                            ? 'Montant figé pour le paiement'
                                            : 'Devis indicatif · confirmation requise'}
                                    </p>
                                </div>
                                <Mi
                                    name="receipt_long"
                                    className="text-[24px] text-gold"
                                />
                            </div>
                            <div className="flex flex-col gap-4 p-6">
                                <div className="flex flex-col gap-2.5 border-b border-border pb-4 text-[12px]">
                                    <div className="flex items-start gap-2.5">
                                        <Mi
                                            name="route"
                                            className="mt-0.5 shrink-0 text-[18px] text-foreground"
                                        />
                                        <div>
                                            <div className="text-muted-foreground">
                                                Itinéraire
                                            </div>
                                            <div className="text-[14px] font-semibold text-foreground">
                                                {depositHub.city} (
                                                {depositHub.code}) →{' '}
                                                {destination.city} (
                                                {destination.code})
                                            </div>
                                        </div>
                                    </div>
                                    <div className="flex items-start gap-2.5">
                                        <Mi
                                            name="directions_bus"
                                            className="mt-0.5 shrink-0 text-[18px] text-foreground"
                                        />
                                        <div>
                                            <div className="text-muted-foreground">
                                                Départ choisi
                                            </div>
                                            <div className="text-[14px] font-semibold text-foreground">
                                                {freeDeposit || !departure
                                                    ? 'Dépôt libre · prochain car disponible'
                                                    : (departure.legs[0]
                                                          ?.line_code ?? 'CAR')}
                                            </div>
                                        </div>
                                    </div>
                                    <div className="flex items-start gap-2.5">
                                        <Mi
                                            name="inventory_2"
                                            className="mt-0.5 shrink-0 text-[18px] text-foreground"
                                        />
                                        <div>
                                            <div className="text-muted-foreground">
                                                Caractéristiques
                                            </div>
                                            <div className="text-[14px] font-semibold text-foreground tabular-nums">
                                                {weightKg
                                                    .toString()
                                                    .replace('.', ',')}{' '}
                                                kg · {dimensionLabel} · {nature}
                                                {declaredValue > 0
                                                    ? ` · Valeur ${formatFcfaShort(declaredValue)}`
                                                    : ''}
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div className="flex flex-col gap-2.5 text-[14px]">
                                    <div className="flex items-center justify-between">
                                        <span className="text-muted-foreground">
                                            Fret de base transport ({weightKg}{' '}
                                            kg)
                                        </span>
                                        <span className="font-semibold text-foreground tabular-nums">
                                            {formatFcfa(
                                                quote?.components.transport ??
                                                    0,
                                            )}
                                        </span>
                                    </div>
                                    {(quote?.components.value_surcharge ?? 0) >
                                        0 && (
                                        <div className="flex items-center justify-between">
                                            <span className="text-muted-foreground">
                                                Majoration valeur
                                            </span>
                                            <span className="font-semibold text-foreground tabular-nums">
                                                {formatFcfa(
                                                    quote?.components
                                                        .value_surcharge ?? 0,
                                                )}
                                            </span>
                                        </div>
                                    )}
                                    {(quote?.components.customs_provision ??
                                        0) > 0 && (
                                        <div className="flex items-center justify-between">
                                            <span className="text-muted-foreground">
                                                Provision douanière
                                            </span>
                                            <span className="font-semibold text-foreground tabular-nums">
                                                {formatFcfa(
                                                    quote?.components
                                                        .customs_provision ?? 0,
                                                )}
                                            </span>
                                        </div>
                                    )}
                                    <div className="my-1 flex items-center justify-between border-t border-border pt-2.5">
                                        <span className="font-semibold text-foreground">
                                            Sous-total HT
                                        </span>
                                        <span className="font-semibold text-foreground tabular-nums">
                                            {formatFcfa(quote?.net ?? 0)}
                                        </span>
                                    </div>
                                    <div className="flex items-center justify-between">
                                        <span className="text-muted-foreground">
                                            TVA 18% (e-MECeF Groupe B)
                                        </span>
                                        <span className="font-semibold text-foreground tabular-nums">
                                            {formatFcfa(quote?.tax ?? 0)}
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
                                        {formatFcfa(totalTtc)}{' '}
                                        <span className="text-[13px] font-semibold text-blue-300">
                                            TTC
                                        </span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </aside>
                </div>
            </div>

            <footer className="sticky bottom-0 z-30 border-t border-border bg-card">
                {!canCollectPayment ? (
                    <p className="flex items-start gap-2 rounded-lg bg-muted px-3 py-2 text-[13px] text-muted-foreground">
                        <Mi
                            name="info"
                            className="shrink-0 text-base text-digital"
                        />
                        <span>
                            Pour valider l’encaissement, connectez-vous avec un
                            profil de guichet rattaché à une agence.
                        </span>
                    </p>
                ) : null}
                <div className="flex w-full flex-wrap items-center justify-between gap-4 py-3.5">
                    <button
                        className="flex items-center gap-2 rounded-lg border border-border bg-card px-4 py-2.5 text-[13px] leading-[18px] font-semibold text-foreground transition-all duration-150 hover:bg-muted active:scale-95"
                        onClick={onBack}
                        type="button"
                    >
                        <Mi name="arrow_back" className="text-lg" />
                        <span>Retour (Étape 2)</span>
                    </button>
                    <button
                        className="flex items-center gap-2 rounded-lg bg-emerald-600 px-6 py-3 text-[13px] leading-[18px] font-bold text-white transition-all duration-150 hover:bg-emerald-700 active:scale-95 disabled:cursor-not-allowed disabled:opacity-50"
                        disabled={!canValidate || submitting}
                        onClick={onValidate}
                        type="button"
                    >
                        <Mi name="payments" className="text-lg" />
                        <span>
                            {submitting
                                ? 'Enregistrement en cours...'
                                : 'Valider l’encaissement & Imprimer (Enter)'}
                        </span>
                    </button>
                </div>
            </footer>
            {cashOpening && (
                <CashOpeningDialog
                    accounts={cashSession.opening_accounts}
                    cashRegisters={cashSession.cash_registers}
                    onClose={() => setCashOpening(false)}
                />
            )}
        </>
    );
}
