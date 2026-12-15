import { router, useForm, useHttp } from '@inertiajs/react';
import {
    AlertTriangle,
    Armchair,
    ArrowDownLeft,
    ArrowUpRight,
    Banknote,
    Calendar,
    Check,
    CheckCheck,
    CircleAlert,
    Clock,
    Download,
    Expand,
    FileCheck,
    Hash,
    History,
    Hourglass,
    ImageIcon,
    Receipt,
    Route,
    ShieldAlert,
    ShieldCheck,
    Smartphone,
    Ticket,
    User,
    Users,
    X,
} from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import {
    formatDate,
    formatDateTime,
    formatOperationEvent,
    networkBrands,
    networkLabels,
    operationChannelLabel,
    operationStatusLabel,
    StatusPill,
} from '@/components/cash/cash-shared';
import type {
    CashOperationRow,
    CashSessionLedger,
} from '@/components/cash/cash-shared';
import { KoraStatusBadge } from '@/components/kora-status-badge';
import type {
    SaleCashMedia,
    SaleCashSession,
} from '@/components/sale/sale-types';
import { formatMoney } from '@/components/sale/sale-utils';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetTitle,
} from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { cn } from '@/lib/utils';
import { approveVariance, exportMethod as exportCash } from '@/routes/cash';
import { approve, reject as rejectMovement } from '@/routes/cash/movements';
import {
    receive as receiveRecovery,
    reject as rejectRecovery,
    verify as verifyRecoveryMomo,
} from '@/routes/cash/recovery';
import { forceClose } from '@/routes/cash/sessions';

function firstValidationError(errors: unknown): string {
    if (!errors || typeof errors !== 'object') {
        return 'Les informations transmises sont refusées.';
    }

    const first = Object.values(errors)[0];

    if (Array.isArray(first) && typeof first[0] === 'string') {
        return first[0];
    }

    return typeof first === 'string'
        ? first
        : 'Les informations transmises sont refusées.';
}

function notifyActionFailure(error: unknown) {
    if (error instanceof Error && error.name === 'HttpCancelledError') {
        return;
    }

    toast.error(
        'L’action n’a pas abouti. Rechargez les données puis réessayez.',
    );
}

function reloadCashOperationData() {
    router.reload({
        only: ['operations', 'operationDetail', 'cashSession', 'recovery'],
    });
}

const lifecycleDescriptions: Record<string, string> = {
    session_opened:
        'L’agent a ouvert sa caisse et déclaré les soldes initiaux de chaque sous-journal.',
    session_submitted:
        'La clôture a été soumise avec les soldes constatés au comptage.',
    session_closed:
        'La session a été clôturée et ses soldes définitivement validés.',
    session_force_closed:
        'Un superviseur a clôturé cette session de force, sans comptage.',
    variance_approved:
        'L’écart constaté à la clôture a été approuvé par un responsable.',
};

export type OperationBusinessDetail = {
    key: string;
    movement: {
        uuid: string;
        type: string;
        description: string | null;
        direction: 'in' | 'out';
        status: string;
        amount: number;
        currency: string;
        reference: string | null;
        destinationLabel: string | null;
        rejectionReason: string | null;
        occurredAt: string | null;
        ledgerKind: string | null;
        accountLabel: string | null;
        accountNetwork: string | null;
        createdByName: string | null;
        approvedByName: string | null;
    } | null;
    payment: {
        uuid: string;
        method: string | null;
        amount: number;
        currency: string;
        providerReference: string | null;
        mobileMoneyNetwork: string | null;
        payerName: string | null;
        payerPhone: string | null;
        cashReceivedAmount: number | null;
        changeAmount: number | null;
        confirmedAt: string | null;
        verifiedAt: string | null;
        sellerName: string | null;
        sellerRole: string | null;
    } | null;
    sale: {
        uuid: string;
        reference: string;
        status: string;
        channel: string | null;
        channelLabel: string | null;
        totalAmount: number;
        currency: string;
        sellerName: string | null;
        agencyName: string | null;
        payerName: string | null;
        payerPhone: string | null;
        passengers: {
            uuid: string;
            name: string;
            phone: string | null;
            seatCodes: string[];
            ticketShortCodes: string[];
        }[];
        legs: {
            lineName: string | null;
            lineCode: string | null;
            scheduledAt: string | null;
            origin: { name: string | null; city: string | null } | null;
            destination: { name: string | null; city: string | null } | null;
            seatCodes: string[];
        }[];
        ticketCount: number;
        ticketShortCodes: string[];
    } | null;
    receivable: {
        uuid: string;
        kind: string;
        status: string;
        verificationStatus: string | null;
        verificationNote: string | null;
        verifiedAt: string | null;
        verifierName: string | null;
        amount: number;
        currency: string;
        remittedAmount: number | null;
        declaredPendingAmount: number | null;
        outstandingAmount: number | null;
        availableAmount: number | null;
        conductorName: string | null;
        agencyName: string | null;
        departureUuid: string | null;
        lineName: string | null;
        scheduledAt: string | null;
    } | null;
    remittance: {
        uuid: string;
        amount: number;
        currency: string;
        status: string;
        status_label: string;
        reference: string | null;
        awaiting: string[];
        rejection_reason: string | null;
        declared_at: string | null;
        declared_by: { uuid: string; name: string } | null;
        conductor_confirmed_at: string | null;
        conductor_confirmed_by: string | null;
        receiver_confirmed_at: string | null;
        receiver_confirmed_by: string | null;
        conductor: { uuid: string; name: string } | null;
        agency: { uuid: string; name: string } | null;
        created_at: string | null;
        allocations: {
            amount: number;
            receivable_uuid: string | null;
            payment_uuid: string | null;
            reservation_reference: string | null;
        }[];
    } | null;
    permissions: {
        canVerifyMomo: boolean;
        canRejectMomo: boolean;
        canReceiveRemittance: boolean;
        canRejectRemittance: boolean;
    };
};

export type CashSessionDetail = Omit<SaleCashSession, 'ledgers'> & {
    uuid: string;
    status: string;
    ledgers: CashSessionLedger[];
    openedAt?: string | null;
    submittedAt?: string | null;
    closedAt?: string | null;
    approvedAt?: string | null;
    approvedByName?: string | null;
    forceClosedAt?: string | null;
    forceClosedByName?: string | null;
    closingComment?: string | null;
    agentName?: string | null;
    agencyName?: string | null;
    cashRegister?: { uuid: string; code: string; label: string } | null;
    isStale?: boolean;
    isLateClosing?: boolean;
    isForced?: boolean;
    permissions?: {
        canApproveVariance: boolean;
        canForceClose: boolean;
        canApproveMovement: boolean;
    };
};

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    operation: CashOperationRow | null;
    sessionDetail: CashSessionDetail | null;
    operationDetail?: OperationBusinessDetail | null;
    isLoadingSession?: boolean;
    isLoadingOperation?: boolean;
    canApproveMovement?: boolean;
    filters?: Record<string, string | number>;
};

type DrawerAction = {
    key: string;
    label: string;
    icon: typeof Check;
    tone: 'success' | 'primary' | 'danger';
    onClick: () => void;
};

