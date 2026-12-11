import { Mi } from '@/components/parcel-mock/material-icon';
import {
    formatFcfa,
    HIGH_VALUE_APPROVAL_THRESHOLD_FCFA,
} from '@/components/parcel-mock/mock-data';

export type MockApprovalStatus = 'idle' | 'pending' | 'approved';

type TariffConfirmationPanelProps = {
    declaredValue: number;
    referenceRateBasisPoints: number;
    appliedRateBasisPoints: number;
    reason: string;
    approvalRequired: boolean;
    approvalStatus: MockApprovalStatus;
    chargeConfirmed: boolean;
    canConfirmCharge: boolean;
    surchargeAmount: number;
    onRateChange: (rateBasisPoints: number) => void;
    onReasonChange: (reason: string) => void;
    onRequestApproval: () => void;
    onApprove: () => void;
    onConfirmCharge: () => void;
    onEditCharge: () => void;
    onResetRate: () => void;
};

function formatRate(basisPoints: number): string {
    const rate = basisPoints / 100;

    return `${rate.toLocaleString('fr-FR', { maximumFractionDigits: 2 })} %`;
}

export function TariffConfirmationPanel({
    declaredValue,
    referenceRateBasisPoints,
    appliedRateBasisPoints,
    reason,
    approvalRequired,
    approvalStatus,
    chargeConfirmed,
    canConfirmCharge,
    surchargeAmount,
    onRateChange,
    onReasonChange,
    onRequestApproval,
    onApprove,
    onConfirmCharge,
    onEditCharge,
    onResetRate,
}: TariffConfirmationPanelProps) {
    const rateWasAdjusted = appliedRateBasisPoints !== referenceRateBasisPoints;
    const needsReason = rateWasAdjusted || approvalRequired;

    return (
        <section className="rounded-xl border border-pg-line bg-white p-6">
            <div className="mb-4 flex flex-wrap items-start justify-between gap-3 border-b border-pg-line pb-4">
                <div>
                    <h2 className="text-[18px] leading-[24px] font-semibold text-kora">
                        {chargeConfirmed
                            ? 'Tarif confirmé avant encaissement'
                            : 'Valider le tarif avant encaissement'}
                    </h2>
                    <p className="mt-1 text-[13px] text-pg-ink">
                        {chargeConfirmed
                            ? 'Le montant est figé pour cette démonstration.'
                            : 'Le devis reste indicatif tant que le tarif n’est pas confirmé.'}
                    </p>
                </div>
                <span
                    className={`inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-[11px] font-bold ${
                        chargeConfirmed
                            ? 'bg-pg-ok/10 text-pg-ok'
                            : approvalRequired && approvalStatus !== 'approved'
                              ? 'bg-pg-goldsoft/60 text-pg-goldink'
                              : 'bg-pg-bluefix/70 text-kora'
                    }`}
                >
                    <Mi
                        name={
                            chargeConfirmed
                                ? 'verified'
                                : approvalRequired &&
                                    approvalStatus !== 'approved'
                                  ? 'schedule'
                                  : 'calculate'
                        }
                        className="text-[15px]"
                    />
                    {chargeConfirmed
                        ? 'Charge confirmée (simulation)'
                        : approvalRequired && approvalStatus !== 'approved'
                          ? approvalStatus === 'pending'
                              ? 'Accord en attente'
                              : 'Accord requis'
                          : 'À confirmer'}
                </span>
            </div>

            {chargeConfirmed ? (
                <div className="flex flex-col gap-4">
                    <div className="flex flex-col gap-3 rounded-lg border border-pg-ok/25 bg-pg-ok/5 p-4 sm:flex-row sm:items-center sm:justify-between">
                        <div className="flex items-start gap-3">
                            <Mi
                                name="task_alt"
                                className="mt-0.5 text-xl text-pg-ok"
                            />
                            <div>
                                <div className="text-[14px] font-semibold text-pg-ok">
                                    {formatFcfa(surchargeAmount)} de majoration
                                    retenue à{' '}
                                    {formatRate(appliedRateBasisPoints)}
                                </div>
                                <p className="mt-1 text-[12px] text-pg-ink">
                                    Le tarif est figé. Toute correction avant
                                    paiement remplace cette charge simulée.
                                </p>
                            </div>
                        </div>
                        <button
                            className="inline-flex shrink-0 items-center justify-center gap-2 rounded-lg border border-pg-line bg-white px-3.5 py-2 text-[12px] font-semibold text-kora transition-colors hover:bg-pg-low"
                            onClick={onEditCharge}
                            type="button"
                        >
                            <Mi name="edit" className="text-base" />
                            Corriger le tarif
                        </button>
                    </div>
                    {approvalRequired && (
                        <p className="flex items-center gap-2 text-[12px] text-pg-ok">
                            <Mi name="verified_user" className="text-base" />
                            Accord du Responsable d’Agence enregistré pour cette
                            valeur, ce taux et ce dossier.
                        </p>
                    )}
                </div>
            ) : (
                <div className="grid gap-4 lg:grid-cols-2">
                    <div className="flex flex-col gap-3">
                        <div className="rounded-lg border border-pg-line bg-pg-low p-4">
                            <div className="mb-2 flex items-center justify-between gap-3">
                                <label
                                    className="text-[13px] font-semibold text-kora"
                                    htmlFor="mock-surcharge-rate"
                                >
                                    Taux de majoration appliqué
                                </label>
                                <button
                                    className="text-[11px] font-semibold text-digital underline-offset-2 hover:underline"
                                    onClick={onResetRate}
                                    type="button"
                                >
                                    Reprendre le taux proposé
                                </button>
                            </div>
                            <div className="relative">
                                <input
                                    className="w-full rounded-lg border border-pg-line bg-white px-3.5 py-2.5 pr-10 text-[16px] font-semibold text-kora tabular-nums outline-none focus:border-digital focus:ring-2 focus:ring-digital/20 disabled:bg-pg-low"
                                    disabled={declaredValue <= 10_000}
                                    id="mock-surcharge-rate"
                                    min="0"
                                    onChange={(event) =>
                                        onRateChange(
                                            Math.max(
                                                0,
                                                Math.round(
                                                    (Number(
                                                        event.target.value,
                                                    ) || 0) * 100,
                                                ),
                                            ),
                                        )
                                    }
                                    step="0.1"
                                    type="number"
                                    value={appliedRateBasisPoints / 100}
                                />
                                <span className="absolute top-1/2 right-3.5 -translate-y-1/2 text-[13px] font-semibold text-pg-ink">
                                    %
                                </span>
                            </div>
                            <div className="mt-2 flex flex-wrap items-center justify-between gap-x-3 gap-y-1 text-[11px] text-pg-ink">
                                <span>
                                    Taux proposé pour cette tranche :{' '}
                                    <strong className="text-kora">
                                        {formatRate(referenceRateBasisPoints)}
                                    </strong>
                                </span>
                                <span>
                                    Valeur déclarée :{' '}
                                    {formatFcfa(declaredValue)}
                                </span>
                            </div>
                            {rateWasAdjusted && (
                                <p className="mt-2 text-[12px] text-pg-warn">
                                    Une justification est requise pour retenir
                                    un taux différent du taux proposé.
                                </p>
                            )}
                            {appliedRateBasisPoints >
                                referenceRateBasisPoints && (
                                <p className="mt-2 text-[12px] text-pg-warn">
                                    Cette hausse exige l’accord du Responsable
                                    d’Agence. Le plafond prévu par la grille
                                    reste applicable.
                                </p>
                            )}
                        </div>

                        {needsReason && (
                            <div>
                                <label
                                    className="mb-1.5 block text-[13px] font-semibold text-kora"
                                    htmlFor="mock-tariff-reason"
                                >
                                    Motif de l’ajustement ou de la demande
                                </label>
                                <textarea
                                    className="min-h-20 w-full resize-y rounded-lg border border-pg-line bg-white px-3.5 py-2.5 text-[13px] text-graphite outline-none focus:border-digital focus:ring-2 focus:ring-digital/20"
                                    id="mock-tariff-reason"
                                    onChange={(event) =>
                                        onReasonChange(event.target.value)
                                    }
                                    placeholder="Expliquez la demande pour la tracer au dossier"
                                    value={reason}
                                />
                                <p className="mt-1 text-[11px] text-pg-ink">
                                    Ce motif est conservé avec la demande dans
                                    cette simulation.
                                </p>
                            </div>
                        )}
                    </div>

                    <div className="flex flex-col gap-3">
                        {approvalRequired ? (
                            <div
                                className={`rounded-lg border p-4 ${
                                    approvalStatus === 'approved'
                                        ? 'border-pg-ok/25 bg-pg-ok/5'
                                        : 'border-gold/40 bg-pg-goldsoft/30'
                                }`}
                                role="status"
                            >
                                <div className="flex items-start gap-2.5">
                                    <Mi
                                        name={
                                            approvalStatus === 'approved'
                                                ? 'verified_user'
                                                : 'admin_panel_settings'
                                        }
                                        className={`mt-0.5 text-lg ${
                                            approvalStatus === 'approved'
                                                ? 'text-pg-ok'
                                                : 'text-pg-warn'
                                        }`}
                                    />
                                    <div>
                                        <p
                                            className={`text-[13px] font-semibold ${
                                                approvalStatus === 'approved'
                                                    ? 'text-pg-ok'
                                                    : 'text-pg-goldink'
                                            }`}
                                        >
                                            {approvalStatus === 'approved'
                                                ? 'Accord du Responsable d’Agence obtenu'
                                                : approvalStatus === 'pending'
                                                  ? 'Demande transmise au Responsable d’Agence'
                                                  : 'Un accord du Responsable d’Agence est obligatoire'}
                                        </p>
                                        <p className="mt-1 text-[12px] text-pg-ink">
                                            {declaredValue >
                                            HIGH_VALUE_APPROVAL_THRESHOLD_FCFA
                                                ? `La valeur déclarée dépasse le seuil de ${formatFcfa(HIGH_VALUE_APPROVAL_THRESHOLD_FCFA)}.`
                                                : 'Le taux demandé dépasse le taux proposé.'}{' '}
                                            Le paiement reste bloqué jusqu’à la
                                            décision.
                                        </p>
                                        {approvalStatus === 'approved' && (
                                            <p className="mt-2 text-[11px] text-pg-ok">
                                                L’accord est lié au dossier, au
                                                taux et à la grille simulée ;
                                                toute modification l’annule.
                                            </p>
                                        )}
                                    </div>
                                </div>
                                {approvalStatus === 'idle' && (
                                    <button
                                        className="mt-4 inline-flex items-center gap-2 rounded-lg bg-kora px-3.5 py-2.5 text-[12px] font-semibold text-white transition-colors hover:bg-kora/90 disabled:cursor-not-allowed disabled:opacity-50"
                                        disabled={reason.trim() === ''}
                                        onClick={onRequestApproval}
                                        type="button"
                                    >
                                        <Mi
                                            name="send"
                                            className="text-base text-gold"
                                        />
                                        Transmettre la demande
                                    </button>
                                )}
                                {approvalStatus === 'pending' && (
                                    <button
                                        className="mt-4 inline-flex items-center gap-2 rounded-lg bg-pg-ok px-3.5 py-2.5 text-[12px] font-semibold text-white transition-colors hover:bg-pg-ok/90"
                                        onClick={onApprove}
                                        type="button"
                                    >
                                        <Mi
                                            name="check_circle"
                                            className="text-base"
                                        />
                                        Simuler l’accord du responsable
                                    </button>
                                )}
                            </div>
                        ) : (
                            <div className="flex items-start gap-2.5 rounded-lg border border-pg-ok/25 bg-pg-ok/5 p-4">
                                <Mi
                                    name="check_circle"
                                    className="mt-0.5 text-lg text-pg-ok"
                                />
                                <div>
                                    <p className="text-[13px] font-semibold text-pg-ok">
                                        Aucun accord responsable requis
                                    </p>
                                    <p className="mt-1 text-[12px] text-pg-ink">
                                        Aucun accord responsable n’est requis
                                        selon les règles simulées pour ce
                                        dossier.
                                    </p>
                                </div>
                            </div>
                        )}

                        <div className="mt-auto flex items-center justify-between gap-3 rounded-lg bg-pg-low px-4 py-3">
                            <span className="text-[12px] text-pg-ink">
                                Majoration retenue
                            </span>
                            <strong className="text-[15px] text-kora tabular-nums">
                                {formatFcfa(surchargeAmount)}
                            </strong>
                        </div>
                    </div>
                </div>
            )}

            <div className="mt-5 flex flex-wrap items-center justify-between gap-3 border-t border-pg-line pt-4">
                {chargeConfirmed ? (
                    <p className="flex items-center gap-2 text-[12px] text-pg-ok">
                        <Mi name="lock" className="text-base" />
                        Le paiement est autorisé pour le montant confirmé.
                    </p>
                ) : (
                    <p className="flex items-center gap-2 text-[12px] text-pg-ink">
                        <Mi name="lock" className="text-base" />
                        Aucun paiement ne peut être saisi avant confirmation.
                    </p>
                )}
                {!chargeConfirmed && (
                    <button
                        className="inline-flex items-center justify-center gap-2 rounded-lg bg-gold px-5 py-3 text-[13px] font-bold text-kora shadow-sm transition-all hover:bg-pg-golddeep active:scale-[0.99] disabled:cursor-not-allowed disabled:opacity-50"
                        disabled={!canConfirmCharge}
                        onClick={onConfirmCharge}
                        type="button"
                    >
                        <Mi name="task_alt" className="text-lg" />
                        Confirmer le tarif et créer la charge
                    </button>
                )}
            </div>
        </section>
    );
}
