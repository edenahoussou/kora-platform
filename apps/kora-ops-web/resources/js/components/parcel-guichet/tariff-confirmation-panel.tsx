import { formatFcfa } from '@/components/parcel-guichet/api';
import { Mi } from '@/components/parcel-guichet/material-icon';

export type ApprovalStatus = 'idle' | 'pending' | 'approved';

type TariffConfirmationPanelProps = {
    declaredValue: number;
    referenceRateBasisPoints: number;
    appliedRateBasisPoints: number;
    reason: string;
    approvalRequired: boolean;
    approvalStatus: ApprovalStatus;
    isAgencyManager: boolean;
    chargeConfirmed: boolean;
    canConfirmCharge: boolean;
    surchargeAmount: number;
    highValueThresholdFcfa: number;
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
    isAgencyManager,
    chargeConfirmed,
    canConfirmCharge,
    surchargeAmount,
    highValueThresholdFcfa,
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
        <section className="rounded-xl border border-border bg-card p-6">
            <div className="mb-4 flex flex-wrap items-start justify-between gap-3 border-b border-border pb-4">
                <div>
                    <h2 className="text-[18px] leading-[24px] font-semibold text-foreground">
                        {chargeConfirmed
                            ? 'Tarif confirmé avant encaissement'
                            : 'Valider le tarif avant encaissement'}
                    </h2>
                    <p className="mt-1 text-[13px] text-muted-foreground">
                        {chargeConfirmed
                            ? 'Le montant est figé pour l’encaissement.'
                            : 'Le devis reste indicatif tant que le tarif n’est pas confirmé.'}
                    </p>
                </div>
                <span
                    className={`inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-[11px] font-bold ${
                        chargeConfirmed
                            ? 'bg-emerald-500/10 text-emerald-600 dark:text-emerald-400'
                            : approvalRequired && approvalStatus !== 'approved'
                              ? 'bg-gold/15 text-kora dark:text-gold'
                              : 'bg-digital/10 text-foreground'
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
                        ? 'Charge confirmée'
                        : approvalRequired && approvalStatus !== 'approved'
                          ? approvalStatus === 'pending'
                              ? 'Accord en attente'
                              : 'Accord requis'
                          : 'À confirmer'}
                </span>
            </div>

            {chargeConfirmed ? (
                <div className="flex flex-col gap-4">
                    <div className="flex flex-col gap-3 rounded-lg border border-emerald-500/30 bg-emerald-500/5 p-4 sm:flex-row sm:items-center sm:justify-between">
                        <div className="flex items-start gap-3">
                            <Mi
                                name="task_alt"
                                className="mt-0.5 text-xl text-emerald-600 dark:text-emerald-400"
                            />
                            <div>
                                <div className="text-[14px] font-semibold text-emerald-600 dark:text-emerald-400">
                                    {formatFcfa(surchargeAmount)} de majoration
                                    retenue à{' '}
                                    {formatRate(appliedRateBasisPoints)}
                                </div>
                                <p className="mt-1 text-[12px] text-muted-foreground">
                                    Le tarif est figé. Toute correction avant
                                    paiement réinitialise cette charge.
                                </p>
                            </div>
                        </div>
                        <button
                            className="inline-flex shrink-0 items-center justify-center gap-2 rounded-lg border border-border bg-card px-3.5 py-2 text-[12px] font-semibold text-foreground transition-colors hover:bg-muted"
                            onClick={onEditCharge}
                            type="button"
                        >
                            <Mi name="edit" className="text-base" />
                            Corriger le tarif
                        </button>
                    </div>
                    {approvalRequired && (
                        <p className="flex items-center gap-2 text-[12px] text-emerald-600 dark:text-emerald-400">
                            <Mi name="verified_user" className="text-base" />
                            Accord du Responsable d’Agence enregistré pour cette
                            valeur, ce taux et ce dossier.
                        </p>
                    )}
                </div>
            ) : (
                <div className="grid gap-4 lg:grid-cols-2">
                    <div className="flex flex-col gap-3">
                        <div className="rounded-lg border border-border bg-muted p-4">
                            <div className="mb-2 flex items-center justify-between gap-3">
                                <label
                                    className="text-[13px] font-semibold text-foreground"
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
                                    className="w-full rounded-lg border border-border bg-card px-3.5 py-2.5 pr-10 text-[16px] font-semibold text-foreground tabular-nums outline-none focus:border-digital focus:ring-2 focus:ring-digital/20 disabled:bg-muted"
                                    disabled={declaredValue <= 0}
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
                                <span className="absolute top-1/2 right-3.5 -translate-y-1/2 text-[13px] font-semibold text-muted-foreground">
                                    %
                                </span>
                            </div>
                            <div className="mt-2 flex flex-wrap items-center justify-between gap-x-3 gap-y-1 text-[11px] text-muted-foreground">
                                <span>
                                    Taux proposé pour cette tranche :{' '}
                                    <strong className="text-foreground">
                                        {formatRate(referenceRateBasisPoints)}
                                    </strong>
                                </span>
                                <span>
                                    Valeur déclarée :{' '}
                                    {formatFcfa(declaredValue)}
                                </span>
                            </div>
                            {rateWasAdjusted && (
                                <p className="mt-2 text-[12px] text-amber-600 dark:text-amber-400">
                                    Une justification est requise pour retenir
                                    un taux différent du taux proposé.
                                </p>
                            )}
                            {appliedRateBasisPoints >
                                referenceRateBasisPoints && (
                                <p className="mt-2 text-[12px] text-amber-600 dark:text-amber-400">
                                    Cette hausse exige l’accord du Responsable
                                    d’Agence.
                                </p>
                            )}
                        </div>

                        {needsReason && (
                            <div>
                                <label
                                    className="mb-1.5 block text-[13px] font-semibold text-foreground"
                                    htmlFor="mock-tariff-reason"
                                >
                                    Motif de l’ajustement ou de la demande
                                </label>
                                <textarea
                                    className="min-h-20 w-full resize-y rounded-lg border border-border bg-card px-3.5 py-2.5 text-[13px] text-foreground outline-none focus:border-digital focus:ring-2 focus:ring-digital/20"
                                    id="mock-tariff-reason"
                                    onChange={(event) =>
                                        onReasonChange(event.target.value)
                                    }
                                    placeholder="Expliquez la demande pour la tracer au dossier"
                                    value={reason}
                                />
                                <p className="mt-1 text-[11px] text-muted-foreground">
                                    Ce motif est conservé avec l’inspection au
                                    dossier.
                                </p>
                            </div>
                        )}
                    </div>

                    <div className="flex flex-col gap-3">
                        {approvalRequired ? (
                            <div
                                className={`rounded-lg border p-4 ${
                                    approvalStatus === 'approved'
                                        ? 'border-emerald-500/30 bg-emerald-500/5'
                                        : 'border-gold/40 bg-gold/10'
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
                                                ? 'text-emerald-600 dark:text-emerald-400'
                                                : 'text-amber-600 dark:text-amber-400'
                                        }`}
                                    />
                                    <div>
                                        <p
                                            className={`text-[13px] font-semibold ${
                                                approvalStatus === 'approved'
                                                    ? 'text-emerald-600 dark:text-emerald-400'
                                                    : 'text-foreground dark:text-gold'
                                            }`}
                                        >
                                            {approvalStatus === 'approved'
                                                ? 'Accord du Responsable d’Agence obtenu'
                                                : approvalStatus === 'pending'
                                                  ? 'Demande transmise au Responsable d’Agence'
                                                  : 'Un accord du Responsable d’Agence est obligatoire'}
                                        </p>
                                        <p className="mt-1 text-[12px] text-muted-foreground">
                                            {declaredValue >
                                            highValueThresholdFcfa
                                                ? `La valeur déclarée dépasse le seuil de ${formatFcfa(highValueThresholdFcfa)}.`
                                                : 'Le taux demandé dépasse le taux proposé.'}{' '}
                                            Le paiement reste bloqué jusqu’à la
                                            décision.
                                        </p>
                                    </div>
                                </div>
                                {approvalStatus === 'idle' && (
                                    <div className="mt-4 flex flex-wrap gap-2">
                                        <button
                                            className="inline-flex items-center gap-2 rounded-lg bg-kora px-3.5 py-2.5 text-[12px] font-semibold text-white transition-colors hover:bg-kora/90 disabled:cursor-not-allowed disabled:opacity-50"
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
                                        {isAgencyManager && (
                                            <button
                                                className="inline-flex items-center gap-2 rounded-lg bg-emerald-600 px-3.5 py-2.5 text-[12px] font-semibold text-white transition-colors hover:bg-emerald-600/90 disabled:cursor-not-allowed disabled:opacity-50"
                                                disabled={reason.trim() === ''}
                                                onClick={onApprove}
                                                type="button"
                                            >
                                                <Mi
                                                    name="verified_user"
                                                    className="text-base"
                                                />
                                                Approuver en tant que
                                                Responsable
                                            </button>
                                        )}
                                    </div>
                                )}
                                {approvalStatus === 'pending' &&
                                    isAgencyManager && (
                                        <button
                                            className="mt-4 inline-flex items-center gap-2 rounded-lg bg-emerald-600 px-3.5 py-2.5 text-[12px] font-semibold text-white transition-colors hover:bg-emerald-600/90"
                                            onClick={onApprove}
                                            type="button"
                                        >
                                            <Mi
                                                name="check_circle"
                                                className="text-base"
                                            />
                                            Valider l’accord
                                        </button>
                                    )}
                            </div>
                        ) : (
                            <div className="flex items-start gap-2.5 rounded-lg border border-emerald-500/30 bg-emerald-500/5 p-4">
                                <Mi
                                    name="check_circle"
                                    className="mt-0.5 text-lg text-emerald-600 dark:text-emerald-400"
                                />
                                <div>
                                    <p className="text-[13px] font-semibold text-emerald-600 dark:text-emerald-400">
                                        Aucun accord responsable requis
                                    </p>
                                    <p className="mt-1 text-[12px] text-muted-foreground">
                                        Aucun accord responsable n’est requis
                                        selon les règles tarifaires en vigueur.
                                    </p>
                                </div>
                            </div>
                        )}

                        <div className="mt-auto flex items-center justify-between gap-3 rounded-lg bg-muted px-4 py-3">
                            <span className="text-[12px] text-muted-foreground">
                                Majoration retenue
                            </span>
                            <strong className="text-[15px] text-foreground tabular-nums">
                                {formatFcfa(surchargeAmount)}
                            </strong>
                        </div>
                    </div>
                </div>
            )}

            <div className="mt-5 flex flex-wrap items-center justify-between gap-3 border-t border-border pt-4">
                {chargeConfirmed ? (
                    <p className="flex items-center gap-2 text-[12px] text-emerald-600 dark:text-emerald-400">
                        <Mi name="lock" className="text-base" />
                        Le paiement est autorisé pour le montant confirmé.
                    </p>
                ) : (
                    <p className="flex items-center gap-2 text-[12px] text-muted-foreground">
                        <Mi name="lock" className="text-base" />
                        Aucun paiement ne peut être saisi avant confirmation de
                        la charge.
                    </p>
                )}
                {!chargeConfirmed && (
                    <button
                        className="inline-flex items-center gap-2 rounded-lg bg-gold px-5 py-2.5 text-[13px] font-bold text-kora transition-all hover:bg-gold/80 disabled:cursor-not-allowed disabled:opacity-50"
                        disabled={!canConfirmCharge}
                        onClick={onConfirmCharge}
                        type="button"
                    >
                        <Mi name="check" className="text-lg" />
                        <span>Confirmer le tarif &amp; Continuer</span>
                    </button>
                )}
            </div>
        </section>
    );
}