export function OperationDetailDrawer({
    open,
    onOpenChange,
    operation,
    sessionDetail,
    operationDetail = null,
    isLoadingSession = false,
    isLoadingOperation = false,
    canApproveMovement = false,
    filters = {},
}: Props) {
    const [manualTab, setManualTab] = useState<{
        key: string;
        tab: 'operation' | 'session';
    } | null>(null);
    const [rejectModalOpen, setRejectModalOpen] = useState(false);
    const [forceCloseModalOpen, setForceCloseModalOpen] = useState(false);
    const [rejectMomoTarget, setRejectMomoTarget] = useState<string | null>(
        null,
    );
    const [rejectRemittanceTarget, setRejectRemittanceTarget] = useState<
        string | null
    >(null);
    const [busy, setBusy] = useState(false);
    const recoveryRequest = useHttp<Record<string, string>>({});

    const runAction = (url: string) => {
        if (busy) {
            return;
        }

        setBusy(true);
        router.post(
            url,
            {},
            {
                preserveScroll: true,
                preserveState: true,
                onFinish: () => setBusy(false),
            },
        );
    };

    const runRecoveryAction = (
        url: string,
        data: Record<string, string> = {},
        successMessage: string,
    ) => {
        if (busy || recoveryRequest.processing) {
            return;
        }

        setBusy(true);
        recoveryRequest.reset();
        recoveryRequest.setData(data);
        void recoveryRequest
            .post(url, {
                onSuccess: () => {
                    toast.success(successMessage);
                    reloadCashOperationData();
                },
                onError: (errors) => toast.error(firstValidationError(errors)),
                onFinish: () => setBusy(false),
            })
            .catch((error) => {
                setBusy(false);
                notifyActionFailure(error);
            });
    };

    if (!operation) {
        return null;
    }

    const activeTab =
        manualTab?.key === operation.key
            ? manualTab.tab
            : operation.kind === 'lifecycle'
              ? 'session'
              : 'operation';
    const isMovement = operation.kind === 'movement';
    const isPendingMovement = isMovement && operation.status === 'pending';
    const isApprovedMovement = isMovement && operation.status === 'approved';
    const isRejectedMovement = isMovement && operation.status === 'rejected';

    const session = sessionDetail;
    const businessDetail =
        operationDetail?.key === operation.key ? operationDetail : null;

    const actions: DrawerAction[] = [];

    if (isPendingMovement && canApproveMovement) {
        actions.push(
            {
                key: 'approve-movement',
                label: 'Approuver le mouvement',
                icon: Check,
                tone: 'success',
                onClick: () => runAction(approve.url(operation.uuid)),
            },
            {
                key: 'reject-movement',
                label: 'Rejeter',
                icon: X,
                tone: 'danger',
                onClick: () => setRejectModalOpen(true),
            },
        );
    }

    if (
        businessDetail?.receivable &&
        businessDetail.permissions.canVerifyMomo
    ) {
        actions.push({
            key: 'verify-momo',
            label: 'Rapprocher le MoMo',
            icon: CheckCheck,
            tone: 'success',
            onClick: () =>
                businessDetail.receivable &&
                runRecoveryAction(
                    verifyRecoveryMomo.url(businessDetail.receivable.uuid),
                    { decision: 'verified' },
                    'Déclaration Mobile Money rapprochée.',
                ),
        });
    }

    if (
        businessDetail?.receivable &&
        businessDetail.permissions.canRejectMomo
    ) {
        actions.push({
            key: 'reject-momo',
            label: 'Rejeter le MoMo',
            icon: X,
            tone: 'danger',
            onClick: () =>
                businessDetail.receivable &&
                setRejectMomoTarget(businessDetail.receivable.uuid),
        });
    }

    if (
        businessDetail?.remittance &&
        businessDetail.permissions.canReceiveRemittance
    ) {
        actions.push({
            key: 'receive-remittance',
            label: 'Confirmer la réception',
            icon: Check,
            tone: 'success',
            onClick: () =>
                businessDetail.remittance &&
                runRecoveryAction(
                    receiveRecovery.url(businessDetail.remittance.uuid),
                    {},
                    'Réception du reversement confirmée.',
                ),
        });
    }

    if (
        businessDetail?.remittance &&
        businessDetail.permissions.canRejectRemittance
    ) {
        actions.push({
            key: 'reject-remittance',
            label: 'Rejeter le reversement',
            icon: X,
            tone: 'danger',
            onClick: () =>
                businessDetail.remittance &&
                setRejectRemittanceTarget(businessDetail.remittance.uuid),
        });
    }

    if (
        session?.status === 'pending_approval' &&
        session.permissions?.canApproveVariance
    ) {
        actions.push({
            key: 'approve-variance',
            label: 'Approuver l’écart',
            icon: CheckCheck,
            tone: 'primary',
            onClick: () => runAction(approveVariance.url(session.uuid)),
        });
    }

    if (session?.status === 'open' && session.permissions?.canForceClose) {
        actions.push({
            key: 'force-close',
            label: 'Clôturer de force',
            icon: ShieldAlert,
            tone: 'danger',
            onClick: () => setForceCloseModalOpen(true),
        });
    }

    const timeline = session
        ? [
              {
                  label: 'Ouverture',
                  at: session.openedAt ?? null,
                  detail: session.agentName ?? '',
                  done: session.openedAt != null,
              },
              {
                  label: 'Clôture soumise',
                  at: session.submittedAt ?? null,
                  detail: '',
                  done: session.submittedAt != null,
              },
              {
                  label: session.isForced ? 'Clôture forcée' : 'Clôture',
                  at: session.closedAt ?? session.forceClosedAt ?? null,
                  detail: session.isForced
                      ? `Par ${session.forceClosedByName ?? '—'}`
                      : session.isLateClosing
                        ? 'Clôture tardive'
                        : '',
                  done:
                      session.closedAt != null || session.forceClosedAt != null,
              },
              {
                  label: 'Écart approuvé',
                  at: session.approvedAt ?? null,
                  detail: session.approvedByName ?? '',
                  done: session.approvedAt != null,
              },
          ].filter(
              (step) =>
                  step.done ||
                  step.label === 'Ouverture' ||
                  session.status === 'open',
          )
        : [];

    return (
        <>
            <Sheet open={open} onOpenChange={onOpenChange}>
                <SheetContent
                    side="right"
                    className="flex h-full w-full flex-col gap-0 border-l border-border bg-card p-0 shadow-[-20px_0_60px_rgba(0,29,78,0.18)] sm:max-w-[36rem]"
                >
                    <SheetTitle className="sr-only">
                        Détail de l’opération de caisse
                    </SheetTitle>
                    <SheetDescription className="sr-only">
                        Visualisez et gérez le détail de l’opération ainsi que
                        la session de caisse associée.
                    </SheetDescription>

                    {/* Header */}
                    <div className="border-b border-border bg-card px-6 py-5">
                        <div className="flex items-start justify-between gap-4">
                            <div className="min-w-0 flex-1">
                                <div className="flex items-center gap-2">
                                    <span className="section-kicker">
                                        Journal de caisse
                                    </span>
                                    <span className="text-muted-foreground/40">
                                        /
                                    </span>
                                    <span className="text-[0.6875rem] font-bold text-muted-foreground uppercase">
                                        {isMovement
                                            ? 'Mouvement financier'
                                            : operation.kind === 'suivi'
                                              ? 'Suivi convoyeur'
                                              : 'Événement de session'}
                                    </span>
                                </div>
                                <h3 className="mt-1 truncate text-lg font-black tracking-tight text-foreground">
                                    {formatOperationEvent(operation)}
                                </h3>
                                <div className="mt-1 flex flex-wrap items-center gap-3 text-xs text-muted-foreground">
                                    <span className="flex items-center gap-1">
                                        <Clock className="size-3 text-gold" />
                                        {formatDateTime(operation.occurredAt)}
                                    </span>
                                    {operation.agentName && (
                                        <span className="flex items-center gap-1">
                                            <User className="size-3 text-gold" />
                                            {operation.agentName}
                                        </span>
                                    )}
                                </div>
                            </div>
                            <div className="flex items-center gap-2">
                                {operation.status ? (
                                    <StatusPill
                                        status={operation.status}
                                        label={operationStatusLabel(operation)}
                                    />
                                ) : operation.event ===
                                  'session_force_closed' ? (
                                    <KoraStatusBadge
                                        label="Forcée"
                                        tone="destructive"
                                    />
                                ) : null}
                            </div>
                        </div>

                        {/* Navigation Tabs */}
                        <div className="mt-4 flex gap-1 rounded-xl bg-muted/50 p-1">
                            <button
                                type="button"
                                onClick={() =>
                                    setManualTab({
                                        key: operation.key,
                                        tab: 'operation',
                                    })
                                }
                                className={cn(
                                    'flex flex-1 items-center justify-center gap-2 rounded-lg py-1.5 text-xs font-bold transition-all',
                                    activeTab === 'operation'
                                        ? 'bg-card text-foreground shadow-xs'
                                        : 'text-muted-foreground hover:text-foreground',
                                )}
                            >
                                <Receipt className="size-3.5" /> Opération
                            </button>
                            {operation.sessionUuid && (
                                <button
                                    type="button"
                                    onClick={() =>
                                        setManualTab({
                                            key: operation.key,
                                            tab: 'session',
                                        })
                                    }
                                    className={cn(
                                        'flex flex-1 items-center justify-center gap-2 rounded-lg py-1.5 text-xs font-bold transition-all',
                                        activeTab === 'session'
                                            ? 'bg-card text-foreground shadow-xs'
                                            : 'text-muted-foreground hover:text-foreground',
                                    )}
                                >
                                    <History className="size-3.5" /> Session &
                                    Journaux
                                </button>
                            )}
                        </div>
                    </div>

                    {/* Body Content */}
                    <div className="flex-1 space-y-6 overflow-y-auto px-6 py-6">
                        {activeTab === 'operation' ? (
                            <div className="space-y-6">
                                {/* Hero Operation Card */}
                                <div className="rounded-2xl border border-border bg-gradient-to-b from-muted/30 to-muted/10 p-5 shadow-xs">
                                    <div className="flex items-center justify-between gap-3">
                                        <div className="flex items-center gap-3">
                                            <span
                                                className={cn(
                                                    'grid size-11 place-items-center rounded-2xl shadow-xs',
                                                    isMovement
                                                        ? operation.direction ===
                                                          'in'
                                                            ? 'bg-emerald-500/15 text-emerald-600 dark:bg-emerald-500/20'
                                                            : 'bg-orange-500/15 text-orange-600 dark:bg-orange-500/20'
                                                        : 'bg-gold/15 text-gold',
                                                )}
                                            >
                                                {isMovement ? (
                                                    operation.direction ===
                                                    'in' ? (
                                                        <ArrowDownLeft
                                                            className="size-5"
                                                            strokeWidth={1.7}
                                                        />
                                                    ) : (
                                                        <ArrowUpRight
                                                            className="size-5"
                                                            strokeWidth={1.7}
                                                        />
                                                    )
                                                ) : (
                                                    <FileCheck
                                                        className="size-5"
                                                        strokeWidth={1.7}
                                                    />
                                                )}
                                            </span>
                                            <div>
                                                <span className="text-[0.6875rem] font-bold text-muted-foreground uppercase">
                                                    {isMovement
                                                        ? operation.direction ===
                                                          'in'
                                                            ? 'Encaissement net'
                                                            : 'Sortie de fonds'
                                                        : 'Type d’événement'}
                                                </span>
                                                <p className="text-base font-black text-foreground">
                                                    {formatOperationEvent(
                                                        operation,
                                                    )}
                                                </p>
                                            </div>
                                        </div>
                                        {isMovement &&
                                            operation.amount !== null && (
                                                <div className="text-right">
                                                    <span className="text-[0.6875rem] font-bold text-muted-foreground uppercase">
                                                        Montant
                                                    </span>
                                                    <p
                                                        className={cn(
                                                            'font-mono text-xl font-extrabold tracking-tight',
                                                            operation.direction ===
                                                                'in'
                                                                ? 'text-emerald-600'
                                                                : 'text-orange-600',
                                                        )}
                                                    >
                                                        {operation.direction ===
                                                        'in'
                                                            ? '+'
                                                            : '−'}
                                                        {formatMoney(
                                                            operation.amount,
                                                            'XOF',
                                                        )}
                                                    </p>
                                                </div>
                                            )}
                                    </div>
                                    {!isMovement && (
                                        <p className="mt-3 border-t border-black/[0.05] pt-3 text-[0.6875rem] leading-relaxed text-muted-foreground">
                                            {lifecycleDescriptions[
                                                operation.event
                                            ] ??
                                                'Événement du cycle de vie de la session de caisse.'}
                                        </p>
                                    )}
                                </div>

                                {isLoadingOperation && !businessDetail ? (
                                    <div className="space-y-3">
                                        <Skeleton className="h-28 w-full rounded-2xl" />
                                        <Skeleton className="h-36 w-full rounded-2xl" />
                                    </div>
                                ) : businessDetail ? (
                                    <>
                                        {businessDetail.sale && (
                                            <SaleBusinessSection
                                                sale={businessDetail.sale}
                                                payment={businessDetail.payment}
                                            />
                                        )}
                                        {businessDetail.receivable && (
                                            <ReceivableBusinessSection
                                                receivable={
                                                    businessDetail.receivable
                                                }
                                            />
                                        )}
                                        {businessDetail.remittance && (
                                            <RemittanceBusinessSection
                                                remittance={
                                                    businessDetail.remittance
                                                }
                                            />
                                        )}
                                    </>
                                ) : null}

                                {/* Contextual Alerts for Operations */}
                                {isPendingMovement && (
                                    <div className="rounded-2xl border border-amber-500/30 bg-amber-500/10 p-4 text-foreground">
                                        <div className="flex items-start gap-3">
                                            <Hourglass className="mt-0.5 size-4 shrink-0 text-amber-600" />
                                            <div className="flex-1">
                                                <strong className="block text-xs font-bold text-foreground">
                                                    Mouvement en attente de
                                                    validation
                                                </strong>
                                                <p className="mt-1 text-[0.6875rem] leading-relaxed text-muted-foreground">
                                                    Ce reversement ou
                                                    décaissement est soumis à
                                                    contrôle. Il ne modifiera le
                                                    solde constaté qu’après
                                                    approbation d’un
                                                    responsable.
                                                    {canApproveMovement &&
                                                        ' Utilisez les actions en bas du panneau pour valider ou rejeter.'}
                                                </p>
                                            </div>
                                        </div>
                                    </div>
                                )}

                                {isApprovedMovement && (
                                    <div className="rounded-2xl border border-emerald-500/30 bg-emerald-500/10 p-4 text-foreground">
                                        <div className="flex items-start gap-3">
                                            <CheckCheck className="mt-0.5 size-4 shrink-0 text-emerald-600" />
                                            <div>
                                                <strong className="block text-xs font-bold text-foreground">
                                                    Mouvement approuvé
                                                </strong>
                                                <p className="mt-0.5 text-[0.6875rem] leading-relaxed text-muted-foreground">
                                                    Cette opération a été
                                                    validée et intégrée dans le
                                                    journal de caisse.
                                                </p>
                                            </div>
                                        </div>
                                    </div>
                                )}

                                {isRejectedMovement && (
                                    <div className="rounded-2xl border border-destructive/30 bg-destructive/10 p-4 text-foreground">
                                        <div className="flex items-start gap-3">
                                            <ShieldAlert className="mt-0.5 size-4 shrink-0 text-destructive" />
                                            <div>
                                                <strong className="block text-xs font-bold text-destructive">
                                                    Mouvement rejeté
                                                </strong>
                                                <p className="mt-0.5 text-[0.6875rem] leading-relaxed text-muted-foreground">
                                                    Cette opération a été
                                                    refusée lors du contrôle et
                                                    n’a pas impacté le solde de
                                                    caisse.
                                                </p>
                                            </div>
                                        </div>
                                    </div>
                                )}

                                {/* Bento Metadata Grid */}
                                <div className="grid grid-cols-2 gap-3">
                                    <div className="rounded-xl border border-border bg-muted/20 p-3.5">
                                        <div className="flex items-center gap-2 text-muted-foreground">
                                            <Calendar className="size-3.5 text-gold" />
                                            <span className="text-[0.6875rem] font-bold tracking-wider uppercase">
                                                Date & Heure
                                            </span>
                                        </div>
                                        <p className="mt-2 text-sm font-extrabold text-foreground">
                                            {formatDateTime(
                                                operation.occurredAt,
                                            )}
                                        </p>
                                        <span className="mt-0.5 inline-block text-[0.65rem] font-semibold text-muted-foreground">
                                            Journée comptable :{' '}
                                            {formatDate(operation.businessDate)}
                                        </span>
                                    </div>

                                    <div className="rounded-xl border border-border bg-muted/20 p-3.5">
                                        <div className="flex items-center gap-2 text-muted-foreground">
                                            {operation.channel === 'cash' ? (
                                                <Banknote className="size-3.5 text-gold" />
                                            ) : (
                                                <Smartphone className="size-3.5 text-gold" />
                                            )}
                                            <span className="text-[0.6875rem] font-bold tracking-wider uppercase">
                                                Canal de règlement
                                            </span>
                                        </div>
                                        <p className="mt-2 text-sm font-extrabold text-foreground">
                                            {operationChannelLabel(operation)}
                                        </p>
                                        <span className="mt-0.5 inline-block text-[0.65rem] font-semibold text-muted-foreground">
                                            {operation.channel === 'cash'
                                                ? 'Caisse physique'
                                                : (networkLabels[
                                                      operation.channel ?? ''
                                                  ] ?? 'Mobile Money')}
                                        </span>
                                    </div>

                                    <div className="rounded-xl border border-border bg-muted/20 p-3.5">
                                        <div className="flex items-center gap-2 text-muted-foreground">
                                            <Hash className="size-3.5 text-gold" />
                                            <span className="text-[0.6875rem] font-bold tracking-wider uppercase">
                                                Référence
                                            </span>
                                        </div>
                                        <p className="mt-2 font-mono text-sm font-extrabold text-foreground">
                                            {operation.reference ?? '—'}
                                        </p>
                                        <span className="mt-0.5 inline-block text-[0.65rem] font-semibold text-muted-foreground">
                                            Identifiant interne
                                        </span>
                                    </div>

                                    <div className="rounded-xl border border-border bg-muted/20 p-3.5">
                                        <div className="flex items-center gap-2 text-muted-foreground">
                                            <User className="size-3.5 text-gold" />
                                            <span className="text-[0.6875rem] font-bold tracking-wider uppercase">
                                                Agent opérateur
                                            </span>
                                        </div>
                                        <p className="mt-2 text-sm font-extrabold text-foreground">
                                            {operation.agentName ?? '—'}
                                        </p>
                                        <span className="mt-0.5 inline-block text-[0.65rem] font-semibold text-muted-foreground">
                                            Responsable du mouvement
                                        </span>
                                    </div>
                                </div>
                            </div>
                        ) : (
                            /* Tab Session */
                            <div className="space-y-6">
                                {isLoadingSession || !session ? (
                                    <div className="space-y-4">
                                        <Skeleton className="h-24 w-full rounded-2xl" />
                                        <div className="grid grid-cols-2 gap-3">
                                            <Skeleton className="h-20 rounded-xl" />
                                            <Skeleton className="h-20 rounded-xl" />
                                        </div>
                                        <Skeleton className="h-40 w-full rounded-2xl" />
                                    </div>
                                ) : (
                                    <>
                                        {/* Session Top Header Card */}
                                        <div className="rounded-2xl border border-border bg-gradient-to-b from-muted/30 to-muted/10 p-5 shadow-xs">
                                            <div className="flex flex-wrap items-center justify-between gap-3">
                                                <div>
                                                    <span className="section-kicker">
                                                        Journée de caisse
                                                    </span>
                                                    <h4 className="mt-0.5 text-base font-black text-foreground">
                                                        Session du{' '}
                                                        {formatDate(
                                                            session.businessDate,
                                                        )}
                                                    </h4>
                                                    <p className="mt-0.5 flex items-center gap-2 text-xs text-muted-foreground">
                                                        <span>
                                                            {session.agentName ??
                                                                '—'}
                                                        </span>
                                                        <span>·</span>
                                                        <span>
                                                            {session.agencyName ??
                                                                '—'}
                                                        </span>
                                                        {session.cashRegister && (
                                                            <>
                                                                <span>·</span>
                                                                <span>
                                                                    {
                                                                        session
                                                                            .cashRegister
                                                                            .code
                                                                    }{' '}
                                                                    {
                                                                        session
                                                                            .cashRegister
                                                                            .label
                                                                    }
                                                                </span>
                                                            </>
                                                        )}
                                                    </p>
                                                </div>
                                                <StatusPill
                                                    status={session.status}
                                                />
                                            </div>
                                        </div>

                                        {/* Session Contextual Alerts */}
                                        {(session.isStale ||
                                            session.isForced ||
                                            session.isLateClosing ||
                                            session.status ===
                                                'pending_approval') && (
                                            <div className="space-y-3">
                                                {session.isStale && (
                                                    <div className="flex items-start gap-3 rounded-2xl border border-amber-500/30 bg-amber-500/10 p-4 text-xs">
                                                        <AlertTriangle className="mt-0.5 size-4 shrink-0 text-amber-600" />
                                                        <div>
                                                            <strong className="block font-bold text-foreground">
                                                                Session non
                                                                clôturée
                                                            </strong>
                                                            <p className="mt-0.5 text-[0.6875rem] leading-relaxed text-muted-foreground">
                                                                Cette session
                                                                est restée
                                                                ouverte après sa
                                                                journée. Elle
                                                                bloque la caisse
                                                                jusqu’à sa
                                                                clôture.
                                                                {session
                                                                    .permissions
                                                                    ?.canForceClose &&
                                                                    ' Vous pouvez la clôturer de force depuis la barre d’actions ci-dessous.'}
                                                            </p>
                                                        </div>
                                                    </div>
                                                )}

                                                {session.isForced && (
                                                    <div className="flex items-start gap-3 rounded-2xl border border-destructive/30 bg-destructive/10 p-4 text-xs">
                                                        <ShieldAlert className="mt-0.5 size-4 shrink-0 text-destructive" />
                                                        <div>
                                                            <strong className="block font-bold text-destructive">
                                                                Session clôturée
                                                                de force par{' '}
                                                                {session.forceClosedByName ??
                                                                    'un superviseur'}
                                                            </strong>
                                                            <p className="mt-0.5 text-[0.6875rem] leading-relaxed text-muted-foreground">
                                                                Motif :{' '}
                                                                {session.closingComment ??
                                                                    'Aucun motif renseigné.'}
                                                            </p>
                                                        </div>
                                                    </div>
                                                )}

                                                {!session.isForced &&
                                                    session.isLateClosing && (
                                                        <div className="flex items-start gap-3 rounded-2xl border border-blue-500/30 bg-blue-500/10 p-4 text-xs">
                                                            <Clock className="mt-0.5 size-4 shrink-0 text-blue-600" />
                                                            <div>
                                                                <strong className="block font-bold text-foreground">
                                                                    Clôture
                                                                    tardive
                                                                </strong>
                                                                <p className="mt-0.5 text-[0.6875rem] leading-relaxed text-muted-foreground">
                                                                    La clôture a
                                                                    été
                                                                    enregistrée
                                                                    après la
                                                                    date
                                                                    initiale de
                                                                    la session.
                                                                </p>
                                                            </div>
                                                        </div>
                                                    )}

                                                {session.status ===
                                                    'pending_approval' && (
                                                    <div className="flex items-start gap-3 rounded-2xl border border-amber-500/30 bg-amber-500/10 p-4 text-xs">
                                                        <CircleAlert className="mt-0.5 size-4 shrink-0 text-gold" />
                                                        <div className="flex-1">
                                                            <strong className="block font-bold text-foreground">
                                                                Écart détecté à
                                                                la clôture
                                                            </strong>
                                                            <p className="mt-0.5 text-[0.6875rem] leading-relaxed text-muted-foreground">
                                                                {session.closingComment
                                                                    ? `Commentaire : ${session.closingComment}`
                                                                    : 'En attente de validation par un responsable.'}
                                                                {session
                                                                    .permissions
                                                                    ?.canApproveVariance &&
                                                                    ' Vous pouvez approuver cet écart depuis la barre d’actions ci-dessous.'}
                                                            </p>
                                                        </div>
                                                    </div>
                                                )}
                                            </div>
                                        )}

                                        {/* Actions for Session */}
                                        <div className="flex flex-wrap items-center gap-2">
                                            <a
                                                href={exportCash.url({
                                                    query: {
                                                        ...filters,
                                                        session_uuid:
                                                            session.uuid,
                                                    },
                                                })}
                                                className="btn btn-ghost gap-1.5 border border-border text-xs font-bold text-foreground"
                                            >
                                                <Download className="size-3.5 text-gold" />
                                                Exporter le relevé (CSV)
                                            </a>
                                        </div>

                                        {/* Timeline */}
                                        <div className="rounded-2xl border border-border bg-muted/20 p-4">
                                            <span className="text-[0.6875rem] font-bold tracking-wider text-muted-foreground uppercase">
                                                Chronologie de la session
                                            </span>
                                            <div className="mt-3 flex flex-wrap items-center gap-2">
                                                {timeline.map((step) => (
                                                    <div
                                                        key={step.label}
                                                        className={cn(
                                                            'flex items-center gap-2 rounded-xl border border-black/[0.04] px-3 py-2 text-xs',
                                                            step.done
                                                                ? 'bg-card text-foreground'
                                                                : 'bg-muted/40 text-muted-foreground opacity-60',
                                                        )}
                                                    >
                                                        <span
                                                            className={cn(
                                                                'grid size-4 place-items-center rounded-full',
                                                                step.done
                                                                    ? 'bg-emerald-500/15 text-emerald-600'
                                                                    : 'bg-muted text-muted-foreground',
                                                            )}
                                                        >
                                                            <Check className="size-2.5" />
                                                        </span>
                                                        <div>
                                                            <p className="text-[0.6875rem] font-bold">
                                                                {step.label}
                                                            </p>
                                                            <p className="text-[0.625rem] text-muted-foreground">
                                                                {step.done
                                                                    ? `${formatDateTime(step.at)}${step.detail ? ` · ${step.detail}` : ''}`
                                                                    : 'En attente'}
                                                            </p>
                                                        </div>
                                                    </div>
                                                ))}
                                            </div>
                                        </div>

                                        {/* Ledgers Breakdown Cards */}
                                        <div className="space-y-3">
                                            <div className="flex items-center justify-between">
                                                <span className="text-[0.6875rem] font-bold tracking-wider text-muted-foreground uppercase">
                                                    Sous-journaux & Comptes (
                                                    {session.ledgers.length})
                                                </span>
                                            </div>
                                            <div className="space-y-3">
                                                {session.ledgers.map(
                                                    (ledger) => (
                                                        <DrawerLedgerCard
                                                            key={ledger.uuid}
                                                            ledger={ledger}
                                                        />
                                                    ),
                                                )}
                                            </div>
                                        </div>
                                    </>
                                )}
                            </div>
                        )}
                    </div>

                    {/* Sticky Validation Actions */}
                    {actions.length > 0 && (
                        <div className="shrink-0 border-t border-border bg-muted/30 px-6 py-4">
                            <div className="mb-2.5 flex items-center gap-1.5">
                                <ShieldCheck className="size-3.5 text-gold" />
                                <span className="text-[0.625rem] font-black tracking-wider text-muted-foreground uppercase">
                                    Actions de validation
                                </span>
                            </div>
                            <div className="flex flex-wrap gap-2">
                                {actions.map((action) => (
                                    <button
                                        key={action.key}
                                        type="button"
                                        disabled={busy}
                                        onClick={action.onClick}
                                        className={cn(
                                            'btn gap-1.5 text-xs font-black disabled:cursor-not-allowed disabled:opacity-55',
                                            action.tone === 'success' &&
                                                'btn-success',
                                            action.tone === 'primary' &&
                                                'btn-primary',
                                            action.tone === 'danger' &&
                                                'btn-danger',
                                        )}
                                    >
                                        <action.icon className="size-3.5" />
                                        {busy ? 'Traitement…' : action.label}
                                    </button>
                                ))}
                            </div>
                        </div>
                    )}
                </SheetContent>
            </Sheet>

            {/* Modal de Rejet de Mouvement */}
            {rejectModalOpen && operation && (
                <RejectMovementModal
                    operationUuid={operation.uuid}
                    onClose={() => setRejectModalOpen(false)}
                />
            )}

            {/* Modal de Clôture Forcée */}
            {forceCloseModalOpen && session && (
                <ForceCloseModal
                    sessionUuid={session.uuid}
                    onClose={() => setForceCloseModalOpen(false)}
                />
            )}

            {rejectMomoTarget && (
                <RejectMomoModal
                    receivableUuid={rejectMomoTarget}
                    onClose={() => setRejectMomoTarget(null)}
                />
            )}

            {rejectRemittanceTarget && (
                <RejectRemittanceModal
                    remittanceUuid={rejectRemittanceTarget}
                    onClose={() => setRejectRemittanceTarget(null)}
                />
            )}
        </>
    );
}

type SaleDetail = NonNullable<OperationBusinessDetail['sale']>;
type PaymentDetail = NonNullable<OperationBusinessDetail['payment']>;
type ReceivableDetail = NonNullable<OperationBusinessDetail['receivable']>;
type RemittanceDetail = NonNullable<OperationBusinessDetail['remittance']>;

const reservationStatusLabels: Record<string, string> = {
    held: 'Réservée',
    assistance_pending: 'Assistance en attente',
    confirmed: 'Confirmée',
    paid: 'Payée',
    ticketed: 'Billetterie émise',
    boarded: 'Embarquée',
    cancelled: 'Annulée',
    expired: 'Expirée',
    unavailable: 'Indisponible',
};

const paymentMethodLabels: Record<string, string> = {
    cash: 'Espèces',
    mobile_money: 'Mobile Money',
    card: 'Carte bancaire',
    wallet: 'Wallet',
    company_credit: 'Crédit entreprise',
};

const receivableStatusLabels: Record<string, string> = {
    pending: 'À traiter',
    partially_remitted: 'Partiellement reversée',
    settled: 'Soldée',
    rejected: 'Rejetée',
};

function formatStopLabel(
    stop: { name: string | null; city: string | null } | null,
): string {
    if (!stop) {
        return 'Non renseigné';
    }

    return (
        [stop.city, stop.name].filter(Boolean).join(' · ') || 'Non renseigné'
    );
}

function SaleBusinessSection({
    sale,
    payment,
}: {
    sale: SaleDetail;
    payment: PaymentDetail | null;
}) {
    return (
        <section className="rounded-2xl border border-border bg-card p-4 shadow-2xs">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <span className="section-kicker">Vente liée</span>
                    <h4 className="mt-1 text-base font-black text-foreground">
                        {sale.reference}
                    </h4>
                    <p className="mt-0.5 text-[0.6875rem] text-muted-foreground">
                        {sale.channelLabel ?? 'Vente'} · {sale.ticketCount}{' '}
                        billet{sale.ticketCount > 1 ? 's' : ''}
                    </p>
                </div>
                <div className="text-right">
                    <KoraStatusBadge
                        label={
                            reservationStatusLabels[sale.status] ?? sale.status
                        }
                        variant="solid"
                        tone={
                            sale.status === 'cancelled' ||
                            sale.status === 'expired'
                                ? 'destructive'
                                : 'navy'
                        }
                    />
                    <p className="mt-1 font-mono text-lg font-black text-foreground">
                        {formatMoney(sale.totalAmount, sale.currency)}
                    </p>
                </div>
            </div>

            <div className="mt-4 grid grid-cols-1 gap-2.5 sm:grid-cols-3">
                <SaleFact icon={User} label="Vendeur" value={sale.sellerName} />
                <SaleFact
                    icon={Banknote}
                    label="Agence"
                    value={sale.agencyName}
                />
                <SaleFact
                    icon={Users}
                    label="Payeur"
                    value={sale.payerName}
                    detail={sale.payerPhone}
                />
            </div>

            <div className="mt-4 space-y-2.5">
                <span className="text-[0.625rem] font-black tracking-wider text-muted-foreground uppercase">
                    Itinéraire & places
                </span>
                {sale.legs.map((leg, index) => (
                    <div
                        key={`${leg.lineCode ?? 'leg'}-${index}`}
                        className="rounded-xl border border-border bg-muted/20 p-3"
                    >
                        <div className="flex items-start gap-2.5">
                            <span className="grid size-8 shrink-0 place-items-center rounded-lg bg-[var(--kora)]/10 text-[var(--kora)]">
                                <Route className="size-4" strokeWidth={1.7} />
                            </span>
                            <div className="min-w-0 flex-1">
                                <p className="text-xs font-black text-foreground">
                                    {leg.lineName ?? 'Ligne non renseignée'}
                                </p>
                                <p className="mt-0.5 text-[0.6875rem] leading-5 text-muted-foreground">
                                    {formatStopLabel(leg.origin)} vers{' '}
                                    {formatStopLabel(leg.destination)}
                                </p>
                                <div className="mt-1.5 flex flex-wrap gap-x-3 gap-y-1 text-[0.625rem] font-semibold text-muted-foreground">
                                    <span className="inline-flex items-center gap-1">
                                        <Clock className="size-3 text-gold" />
                                        {leg.scheduledAt
                                            ? formatDateTime(leg.scheduledAt)
                                            : 'Horaire non renseigné'}
                                    </span>
                                    <span className="inline-flex items-center gap-1">
                                        <Armchair className="size-3 text-gold" />
                                        {leg.seatCodes.length > 0
                                            ? `Places ${leg.seatCodes.join(', ')}`
                                            : 'Places non renseignées'}
                                    </span>
                                </div>
                            </div>
                        </div>
                    </div>
                ))}
            </div>

            <div className="mt-4 space-y-2">
                <span className="text-[0.625rem] font-black tracking-wider text-muted-foreground uppercase">
                    Passagers
                </span>
                <div className="space-y-2">
                    {sale.passengers.map((passenger) => (
                        <div
                            key={passenger.uuid}
                            className="flex flex-wrap items-center justify-between gap-2 rounded-xl bg-muted/25 px-3 py-2.5"
                        >
                            <div className="min-w-0">
                                <p className="text-xs font-black text-foreground">
                                    {passenger.name || 'Passager non renseigné'}
                                </p>
                                <p className="text-[0.625rem] text-muted-foreground">
                                    {passenger.phone ??
                                        'Téléphone non renseigné'}
                                </p>
                            </div>
                            <div className="flex flex-wrap items-center gap-1.5 text-[0.625rem] font-bold">
                                {passenger.seatCodes.map((seat) => (
                                    <span
                                        key={`${passenger.uuid}-${seat}`}
                                        className="rounded-md bg-[var(--kora)] px-1.5 py-0.5 text-white"
                                    >
                                        {seat}
                                    </span>
                                ))}
                                {passenger.ticketShortCodes.map((ticket) => (
                                    <span
                                        key={`${passenger.uuid}-${ticket}`}
                                        className="inline-flex items-center gap-1 rounded-md bg-gold px-1.5 py-0.5 text-white"
                                    >
                                        <Ticket className="size-2.5" />
                                        {ticket}
                                    </span>
                                ))}
                            </div>
                        </div>
                    ))}
                </div>
            </div>

            {payment && (
                <div className="mt-4 rounded-xl border border-border bg-muted/20 p-3">
                    <span className="text-[0.625rem] font-black tracking-wider text-muted-foreground uppercase">
                        Encaissement
                    </span>
                    <div className="mt-2 grid grid-cols-2 gap-3 text-xs">
                        <div>
                            <span className="text-[0.625rem] text-muted-foreground">
                                Méthode
                            </span>
                            <p className="font-bold text-foreground">
                                {payment.method
                                    ? (paymentMethodLabels[payment.method] ??
                                      payment.method)
                                    : 'Non renseignée'}
                            </p>
                        </div>
                        <div>
                            <span className="text-[0.625rem] text-muted-foreground">
                                Référence paiement
                            </span>
                            <p className="font-mono font-bold break-all text-foreground">
                                {payment.providerReference ??
                                    payment.uuid.slice(0, 8).toUpperCase()}
                            </p>
                        </div>
                        {payment.cashReceivedAmount !== null && (
                            <div>
                                <span className="text-[0.625rem] text-muted-foreground">
                                    Montant reçu
                                </span>
                                <p className="font-bold text-foreground">
                                    {formatMoney(
                                        payment.cashReceivedAmount,
                                        payment.currency,
                                    )}
                                </p>
                            </div>
                        )}
                        {payment.changeAmount !== null && (
                            <div>
                                <span className="text-[0.625rem] text-muted-foreground">
                                    Monnaie rendue
                                </span>
                                <p className="font-bold text-foreground">
                                    {formatMoney(
                                        payment.changeAmount,
                                        payment.currency,
                                    )}
                                </p>
                            </div>
                        )}
                    </div>
                </div>
            )}
        </section>
    );
}

function SaleFact({
    icon: Icon,
    label,
    value,
    detail,
}: {
    icon: typeof User;
    label: string;
    value: string | null;
    detail?: string | null;
}) {
    return (
        <div className="rounded-xl bg-muted/25 p-3">
            <div className="flex items-center gap-1.5 text-muted-foreground">
                <Icon className="size-3.5 text-gold" />
                <span className="text-[0.625rem] font-black tracking-wider uppercase">
                    {label}
                </span>
            </div>
            <p className="mt-1.5 text-xs font-black text-foreground">
                {value ?? 'Non renseigné'}
            </p>
            {detail && (
                <p className="mt-0.5 text-[0.625rem] text-muted-foreground">
                    {detail}
                </p>
            )}
        </div>
    );
}

function ReceivableBusinessSection({
    receivable,
}: {
    receivable: ReceivableDetail;
}) {
    const isMomo = receivable.kind === 'momo_declared';

    return (
        <section className="rounded-2xl border border-sky-500/20 bg-sky-500/[0.045] p-4">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <span className="section-kicker">Suivi convoyeur</span>
                    <h4 className="mt-1 text-base font-black text-foreground">
                        {isMomo
                            ? 'Déclaration Mobile Money'
                            : 'Espèces à récupérer'}
                    </h4>
                    <p className="mt-0.5 text-[0.6875rem] text-muted-foreground">
                        {receivable.conductorName ?? 'Convoyeur non renseigné'}{' '}
                        · {receivable.agencyName ?? 'Agence non renseignée'}
                    </p>
                </div>
                <div className="text-right">
                    <KoraStatusBadge
                        label={
                            receivableStatusLabels[receivable.status] ??
                            receivable.status
                        }
                        variant="solid"
                        tone={
                            receivable.status === 'settled'
                                ? 'navy'
                                : receivable.status === 'rejected'
                                  ? 'destructive'
                                  : 'blue'
                        }
                    />
                    <p className="mt-1 font-mono text-lg font-black text-foreground">
                        {formatMoney(receivable.amount, receivable.currency)}
                    </p>
                </div>
            </div>

            <div className="mt-4 grid grid-cols-2 gap-2.5">
                {isMomo ? (
                    <>
                        <ReceivableFact
                            label="Rapprochement"
                            value={
                                receivable.verificationStatus === 'verified'
                                    ? 'Vérifié'
                                    : receivable.verificationStatus ===
                                        'rejected'
                                      ? 'Rejeté'
                                      : 'À vérifier'
                            }
                        />
                        <ReceivableFact
                            label="Vérifié par"
                            value={receivable.verifierName}
                            detail={
                                receivable.verifiedAt
                                    ? formatDateTime(receivable.verifiedAt)
                                    : null
                            }
                        />
                    </>
                ) : (
                    <>
                        <ReceivableFact
                            label="Déjà récupéré"
                            value={formatMoney(
                                receivable.remittedAmount ?? 0,
                                receivable.currency,
                            )}
                        />
                        <ReceivableFact
                            label="Reste dû"
                            value={formatMoney(
                                receivable.outstandingAmount ??
                                    receivable.amount,
                                receivable.currency,
                            )}
                        />
                        <ReceivableFact
                            label="Reversement en cours"
                            value={formatMoney(
                                receivable.declaredPendingAmount ?? 0,
                                receivable.currency,
                            )}
                        />
                        <ReceivableFact
                            label="Encore déclarable"
                            value={formatMoney(
                                receivable.availableAmount ?? 0,
                                receivable.currency,
                            )}
                        />
                    </>
                )}
            </div>

            {(receivable.lineName || receivable.scheduledAt) && (
                <p className="mt-3 rounded-xl bg-card/80 px-3 py-2 text-[0.6875rem] font-semibold text-muted-foreground">
                    Départ : {receivable.lineName ?? 'Non renseigné'} ·{' '}
                    {receivable.scheduledAt
                        ? formatDateTime(receivable.scheduledAt)
                        : 'Horaire non renseigné'}
                </p>
            )}

            {receivable.verificationNote && (
                <p className="mt-3 rounded-xl bg-card/80 px-3 py-2 text-[0.6875rem] leading-5 text-muted-foreground">
                    Note de rapprochement : {receivable.verificationNote}
                </p>
            )}
        </section>
    );
}

function ReceivableFact({
    label,
    value,
    detail,
}: {
    label: string;
    value: string | null;
    detail?: string | null;
}) {
    return (
        <div className="rounded-xl bg-card/80 p-3">
            <span className="text-[0.625rem] font-black tracking-wider text-muted-foreground uppercase">
                {label}
            </span>
            <p className="mt-1 text-xs font-black text-foreground">
                {value ?? 'Non renseigné'}
            </p>
            {detail && (
                <p className="mt-0.5 text-[0.625rem] text-muted-foreground">
                    {detail}
                </p>
            )}
        </div>
    );
}

function RemittanceBusinessSection({
    remittance,
}: {
    remittance: RemittanceDetail;
}) {
    const steps = [
        {
            label: 'Déclaration',
            at: remittance.declared_at,
            actor: remittance.declared_by?.name ?? null,
        },
        {
            label: 'Confirmation convoyeur',
            at: remittance.conductor_confirmed_at,
            actor: remittance.conductor_confirmed_by,
        },
        {
            label: 'Réception agence',
            at: remittance.receiver_confirmed_at,
            actor: remittance.receiver_confirmed_by,
        },
    ];

    return (
        <section className="rounded-2xl border border-emerald-500/20 bg-emerald-500/[0.045] p-4">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <span className="section-kicker">Reversement</span>
                    <h4 className="mt-1 text-base font-black text-foreground">
                        {remittance.conductor?.name ??
                            'Convoyeur non renseigné'}
                    </h4>
                    <p className="mt-0.5 text-[0.6875rem] text-muted-foreground">
                        {remittance.agency?.name ?? 'Agence non renseignée'}
                        {remittance.reference
                            ? ` · Référence ${remittance.reference}`
                            : ''}
                    </p>
                </div>
                <div className="text-right">
                    <KoraStatusBadge
                        label={remittance.status_label}
                        variant="solid"
                        tone={
                            remittance.status === 'confirmed'
                                ? 'navy'
                                : remittance.status === 'rejected'
                                  ? 'destructive'
                                  : 'blue'
                        }
                    />
                    <p className="mt-1 font-mono text-lg font-black text-foreground">
                        {formatMoney(remittance.amount, remittance.currency)}
                    </p>
                </div>
            </div>

            <div className="mt-4 space-y-2">
                {steps.map((step) => (
                    <div
                        key={step.label}
                        className="flex items-center gap-2.5 rounded-xl bg-card/80 px-3 py-2"
                    >
                        <span
                            className={cn(
                                'grid size-5 place-items-center rounded-full',
                                step.at
                                    ? 'bg-emerald-500/15 text-emerald-600'
                                    : 'bg-muted text-muted-foreground',
                            )}
                        >
                            <Check className="size-3" />
                        </span>
                        <div className="min-w-0 flex-1">
                            <p className="text-xs font-black text-foreground">
                                {step.label}
                            </p>
                            <p className="text-[0.625rem] text-muted-foreground">
                                {step.at
                                    ? `${formatDateTime(step.at)}${step.actor ? ` · ${step.actor}` : ''}`
                                    : 'En attente'}
                            </p>
                        </div>
                    </div>
                ))}
            </div>

            {remittance.rejection_reason && (
                <p className="mt-3 rounded-xl bg-destructive/10 px-3 py-2 text-[0.6875rem] leading-5 text-destructive">
                    Motif du rejet : {remittance.rejection_reason}
                </p>
            )}

            {remittance.allocations.length > 0 && (
                <div className="mt-4">
                    <span className="text-[0.625rem] font-black tracking-wider text-muted-foreground uppercase">
                        Ventes couvertes
                    </span>
                    <div className="mt-2 space-y-1.5">
                        {remittance.allocations.map((allocation, index) => (
                            <div
                                key={`${allocation.receivable_uuid ?? 'allocation'}-${index}`}
                                className="flex items-center justify-between gap-3 rounded-xl bg-card/80 px-3 py-2 text-xs"
                            >
                                <span className="font-bold text-foreground">
                                    {allocation.reservation_reference ??
                                        'Vente non identifiée'}
                                </span>
                                <span className="font-mono font-black text-foreground">
                                    {formatMoney(
                                        allocation.amount,
                                        remittance.currency,
                                    )}
                                </span>
                            </div>
                        ))}
                    </div>
                </div>
            )}
        </section>
    );
}

function DrawerLedgerCard({ ledger }: { ledger: CashSessionLedger }) {
    const isCash = ledger.kind === 'cash';
    const brand = isCash
        ? { key: 'cash', mark: '₣' }
        : (networkBrands[ledger.account?.network ?? ''] ?? {
              key: 'default',
              mark: 'MM',
          });

    return (
        <div className="rounded-2xl border border-border bg-card p-4 shadow-2xs">
            <div className="flex items-center justify-between gap-3">
                <div className="flex items-center gap-2.5">
                    <span className="grid size-8 place-items-center rounded-xl bg-gold/15 text-xs font-black text-gold">
                        {brand.mark}
                    </span>
                    <div>
                        <p className="text-xs font-black text-foreground">
                            {isCash
                                ? 'Espèces'
                                : (networkLabels[
                                      ledger.account?.network ?? ''
                                  ] ?? 'Mobile Money')}
                        </p>
                        <small className="text-[0.625rem] text-muted-foreground">
                            {isCash
                                ? 'Caisse physique'
                                : (ledger.account?.accountIdentifier ??
                                  ledger.account?.label)}
                        </small>
                    </div>
                </div>
                <StatusPill status={ledger.status} />
            </div>

            <div className="mt-3 grid grid-cols-3 gap-2 rounded-xl bg-muted/30 p-2.5 text-center text-xs">
                <div>
                    <span className="block text-[0.625rem] text-muted-foreground uppercase">
                        Ouverture
                    </span>
                    <strong className="font-mono text-xs font-bold text-foreground">
                        {formatMoney(ledger.openingBalance, 'XOF')}
                    </strong>
                </div>
                <div>
                    <span className="block text-[0.625rem] text-muted-foreground uppercase">
                        Entrées
                    </span>
                    <strong className="font-mono text-xs font-bold text-emerald-600">
                        +{formatMoney(ledger.inflows, 'XOF')}
                    </strong>
                </div>
                <div>
                    <span className="block text-[0.625rem] text-muted-foreground uppercase">
                        Sorties
                    </span>
                    <strong className="font-mono text-xs font-bold text-orange-600">
                        −{formatMoney(ledger.outflows, 'XOF')}
                    </strong>
                </div>
            </div>

            <div className="mt-2.5 grid grid-cols-3 gap-2 border-t border-black/[0.04] pt-2.5 text-center text-xs">
                <div>
                    <span className="block text-[0.625rem] text-muted-foreground uppercase">
                        Attendu
                    </span>
                    <strong className="font-mono text-xs font-bold text-foreground">
                        {formatMoney(ledger.expectedBalance, 'XOF')}
                    </strong>
                </div>
                <div>
                    <span className="block text-[0.625rem] text-muted-foreground uppercase">
                        Constaté
                    </span>
                    <strong className="font-mono text-xs font-bold text-foreground">
                        {ledger.actualBalance !== null
                            ? formatMoney(ledger.actualBalance, 'XOF')
                            : 'Non contrôlé'}
                    </strong>
                </div>
                <div>
                    <span className="block text-[0.625rem] text-muted-foreground uppercase">
                        Écart
                    </span>
                    <strong
                        className={cn(
                            'font-mono text-xs font-bold',
                            ledger.variance !== null && ledger.variance !== 0
                                ? 'text-destructive'
                                : 'text-muted-foreground',
                        )}
                    >
                        {ledger.variance !== null
                            ? formatMoney(ledger.variance, 'XOF')
                            : '—'}
                    </strong>
                </div>
            </div>

            {/* Media Evidences */}
            <div className="mt-3 space-y-2 border-t border-black/[0.04] pt-2">
                <EvidenceGallery
                    title="Preuve d’ouverture"
                    media={ledger.openingMedia ?? []}
                />
                <EvidenceGallery
                    title="Preuve de clôture"
                    media={ledger.closingMedia ?? []}
                />
            </div>
        </div>
    );
}

function EvidenceGallery({
    title,
    media,
}: {
    title: string;
    media: SaleCashMedia[];
}) {
    const [lightbox, setLightbox] = useState<SaleCashMedia | null>(null);

    if (media.length === 0) {
        return null;
    }

    return (
        <div>
            <span className="text-[0.625rem] font-bold tracking-wider text-muted-foreground uppercase">
                {title}
            </span>
            <div className="mt-1.5 flex flex-wrap gap-2">
                {media.map((item) =>
                    item.thumbUrl ? (
                        <button
                            key={item.uuid}
                            type="button"
                            onClick={() => setLightbox(item)}
                            className="group relative size-16 shrink-0 overflow-hidden rounded-xl border border-border bg-muted/40 transition hover:border-gold/50 hover:ring-2 hover:ring-gold/30"
                            aria-label={`Agrandir ${item.name}`}
                        >
                            <img
                                src={item.thumbUrl}
                                alt={item.name}
                                loading="lazy"
                                className="size-full object-cover"
                            />
                            <span className="absolute inset-0 grid place-items-center bg-black/0 opacity-0 transition group-hover:bg-black/35 group-hover:opacity-100">
                                <Expand className="size-4 text-white" />
                            </span>
                        </button>
                    ) : (
                        <a
                            key={item.uuid}
                            href={item.url}
                            target="_blank"
                            rel="noreferrer"
                            className="flex items-center gap-1.5 rounded-lg border border-border bg-muted/40 px-2.5 py-1.5 text-[0.6875rem] font-bold text-foreground transition-colors hover:bg-muted"
                        >
                            <ImageIcon className="size-3.5 text-gold" />
                            <span className="max-w-[140px] truncate">
                                {item.name}
                            </span>
                        </a>
                    ),
                )}
            </div>
            {lightbox && (
                <EvidenceLightbox
                    item={lightbox}
                    onClose={() => setLightbox(null)}
                />
            )}
        </div>
    );
}

function EvidenceLightbox({
    item,
    onClose,
}: {
    item: SaleCashMedia;
    onClose: () => void;
}) {
    return (
        <div
            className="fixed inset-0 z-[110] grid place-items-center bg-black/75 p-6 backdrop-blur-sm"
            role="dialog"
            aria-modal="true"
            onClick={onClose}
        >
            <button
                type="button"
                onClick={onClose}
                className="absolute top-4 right-4 grid size-9 place-items-center rounded-full bg-white/10 text-white transition hover:bg-white/25"
                aria-label="Fermer la visionneuse"
            >
                <X className="size-4" />
            </button>
            <figure
                className="max-w-full"
                onClick={(event) => event.stopPropagation()}
            >
                <img
                    src={item.previewUrl ?? item.url}
                    alt={item.name}
                    className="max-h-[80vh] max-w-[85vw] rounded-2xl object-contain shadow-2xl"
                />
                <figcaption className="mt-3 flex items-center justify-between gap-4 text-[0.6875rem] font-semibold text-white/80">
                    <span className="truncate">{item.name}</span>
                    <a
                        href={item.url}
                        target="_blank"
                        rel="noreferrer"
                        className="flex shrink-0 items-center gap-1.5 rounded-lg bg-white/10 px-2.5 py-1.5 text-white transition hover:bg-white/25"
                    >
                        <Download className="size-3.5" /> Original
                    </a>
                </figcaption>
            </figure>
        </div>
    );
}

function RejectMomoModal({
    receivableUuid,
    onClose,
}: {
    receivableUuid: string;
    onClose: () => void;
}) {
    const form = useHttp<{ decision: 'rejected'; note: string }>({
        decision: 'rejected',
        note: '',
    });
    const valid = form.data.note.trim().length > 0;

    const submit = (event: React.FormEvent) => {
        event.preventDefault();

        if (!valid || form.processing) {
            return;
        }

        void form
            .post(verifyRecoveryMomo.url(receivableUuid), {
                onSuccess: () => {
                    toast.success('Déclaration Mobile Money rejetée.');
                    onClose();
                    reloadCashOperationData();
                },
                onError: (errors) => toast.error(firstValidationError(errors)),
            })
            .catch(notifyActionFailure);
    };

    return (
        <div className="cash-modal-backdrop" role="presentation">
            <form
                className="cash-modal"
                role="dialog"
                aria-modal="true"
                onSubmit={submit}
            >
                <div className="cash-modal-head">
                    <div>
                        <span className="section-kicker">Rapprochement</span>
                        <h3>Rejeter la déclaration MoMo</h3>
                        <p>
                            Indiquez l’anomalie constatée. La déclaration sera
                            marquée comme rejetée et ne sera pas considérée
                            comme rapprochée.
                        </p>
                    </div>
                    <button
                        type="button"
                        className="cash-modal-close"
                        onClick={onClose}
                    >
                        <X className="size-4" />
                    </button>
                </div>
                <label className="field mt-4 block">
                    <span className="flex items-center gap-1.5">
                        <CircleAlert className="size-3.5 text-destructive" />
                        Motif du rejet <b className="text-destructive">*</b>
                    </span>
                    <textarea
                        className="control min-h-20"
                        required
                        value={form.data.note}
                        onChange={(event) =>
                            form.setData('note', event.target.value)
                        }
                        placeholder="Ex. : référence introuvable sur le relevé opérateur"
                    />
                    {form.errors.note && (
                        <small className="mt-1 block text-destructive">
                            {form.errors.note}
                        </small>
                    )}
                </label>
                <div className="cash-modal-actions">
                    <button
                        type="button"
                        className="btn btn-ghost"
                        onClick={onClose}
                    >
                        Annuler
                    </button>
                    <button
                        type="submit"
                        className="btn btn-danger"
                        disabled={!valid || form.processing}
                    >
                        {form.processing ? 'Rejet…' : 'Confirmer le rejet'}
                    </button>
                </div>
            </form>
        </div>
    );
}

function RejectRemittanceModal({
    remittanceUuid,
    onClose,
}: {
    remittanceUuid: string;
    onClose: () => void;
}) {
    const form = useHttp({ reason: '' });
    const valid = form.data.reason.trim().length > 0;

    const submit = (event: React.FormEvent) => {
        event.preventDefault();

        if (!valid || form.processing) {
            return;
        }

        void form
            .post(rejectRecovery.url(remittanceUuid), {
                onSuccess: () => {
                    toast.success('Reversement rejeté.');
                    onClose();
                    reloadCashOperationData();
                },
                onError: (errors) => toast.error(firstValidationError(errors)),
            })
            .catch(notifyActionFailure);
    };

    return (
        <div className="cash-modal-backdrop" role="presentation">
            <form
                className="cash-modal"
                role="dialog"
                aria-modal="true"
                onSubmit={submit}
            >
                <div className="cash-modal-head">
                    <div>
                        <span className="section-kicker">Reversement</span>
                        <h3>Rejeter le reversement</h3>
                        <p>
                            Le reversement sera contesté et la dette du
                            convoyeur sera rouverte pour un nouveau traitement.
                        </p>
                    </div>
                    <button
                        type="button"
                        className="cash-modal-close"
                        onClick={onClose}
                    >
                        <X className="size-4" />
                    </button>
                </div>
                <label className="field mt-4 block">
                    <span className="flex items-center gap-1.5">
                        <CircleAlert className="size-3.5 text-destructive" />
                        Motif du rejet <b className="text-destructive">*</b>
                    </span>
                    <textarea
                        className="control min-h-20"
                        required
                        value={form.data.reason}
                        onChange={(event) =>
                            form.setData('reason', event.target.value)
                        }
                        placeholder="Ex. : montant reçu différent du montant déclaré"
                    />
                    {form.errors.reason && (
                        <small className="mt-1 block text-destructive">
                            {form.errors.reason}
                        </small>
                    )}
                </label>
                <div className="cash-modal-actions">
                    <button
                        type="button"
                        className="btn btn-ghost"
                        onClick={onClose}
                    >
                        Annuler
                    </button>
                    <button
                        type="submit"
                        className="btn btn-danger"
                        disabled={!valid || form.processing}
                    >
                        {form.processing ? 'Rejet…' : 'Confirmer le rejet'}
                    </button>
                </div>
            </form>
        </div>
    );
}

function RejectMovementModal({
    operationUuid,
    onClose,
}: {
    operationUuid: string;
    onClose: () => void;
}) {
    const form = useForm({ reason: '' });
    const valid = form.data.reason.trim().length > 0;

    const submit = (event: React.FormEvent) => {
        event.preventDefault();

        if (!valid || form.processing) {
            return;
        }

        form.post(rejectMovement.url(operationUuid), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: onClose,
        });
    };

    return (
        <div className="cash-modal-backdrop" role="presentation">
            <form
                className="cash-modal"
                role="dialog"
                aria-modal="true"
                onSubmit={submit}
            >
                <div className="cash-modal-head">
                    <div>
                        <span className="section-kicker">Validation</span>
                        <h3>Rejeter le mouvement</h3>
                        <p>
                            Indiquez le motif du rejet. L’opération passera au
                            statut rejeté et ne modifiera pas le solde de la
                            caisse.
                        </p>
                    </div>
                    <button
                        type="button"
                        className="cash-modal-close"
                        onClick={onClose}
                    >
                        <X className="size-4" />
                    </button>
                </div>
                <label className="field mt-4 block">
                    <span>
                        Motif du rejet <b>*</b>
                    </span>
                    <textarea
                        className="control min-h-20"
                        value={form.data.reason}
                        onChange={(event) =>
                            form.setData('reason', event.target.value)
                        }
                        placeholder="Ex. : justificatif illisible, montant erroné…"
                    />
                    {form.errors.reason && (
                        <small className="mt-1 block text-destructive">
                            {form.errors.reason}
                        </small>
                    )}
                </label>
                <div className="cash-modal-actions">
                    <button
                        type="button"
                        className="btn btn-ghost"
                        onClick={onClose}
                    >
                        Annuler
                    </button>
                    <button
                        type="submit"
                        className="btn btn-danger"
                        disabled={!valid || form.processing}
                    >
                        {form.processing ? 'Rejet…' : 'Confirmer le rejet'}
                    </button>
                </div>
            </form>
        </div>
    );
}

function ForceCloseModal({
    sessionUuid,
    onClose,
}: {
    sessionUuid: string;
    onClose: () => void;
}) {
    const form = useForm<{ reason: string }>({ reason: '' });
    const valid = form.data.reason.trim().length >= 5;

    const submit = (event: React.FormEvent) => {
        event.preventDefault();

        if (!valid || form.processing) {
            return;
        }

        form.post(forceClose.url(sessionUuid), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: onClose,
        });
    };

    return (
        <div className="cash-modal-backdrop" role="presentation">
            <form
                className="cash-modal"
                role="dialog"
                aria-modal="true"
                onSubmit={submit}
            >
                <div className="cash-modal-head">
                    <div>
                        <span className="section-kicker">Supervision</span>
                        <h3>Clôturer la session de force</h3>
                        <p>
                            La session sera fermée immédiatement sans comptage.
                            Les mouvements en attente seront rejetés. Cette
                            action est tracée et auditée.
                        </p>
                    </div>
                    <button
                        type="button"
                        className="cash-modal-close"
                        onClick={onClose}
                    >
                        <X className="size-4" />
                    </button>
                </div>
                <label className="field mt-4 block">
                    <span>
                        Motif de la clôture forcée <b>*</b>
                    </span>
                    <textarea
                        className="control min-h-20"
                        value={form.data.reason}
                        onChange={(event) =>
                            form.setData('reason', event.target.value)
                        }
                        placeholder="Ex. : agent absent, caisse restée ouverte la veille…"
                    />
                    {form.errors.reason && (
                        <small className="mt-1 block text-destructive">
                            {form.errors.reason}
                        </small>
                    )}
                </label>
                <div className="cash-modal-actions">
                    <button
                        type="button"
                        className="btn btn-ghost"
                        onClick={onClose}
                    >
                        Annuler
                    </button>
                    <button
                        type="submit"
                        className="btn btn-danger"
                        disabled={!valid || form.processing}
                    >
                        {form.processing
                            ? 'Clôture…'
                            : 'Confirmer la clôture forcée'}
                    </button>
                </div>
            </form>
        </div>
    );
}
