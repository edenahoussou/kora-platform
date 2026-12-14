import { router } from '@inertiajs/react';
import {
    Banknote,
    Check,
    CheckCheck,
    Plus,
    Smartphone,
    UserCheck,
    X,
} from 'lucide-react';
import { useMemo, useState } from 'react';
import { toast } from 'sonner';
import type {
    RecoveryBoard,
    RecoveryRemittance,
} from '@/components/cash/cash-shared';
import { formatDateTime } from '@/components/cash/cash-shared';
import { KoraStatusBadge } from '@/components/kora-status-badge';
import { formatMoney } from '@/components/sale/sale-utils';
import { cn } from '@/lib/utils';
import {
    bulkConfirm,
    receive,
    reject,
    remit,
    verify,
} from '@/routes/cash/recovery';
import { bulk as bulkMomo } from '@/routes/cash/recovery/momo';

type Props = {
    recovery: NonNullable<RecoveryBoard>;
};

type TabKey = 'conductors' | 'remittances' | 'momo';

function xsrfToken(): string {
    if (typeof document === 'undefined') {
        return '';
    }

    const value = document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '';

    return decodeURIComponent(value);
}

export function ConductorRecoveryPanel({ recovery }: Props) {
    const [activeTab, setActiveTab] = useState<TabKey>('conductors');

    const [declareOpen, setDeclareOpen] = useState(false);
    const [selectedConductorUuid, setSelectedConductorUuid] = useState<
        string | undefined
    >(undefined);

    const [receiveRemittance, setReceiveRemittance] =
        useState<RecoveryRemittance | null>(null);
    const [rejectRemittance, setRejectRemittance] =
        useState<RecoveryRemittance | null>(null);

    const [verifyMomoItem, setVerifyMomoItem] = useState<
        NonNullable<RecoveryBoard>['momoPending'][number] | null
    >(null);
    const [rejectMomoItem, setRejectMomoItem] = useState<
        NonNullable<RecoveryBoard>['momoPending'][number] | null
    >(null);

    // Sélections pour actions de masse
    const [selectedRemittanceUuids, setSelectedRemittanceUuids] = useState<
        string[]
    >([]);
    const [selectedMomoUuids, setSelectedMomoUuids] = useState<string[]>([]);
    const [bulkRejectMomoOpen, setBulkRejectMomoOpen] = useState(false);
    const [isBulkProcessing, setIsBulkProcessing] = useState(false);

    const pendingRemittances = useMemo(
        () => recovery.remittances.filter((r) => r.status === 'declared'),
        [recovery.remittances],
    );
    const eligibleRemittancesToConfirm = useMemo(
        () =>
            pendingRemittances.filter((r) =>
                recovery.canReceive ? r.awaiting.includes('receiver') : false,
            ),
        [pendingRemittances, recovery.canReceive],
    );

    const selectedRemittancesAmount = useMemo(() => {
        return pendingRemittances
            .filter((r) => selectedRemittanceUuids.includes(r.uuid))
            .reduce((sum, r) => sum + r.amount, 0);
    }, [pendingRemittances, selectedRemittanceUuids]);

    const selectedMomoAmount = useMemo(() => {
        return recovery.momoPending
            .filter((m) => selectedMomoUuids.includes(m.uuid))
            .reduce((sum, m) => sum + m.amount, 0);
    }, [recovery.momoPending, selectedMomoUuids]);

    const handleOpenDeclare = (conductorUuid?: string) => {
        setSelectedConductorUuid(conductorUuid);
        setDeclareOpen(true);
    };

    // Actions de masse - Reversements
    const allRemittancesSelected =
        eligibleRemittancesToConfirm.length > 0 &&
        eligibleRemittancesToConfirm.every((r) =>
            selectedRemittanceUuids.includes(r.uuid),
        );

    const toggleSelectAllRemittances = () => {
        if (allRemittancesSelected) {
            setSelectedRemittanceUuids([]);
        } else {
            setSelectedRemittanceUuids(
                eligibleRemittancesToConfirm.map((r) => r.uuid),
            );
        }
    };

    const toggleRemittanceSelect = (uuid: string) => {
        setSelectedRemittanceUuids((prev) =>
            prev.includes(uuid)
                ? prev.filter((id) => id !== uuid)
                : [...prev, uuid],
        );
    };

    const handleBulkConfirmRemittances = async () => {
        if (selectedRemittanceUuids.length === 0 || isBulkProcessing) {
            return;
        }

        setIsBulkProcessing(true);

        try {
            const response = await fetch(bulkConfirm.url(), {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': xsrfToken(),
                },
                body: JSON.stringify({
                    remittance_uuids: selectedRemittanceUuids,
                }),
            });

            const json = await response.json().catch(() => null);

            if (!response.ok) {
                throw new Error(
                    json?.message ?? 'Erreur lors de la confirmation en masse.',
                );
            }

            const data: {
                processed: number;
                failed: Array<{ uuid: string; message: string }>;
            } = json?.data ?? { processed: 0, failed: [] };

            if (data.failed.length === 0) {
                toast.success(
                    `${data.processed} reversement${data.processed > 1 ? 's' : ''} réceptionné${data.processed > 1 ? 's' : ''} avec succès.`,
                );
            } else if (data.processed > 0) {
                toast.warning(
                    `${data.processed} réceptionné${data.processed > 1 ? 's' : ''}, ${data.failed.length} échec${data.failed.length > 1 ? 's' : ''} : ${data.failed.map((f) => f.message).join(', ')}`,
                );
            } else {
                toast.error(
                    `Échec du traitement (${data.failed.length}) : ${data.failed.map((f) => f.message).join(', ')}`,
                );
            }

            setSelectedRemittanceUuids([]);
            router.reload({ only: ['recovery'] });
        } catch (error) {
            toast.error(
                error instanceof Error
                    ? error.message
                    : 'Erreur lors du traitement en masse.',
            );
        } finally {
            setIsBulkProcessing(false);
        }
    };

    // Actions de masse - Mobile Money
    const allMomoSelected =
        recovery.momoPending.length > 0 &&
        recovery.momoPending.every((m) => selectedMomoUuids.includes(m.uuid));

    const toggleSelectAllMomo = () => {
        if (allMomoSelected) {
            setSelectedMomoUuids([]);
        } else {
            setSelectedMomoUuids(recovery.momoPending.map((m) => m.uuid));
        }
    };

    const toggleMomoSelect = (uuid: string) => {
        setSelectedMomoUuids((prev) =>
            prev.includes(uuid)
                ? prev.filter((id) => id !== uuid)
                : [...prev, uuid],
        );
    };

    const handleBulkVerifyMomo = async () => {
        if (selectedMomoUuids.length === 0 || isBulkProcessing) {
            return;
        }

        setIsBulkProcessing(true);

        try {
            const response = await fetch(bulkMomo.url(), {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': xsrfToken(),
                },
                body: JSON.stringify({
                    receivable_uuids: selectedMomoUuids,
                    decision: 'verified',
                }),
            });

            const json = await response.json().catch(() => null);

            if (!response.ok) {
                throw new Error(
                    json?.message ?? 'Erreur lors de la validation en masse.',
                );
            }

            const data: {
                processed: number;
                failed: Array<{ uuid: string; message: string }>;
            } = json?.data ?? { processed: 0, failed: [] };

            if (data.failed.length === 0) {
                toast.success(
                    `${data.processed} déclaration${data.processed > 1 ? 's' : ''} Mobile Money validée${data.processed > 1 ? 's' : ''} avec succès.`,
                );
            } else if (data.processed > 0) {
                toast.warning(
                    `${data.processed} validée${data.processed > 1 ? 's' : ''}, ${data.failed.length} échec${data.failed.length > 1 ? 's' : ''} : ${data.failed.map((f) => f.message).join(', ')}`,
                );
            } else {
                toast.error(
                    `Échec du traitement (${data.failed.length}) : ${data.failed.map((f) => f.message).join(', ')}`,
                );
            }

            setSelectedMomoUuids([]);
            router.reload({ only: ['recovery'] });
        } catch (error) {
            toast.error(
                error instanceof Error
                    ? error.message
                    : 'Erreur lors du traitement en masse.',
            );
        } finally {
            setIsBulkProcessing(false);
        }
    };

    const tabs = [
        {
            key: 'conductors' as const,
            label: 'Convoyeurs',
            count: recovery.conductors.length,
            badge: `${recovery.conductors.length}`,
            icon: UserCheck,
        },
        {
            key: 'remittances' as const,
            label: 'Reversements',
            count: pendingRemittances.length,
            badge:
                pendingRemittances.length > 0
                    ? `${pendingRemittances.length} en attente`
                    : null,
            icon: Banknote,
        },
        {
            key: 'momo' as const,
            label: 'Mobile Money',
            count: recovery.momoPending.length,
            badge:
                recovery.momoPending.length > 0
                    ? `${recovery.momoPending.length} à vérifier`
                    : null,
            icon: Smartphone,
        },
    ];

    return (
        <section className="cash-reveal cash-reveal-delay-4 mt-10 space-y-6">
            <div className="cash-section-intro">
                <div>
                    <span className="section-kicker">
                        Suivi des ventes à bord
                    </span>
                    <h2>Reversements convoyeurs</h2>
                    <p className="mt-1 text-xs text-muted-foreground">
                        Créances espèces, rapprochement Mobile Money et double
                        confirmation des reversements.
                    </p>
                </div>
                {recovery.canManage && (
                    <div className="actions">
                        <button
                            type="button"
                            className="btn btn-primary"
                            onClick={() => handleOpenDeclare()}
                        >
                            <Plus className="size-4" /> Déclarer un reversement
                            convoyeur
                        </button>
                    </div>
                )}
            </div>

            {/* Système d'onglets */}
            <div className="flex flex-wrap items-center gap-2 rounded-2xl border border-black/[0.06] bg-card p-1.5 shadow-sm">
                {tabs.map((tab) => {
                    const Icon = tab.icon;
                    const isActive = activeTab === tab.key;

                    return (
                        <button
                            key={tab.key}
                            type="button"
                            onClick={() => setActiveTab(tab.key)}
                            className={cn(
                                'flex items-center gap-2.5 rounded-xl px-4 py-2.5 text-xs font-bold transition-all duration-300',
                                isActive
                                    ? 'bg-[var(--kora)] text-white shadow-sm'
                                    : 'text-muted-foreground hover:bg-muted hover:text-foreground',
                            )}
                        >
                            <Icon
                                className={cn(
                                    'size-4',
                                    isActive
                                        ? 'text-gold'
                                        : 'text-muted-foreground',
                                )}
                            />
                            <span>{tab.label}</span>
                            {tab.badge && (
                                <span
                                    className={cn(
                                        'rounded-full px-2 py-0.5 text-[0.625rem] font-black',
                                        isActive
                                            ? 'bg-white/20 text-white'
                                            : 'bg-muted text-muted-foreground',
                                    )}
                                >
                                    {tab.badge}
                                </span>
                            )}
                        </button>
                    );
                })}
            </div>

            {/* Contenu de l'onglet 1 : Convoyeurs */}
            {activeTab === 'conductors' && (
                <div className="cash-table-card rounded-[var(--kora-radius)] border border-black/[0.05] bg-card shadow-sm">
                    <div className="border-b border-black/[0.05] px-5 py-4">
                        <h3 className="text-sm font-extrabold text-foreground">
                            Soldes par convoyeur
                        </h3>
                        <p className="mt-0.5 text-[0.6875rem] text-muted-foreground">
                            Créances ouvertes et déclarations en cours pour
                            chaque convoyeur de l'agence.
                        </p>
                    </div>

                    <div className="cash-table-scroll overflow-x-auto">
                        <table className="w-full min-w-[760px] text-left">
                            <thead className="bg-muted/45 text-[0.625rem] font-black tracking-[0.14em] text-muted-foreground uppercase">
                                <tr>
                                    <th className="px-4 py-3">Convoyeur</th>
                                    <th className="px-4 py-3">Agence</th>
                                    <th className="px-4 py-3 text-right">
                                        Espèces dues
                                    </th>
                                    <th className="px-4 py-3 text-right">
                                        En attente
                                    </th>
                                    <th className="px-4 py-3 text-right">
                                        MoMo à vérifier
                                    </th>
                                    <th className="px-4 py-3 text-right">
                                        MoMo rejeté
                                    </th>
                                    <th className="px-4 py-3 text-right">
                                        Action
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {recovery.conductors.length === 0 ? (
                                    <tr>
                                        <td
                                            colSpan={7}
                                            className="px-4 py-10 text-center text-xs text-muted-foreground"
                                        >
                                            Aucun solde convoyeur en attente de
                                            reversement.
                                        </td>
                                    </tr>
                                ) : (
                                    recovery.conductors.map((conductor) => {
                                        const availableToRemit =
                                            conductor.cashDue -
                                            conductor.cashPending;
                                        const canDeclare =
                                            recovery.canManage &&
                                            availableToRemit > 0;

                                        return (
                                            <tr
                                                key={`${conductor.agencyUuid ?? 'agency'}-${conductor.uuid}`}
                                                className="border-b border-black/[0.045] transition-colors hover:bg-muted/20"
                                            >
                                                <td className="px-4 py-3.5">
                                                    <p className="text-xs font-black text-foreground">
                                                        {conductor.name}
                                                    </p>
                                                    <p className="mt-0.5 text-[0.625rem] text-muted-foreground">
                                                        {conductor.receivables}{' '}
                                                        créance
                                                        {conductor.receivables >
                                                        1
                                                            ? 's'
                                                            : ''}{' '}
                                                        ouverte
                                                        {conductor.receivables >
                                                        1
                                                            ? 's'
                                                            : ''}
                                                    </p>
                                                </td>
                                                <td className="px-4 py-3.5 text-xs text-muted-foreground">
                                                    {conductor.agency ??
                                                        'Non renseigné'}
                                                </td>
                                                <td className="px-4 py-3.5 text-right text-xs font-black text-foreground">
                                                    {formatMoney(
                                                        conductor.cashDue,
                                                        'XOF',
                                                    )}
                                                </td>
                                                <td className="px-4 py-3.5 text-right text-xs font-bold text-amber-600 dark:text-amber-400">
                                                    {formatMoney(
                                                        conductor.cashPending,
                                                        'XOF',
                                                    )}
                                                </td>
                                                <td className="px-4 py-3.5 text-right text-xs font-bold text-sky-600 dark:text-sky-400">
                                                    {formatMoney(
                                                        conductor.momoPending,
                                                        'XOF',
                                                    )}
                                                </td>
                                                <td className="px-4 py-3.5 text-right text-xs font-bold">
                                                    {conductor.momoRejected >
                                                    0 ? (
                                                        <span className="text-destructive">
                                                            {formatMoney(
                                                                conductor.momoRejected,
                                                                'XOF',
                                                            )}
                                                        </span>
                                                    ) : (
                                                        <span className="text-muted-foreground">
                                                            0 FCFA
                                                        </span>
                                                    )}
                                                </td>
                                                <td className="px-4 py-3.5 text-right">
                                                    {canDeclare ? (
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                handleOpenDeclare(
                                                                    conductor.uuid,
                                                                )
                                                            }
                                                            className="btn btn-ghost px-2.5 py-1 text-xs font-extrabold text-[var(--kora)] hover:bg-[var(--kora)]/10"
                                                        >
                                                            Déclarer
                                                        </button>
                                                    ) : (
                                                        <span className="text-[0.6875rem] text-muted-foreground">
                                                            Non éligible
                                                        </span>
                                                    )}
                                                </td>
                                            </tr>
                                        );
                                    })
                                )}
                            </tbody>
                        </table>
                    </div>
                </div>
            )}

            {/* Contenu de l'onglet 2 : Reversements */}
            {activeTab === 'remittances' && (
                <div className="space-y-6">
                    <div className="cash-table-card rounded-[var(--kora-radius)] border border-black/[0.05] bg-card shadow-sm">
                        <div className="border-b border-black/[0.05] px-5 py-4">
                            <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                                <div>
                                    <h3 className="text-sm font-extrabold text-foreground">
                                        Reversements en attente de confirmation
                                    </h3>
                                    <p className="mt-0.5 text-[0.6875rem] text-muted-foreground">
                                        Déclarations d'espèces nécessitant
                                        validation de l'agence ou du convoyeur.
                                    </p>
                                </div>
                                {pendingRemittances.length > 0 && (
                                    <KoraStatusBadge
                                        label={`${pendingRemittances.length} en attente`}
                                        tone="amber"
                                        variant="solid"
                                    />
                                )}
                            </div>
                        </div>

                        {/* Barre d'action de masse Reversements */}
                        {selectedRemittanceUuids.length > 0 && (
                            <div className="flex flex-wrap items-center justify-between gap-3 border-b border-black/[0.05] bg-gold/15 px-5 py-3">
                                <div className="flex items-center gap-2 text-xs font-bold text-foreground">
                                    <CheckCheck className="size-4 text-[var(--kora)]" />
                                    <span>
                                        {selectedRemittanceUuids.length}{' '}
                                        reversement
                                        {selectedRemittanceUuids.length > 1
                                            ? 's'
                                            : ''}{' '}
                                        sélectionné
                                        {selectedRemittanceUuids.length > 1
                                            ? 's'
                                            : ''}{' '}
                                        (Total :{' '}
                                        {formatMoney(
                                            selectedRemittancesAmount,
                                            'XOF',
                                        )}
                                        )
                                    </span>
                                </div>
                                <div className="flex items-center gap-2">
                                    <button
                                        type="button"
                                        onClick={() =>
                                            setSelectedRemittanceUuids([])
                                        }
                                        disabled={isBulkProcessing}
                                        className="btn btn-ghost px-2.5 py-1 text-xs"
                                    >
                                        Désélectionner
                                    </button>
                                    {recovery.canReceive && (
                                        <button
                                            type="button"
                                            onClick={
                                                handleBulkConfirmRemittances
                                            }
                                            disabled={isBulkProcessing}
                                            className="btn btn-primary px-3 py-1 text-xs font-bold"
                                        >
                                            <Check className="size-3.5" />
                                            {isBulkProcessing
                                                ? 'Traitement…'
                                                : 'Réceptionner la sélection'}
                                        </button>
                                    )}
                                </div>
                            </div>
                        )}

                        <div className="cash-table-scroll overflow-x-auto">
                            <table className="w-full min-w-[800px] text-left">
                                <thead className="bg-muted/45 text-[0.625rem] font-black tracking-[0.14em] text-muted-foreground uppercase">
                                    <tr>
                                        {recovery.canReceive && (
                                            <th className="w-10 px-4 py-3 text-center">
                                                <input
                                                    type="checkbox"
                                                    checked={
                                                        allRemittancesSelected
                                                    }
                                                    onChange={
                                                        toggleSelectAllRemittances
                                                    }
                                                    disabled={
                                                        eligibleRemittancesToConfirm.length ===
                                                        0
                                                    }
                                                    aria-label="Tout sélectionner"
                                                    className="size-4 rounded border-border text-[var(--kora)] focus:ring-[var(--kora)]"
                                                />
                                            </th>
                                        )}
                                        <th className="px-4 py-3">
                                            Date déclaration
                                        </th>
                                        <th className="px-4 py-3">Convoyeur</th>
                                        <th className="px-4 py-3">
                                            Déclaré par
                                        </th>
                                        <th className="px-4 py-3">Référence</th>
                                        <th className="px-4 py-3 text-right">
                                            Montant
                                        </th>
                                        <th className="px-4 py-3">
                                            État confirmation
                                        </th>
                                        <th className="px-4 py-3 text-right">
                                            Actions
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {pendingRemittances.length === 0 ? (
                                        <tr>
                                            <td
                                                colSpan={
                                                    recovery.canReceive ? 8 : 7
                                                }
                                                className="px-4 py-10 text-center text-xs text-muted-foreground"
                                            >
                                                Aucun reversement convoyeur en
                                                attente de confirmation.
                                            </td>
                                        </tr>
                                    ) : (
                                        pendingRemittances.map((remittance) => {
                                            const awaitingReceiver =
                                                remittance.awaiting.includes(
                                                    'receiver',
                                                );
                                            const awaitingConductor =
                                                remittance.awaiting.includes(
                                                    'conductor',
                                                );
                                            const isSelected =
                                                selectedRemittanceUuids.includes(
                                                    remittance.uuid,
                                                );
                                            const isEligibleForBulk =
                                                recovery.canReceive &&
                                                awaitingReceiver;

                                            return (
                                                <tr
                                                    key={remittance.uuid}
                                                    className={cn(
                                                        'border-b border-black/[0.045] transition-colors hover:bg-muted/20',
                                                        isSelected &&
                                                            'bg-gold/10 hover:bg-gold/15',
                                                    )}
                                                >
                                                    {recovery.canReceive && (
                                                        <td className="px-4 py-3.5 text-center">
                                                            {isEligibleForBulk ? (
                                                                <input
                                                                    type="checkbox"
                                                                    checked={
                                                                        isSelected
                                                                    }
                                                                    onChange={() =>
                                                                        toggleRemittanceSelect(
                                                                            remittance.uuid,
                                                                        )
                                                                    }
                                                                    aria-label={`Sélectionner reversement ${remittance.uuid}`}
                                                                    className="size-4 rounded border-border text-[var(--kora)] focus:ring-[var(--kora)]"
                                                                />
                                                            ) : (
                                                                <span className="text-[0.625rem] text-muted-foreground">
                                                                    —
                                                                </span>
                                                            )}
                                                        </td>
                                                    )}
                                                    <td className="px-4 py-3.5 text-xs font-bold text-foreground">
                                                        {formatDateTime(
                                                            remittance.declared_at ??
                                                                remittance.created_at,
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3.5">
                                                        <p className="text-xs font-black text-foreground">
                                                            {remittance
                                                                .conductor
                                                                ?.name ??
                                                                'Non renseigné'}
                                                        </p>
                                                        {remittance.agency
                                                            ?.name && (
                                                            <p className="mt-0.5 text-[0.625rem] text-muted-foreground">
                                                                {
                                                                    remittance
                                                                        .agency
                                                                        .name
                                                                }
                                                            </p>
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3.5 text-xs text-muted-foreground">
                                                        {remittance.declared_by
                                                            ?.name ??
                                                            'Non renseigné'}
                                                    </td>
                                                    <td className="px-4 py-3.5 font-mono text-[0.6875rem] text-muted-foreground">
                                                        {remittance.reference ??
                                                            'Non renseigné'}
                                                    </td>
                                                    <td className="px-4 py-3.5 text-right text-xs font-black text-foreground">
                                                        {formatMoney(
                                                            remittance.amount,
                                                            'XOF',
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3.5">
                                                        {awaitingReceiver ? (
                                                            <KoraStatusBadge
                                                                label="Attente agence"
                                                                tone="gold"
                                                                variant="solid"
                                                            />
                                                        ) : awaitingConductor ? (
                                                            <KoraStatusBadge
                                                                label="Attente convoyeur"
                                                                tone="navy"
                                                                variant="solid"
                                                            />
                                                        ) : (
                                                            <KoraStatusBadge
                                                                label={
                                                                    remittance.status_label
                                                                }
                                                                tone="blue"
                                                                variant="solid"
                                                            />
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3.5 text-right">
                                                        {recovery.canReceive &&
                                                        awaitingReceiver ? (
                                                            <div className="flex items-center justify-end gap-2">
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        setReceiveRemittance(
                                                                            remittance,
                                                                        )
                                                                    }
                                                                    className="btn btn-primary px-2.5 py-1 text-xs font-bold"
                                                                >
                                                                    <Check className="size-3.5" />{' '}
                                                                    Réceptionner
                                                                </button>
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        setRejectRemittance(
                                                                            remittance,
                                                                        )
                                                                    }
                                                                    className="btn btn-ghost px-2.5 py-1 text-xs font-bold text-destructive hover:bg-destructive/10"
                                                                >
                                                                    Contester
                                                                </button>
                                                            </div>
                                                        ) : (
                                                            <span className="text-[0.6875rem] text-muted-foreground">
                                                                En attente du
                                                                convoyeur
                                                            </span>
                                                        )}
                                                    </td>
                                                </tr>
                                            );
                                        })
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </div>

                </div>
            )}

            {/* Contenu de l'onglet 3 : Mobile Money */}
            {activeTab === 'momo' && (
                <div className="cash-table-card rounded-[var(--kora-radius)] border border-black/[0.05] bg-card shadow-sm">
                    <div className="border-b border-black/[0.05] px-5 py-4">
                        <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                            <div>
                                <h3 className="text-sm font-extrabold text-foreground">
                                    Mobile Money à vérifier
                                </h3>
                                <p className="mt-0.5 text-[0.6875rem] text-muted-foreground">
                                    Déclarations de paiement MoMo effectuées à
                                    bord en attente de rapprochement bancaire.
                                </p>
                            </div>
                            {recovery.momoPending.length > 0 && (
                                <KoraStatusBadge
                                    label={`${recovery.momoPending.length} à vérifier`}
                                    tone="amber"
                                    variant="solid"
                                />
                            )}
                        </div>
                    </div>

                    {/* Barre d'action de masse MoMo */}
                    {selectedMomoUuids.length > 0 && (
                        <div className="flex flex-wrap items-center justify-between gap-3 border-b border-black/[0.05] bg-gold/15 px-5 py-3">
                            <div className="flex items-center gap-2 text-xs font-bold text-foreground">
                                <CheckCheck className="size-4 text-[var(--kora)]" />
                                <span>
                                    {selectedMomoUuids.length} déclaration
                                    {selectedMomoUuids.length > 1 ? 's' : ''}{' '}
                                    sélectionnée
                                    {selectedMomoUuids.length > 1 ? 's' : ''}{' '}
                                    (Total :{' '}
                                    {formatMoney(selectedMomoAmount, 'XOF')})
                                </span>
                            </div>
                            <div className="flex items-center gap-2">
                                <button
                                    type="button"
                                    onClick={() => setSelectedMomoUuids([])}
                                    disabled={isBulkProcessing}
                                    className="btn btn-ghost px-2.5 py-1 text-xs"
                                >
                                    Désélectionner
                                </button>
                                {recovery.canManage && (
                                    <>
                                        <button
                                            type="button"
                                            onClick={handleBulkVerifyMomo}
                                            disabled={isBulkProcessing}
                                            className="btn btn-primary px-3 py-1 text-xs font-bold"
                                        >
                                            <Check className="size-3.5" />
                                            {isBulkProcessing
                                                ? 'Traitement…'
                                                : 'Vérifier la sélection'}
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setBulkRejectMomoOpen(true)
                                            }
                                            disabled={isBulkProcessing}
                                            className="btn btn-ghost px-3 py-1 text-xs font-bold text-destructive hover:bg-destructive/10"
                                        >
                                            <X className="size-3.5" />
                                            Rejeter la sélection
                                        </button>
                                    </>
                                )}
                            </div>
                        </div>
                    )}

                    <div className="cash-table-scroll overflow-x-auto">
                        <table className="w-full min-w-[760px] text-left">
                            <thead className="bg-muted/45 text-[0.625rem] font-black tracking-[0.14em] text-muted-foreground uppercase">
                                <tr>
                                    {recovery.canManage && (
                                        <th className="w-10 px-4 py-3 text-center">
                                            <input
                                                type="checkbox"
                                                checked={allMomoSelected}
                                                onChange={toggleSelectAllMomo}
                                                disabled={
                                                    recovery.momoPending
                                                        .length === 0
                                                }
                                                aria-label="Tout sélectionner"
                                                className="size-4 rounded border-border text-[var(--kora)] focus:ring-[var(--kora)]"
                                            />
                                        </th>
                                    )}
                                    <th className="px-4 py-3">
                                        Date déclaration
                                    </th>
                                    <th className="px-4 py-3">Convoyeur</th>
                                    <th className="px-4 py-3">Agence</th>
                                    <th className="px-4 py-3">
                                        Référence paiement
                                    </th>
                                    <th className="px-4 py-3 text-right">
                                        Montant
                                    </th>
                                    <th className="px-4 py-3 text-right">
                                        Actions
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {recovery.momoPending.length === 0 ? (
                                    <tr>
                                        <td
                                            colSpan={recovery.canManage ? 7 : 6}
                                            className="px-4 py-10 text-center text-xs text-muted-foreground"
                                        >
                                            Aucune déclaration Mobile Money en
                                            attente de vérification.
                                        </td>
                                    </tr>
                                ) : (
                                    recovery.momoPending.map((item) => {
                                        const isSelected =
                                            selectedMomoUuids.includes(
                                                item.uuid,
                                            );

                                        return (
                                            <tr
                                                key={item.uuid}
                                                className={cn(
                                                    'border-b border-black/[0.045] transition-colors hover:bg-muted/20',
                                                    isSelected &&
                                                        'bg-gold/10 hover:bg-gold/15',
                                                )}
                                            >
                                                {recovery.canManage && (
                                                    <td className="px-4 py-3.5 text-center">
                                                        <input
                                                            type="checkbox"
                                                            checked={isSelected}
                                                            onChange={() =>
                                                                toggleMomoSelect(
                                                                    item.uuid,
                                                                )
                                                            }
                                                            aria-label={`Sélectionner créance ${item.uuid}`}
                                                            className="size-4 rounded border-border text-[var(--kora)] focus:ring-[var(--kora)]"
                                                        />
                                                    </td>
                                                )}
                                                <td className="px-4 py-3.5 text-xs font-bold text-foreground">
                                                    {formatDateTime(
                                                        item.created_at,
                                                    )}
                                                </td>
                                                <td className="px-4 py-3.5 text-xs font-black text-foreground">
                                                    {item.conductor.name}
                                                </td>
                                                <td className="px-4 py-3.5 text-xs text-muted-foreground">
                                                    {item.agency ??
                                                        'Non renseigné'}
                                                </td>
                                                <td className="px-4 py-3.5 font-mono text-[0.6875rem] text-muted-foreground">
                                                    {item.reference ??
                                                        'Non renseigné'}
                                                </td>
                                                <td className="px-4 py-3.5 text-right text-xs font-black text-foreground">
                                                    {formatMoney(
                                                        item.amount,
                                                        'XOF',
                                                    )}
                                                </td>
                                                <td className="px-4 py-3.5 text-right">
                                                    {recovery.canManage ? (
                                                        <div className="flex items-center justify-end gap-2">
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    setVerifyMomoItem(
                                                                        item,
                                                                    )
                                                                }
                                                                className="btn btn-primary px-2.5 py-1 text-xs font-bold"
                                                            >
                                                                <Check className="size-3.5" />{' '}
                                                                Vérifier le
                                                                dépôt
                                                            </button>
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    setRejectMomoItem(
                                                                        item,
                                                                    )
                                                                }
                                                                className="btn btn-ghost px-2.5 py-1 text-xs font-bold text-destructive hover:bg-destructive/10"
                                                            >
                                                                Rejeter
                                                            </button>
                                                        </div>
                                                    ) : (
                                                        <span className="text-[0.6875rem] text-muted-foreground">
                                                            En attente
                                                        </span>
                                                    )}
                                                </td>
                                            </tr>
                                        );
                                    })
                                )}
                            </tbody>
                        </table>
                    </div>
                </div>
            )}

            {/* Modal Déclarer un reversement convoyeur */}
            {declareOpen && (
                <DeclareRemittanceDialog
                    conductors={recovery.conductors}
                    initialConductorUuid={selectedConductorUuid}
                    onClose={() => setDeclareOpen(false)}
                />
            )}

            {/* Modal Réceptionner un reversement unitaire */}
            {receiveRemittance && (
                <ReceiveRemittanceDialog
                    remittance={receiveRemittance}
                    onClose={() => setReceiveRemittance(null)}
                />
            )}

            {/* Modal Contester un reversement unitaire */}
            {rejectRemittance && (
                <RejectRemittanceDialog
                    remittance={rejectRemittance}
                    onClose={() => setRejectRemittance(null)}
                />
            )}

            {/* Modal Vérifier MoMo unitaire */}
            {verifyMomoItem && (
                <VerifyMomoDialog
                    item={verifyMomoItem}
                    onClose={() => setVerifyMomoItem(null)}
                />
            )}

            {/* Modal Rejeter MoMo unitaire */}
            {rejectMomoItem && (
                <RejectMomoDialog
                    item={rejectMomoItem}
                    onClose={() => setRejectMomoItem(null)}
                />
            )}

            {/* Modal Rejet MoMo en masse */}
            {bulkRejectMomoOpen && (
                <BulkRejectMomoDialog
                    uuids={selectedMomoUuids}
                    totalAmount={selectedMomoAmount}
                    onClose={() => setBulkRejectMomoOpen(false)}
                    onSuccess={() => {
                        setBulkRejectMomoOpen(false);
                        setSelectedMomoUuids([]);
                    }}
                />
            )}
        </section>
    );
}

function DeclareRemittanceDialog({
    conductors,
    initialConductorUuid,
    onClose,
}: {
    conductors: NonNullable<RecoveryBoard>['conductors'];
    initialConductorUuid?: string;
    onClose: () => void;
}) {
    const eligibleConductors = conductors.filter(
        (c) => c.cashDue - c.cashPending > 0,
    );
    const defaultUuid =
        initialConductorUuid &&
        eligibleConductors.some((c) => c.uuid === initialConductorUuid)
            ? initialConductorUuid
            : (eligibleConductors[0]?.uuid ?? '');

    const [conductorUuid, setConductorUuid] = useState(defaultUuid);
    const [amount, setAmount] = useState('');
    const [reference, setReference] = useState('');
    const [processing, setProcessing] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});

    const selectedConductor = conductors.find((c) => c.uuid === conductorUuid);
    const maxAmount = selectedConductor
        ? Math.max(0, selectedConductor.cashDue - selectedConductor.cashPending)
        : 0;

    const numericAmount = Number(amount);
    const isValid =
        conductorUuid !== '' &&
        numericAmount > 0 &&
        numericAmount <= maxAmount &&
        Number.isInteger(numericAmount);

    const handleSubmit = (event: React.FormEvent) => {
        event.preventDefault();

        if (!isValid || processing) {
            return;
        }

        setProcessing(true);
        setErrors({});

        router.post(
            remit.url(),
            {
                conductor_uuid: conductorUuid,
                amount: numericAmount,
                reference: reference.trim() || undefined,
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    toast.success('Reversement convoyeur déclaré avec succès.');
                    onClose();
                    router.reload({
                        only: ['recovery', 'operations'],
                    });
                },
                onError: (validationErrors) => {
                    setProcessing(false);
                    setErrors(validationErrors as Record<string, string>);
                    const errorMsg =
                        validationErrors.amount ??
                        validationErrors.conductor_uuid ??
                        validationErrors.message ??
                        'Erreur lors de la déclaration du reversement.';
                    toast.error(String(errorMsg));
                },
            },
        );
    };

    return (
        <div className="cash-modal-backdrop" role="presentation">
            <form
                className="cash-modal"
                role="dialog"
                aria-modal="true"
                onSubmit={handleSubmit}
            >
                <div className="cash-modal-head">
                    <div>
                        <span className="section-kicker">
                            Suivi des fonds
                        </span>
                        <h3>Déclarer un reversement convoyeur</h3>
                        <p>
                            Enregistrez le versement d'espèces effectué par un
                            convoyeur.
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

                <div className="space-y-4">
                    <label className="field">
                        <span>
                            Convoyeur <b>*</b>
                        </span>
                        <select
                            className="control"
                            value={conductorUuid}
                            onChange={(e) => {
                                setConductorUuid(e.target.value);
                                setAmount('');
                            }}
                        >
                            {eligibleConductors.length === 0 ? (
                                <option value="">
                                    Aucun convoyeur éligible
                                </option>
                            ) : (
                                eligibleConductors.map((c) => (
                                    <option key={c.uuid} value={c.uuid}>
                                        {c.name} (Restant net :{' '}
                                        {formatMoney(
                                            c.cashDue - c.cashPending,
                                            'XOF',
                                        )}
                                        )
                                    </option>
                                ))
                            )}
                        </select>
                        {errors.conductor_uuid && (
                            <small className="text-destructive font-bold">
                                {errors.conductor_uuid}
                            </small>
                        )}
                    </label>

                    <label className="field">
                        <span>
                            Montant reversé (FCFA) <b>*</b>
                        </span>
                        <input
                            className="control"
                            type="number"
                            min="1"
                            max={maxAmount}
                            value={amount}
                            onChange={(e) => setAmount(e.target.value)}
                            placeholder={`Max : ${maxAmount}`}
                        />
                        <small>
                            Montant maximum : {formatMoney(maxAmount, 'XOF')}{' '}
                            (total dû diminué des déclarations en attente)
                        </small>
                        {errors.amount && (
                            <small className="text-destructive font-bold">
                                {errors.amount}
                            </small>
                        )}
                    </label>

                    <label className="field">
                        <span>
                            Référence <em>facultatif</em>
                        </span>
                        <input
                            className="control"
                            type="text"
                            value={reference}
                            onChange={(e) => setReference(e.target.value)}
                            placeholder="Ex. BORDEREAU-2026-12-14"
                        />
                    </label>
                </div>

                <div className="cash-modal-actions">
                    <button
                        type="button"
                        className="btn btn-ghost"
                        onClick={onClose}
                        disabled={processing}
                    >
                        Annuler
                    </button>
                    <button
                        type="submit"
                        className="btn btn-primary"
                        disabled={!isValid || processing}
                    >
                        {processing
                            ? 'Déclaration en cours…'
                            : 'Déclarer le reversement'}
                    </button>
                </div>
            </form>
        </div>
    );
}

function ReceiveRemittanceDialog({
    remittance,
    onClose,
}: {
    remittance: RecoveryRemittance;
    onClose: () => void;
}) {
    const [amount, setAmount] = useState(String(remittance.amount));
    const [note, setNote] = useState('');
    const [processing, setProcessing] = useState(false);

    const numericAmount = Number(amount);
    const isValid = numericAmount > 0 && Number.isInteger(numericAmount);

    const handleSubmit = (event: React.FormEvent) => {
        event.preventDefault();

        if (!isValid || processing) {
            return;
        }

        setProcessing(true);

        router.post(
            receive.url(remittance.uuid),
            {
                amount: numericAmount,
                note: note.trim() || undefined,
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    toast.success(
                        'Réception du reversement confirmée avec succès.',
                    );
                    onClose();
                    router.reload({
                        only: ['recovery', 'operations'],
                    });
                },
                onError: (errors) => {
                    setProcessing(false);
                    const errorMsg =
                        errors.amount ??
                        errors.remittance ??
                        errors.message ??
                        'Erreur lors de la confirmation.';
                    toast.error(String(errorMsg));
                },
            },
        );
    };

    return (
        <div className="cash-modal-backdrop" role="presentation">
            <form
                className="cash-modal"
                role="dialog"
                aria-modal="true"
                onSubmit={handleSubmit}
            >
                <div className="cash-modal-head">
                    <div>
                        <span className="section-kicker">
                            Double confirmation
                        </span>
                        <h3>Réceptionner le reversement convoyeur</h3>
                        <p>
                            Confirmez la bonne réception physique des espèces
                            versées par le convoyeur.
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

                <div className="mb-4 rounded-xl bg-muted/40 p-3 text-xs leading-5">
                    <p>
                        <strong>Convoyeur :</strong>{' '}
                        {remittance.conductor?.name ?? 'Non renseigné'}
                    </p>
                    <p>
                        <strong>Montant déclaré :</strong>{' '}
                        {formatMoney(remittance.amount, 'XOF')}
                    </p>
                    {remittance.reference && (
                        <p>
                            <strong>Référence :</strong> {remittance.reference}
                        </p>
                    )}
                </div>

                <div className="space-y-4">
                    <label className="field">
                        <span>
                            Montant constaté reçu (FCFA) <b>*</b>
                        </span>
                        <input
                            className="control"
                            type="number"
                            min="1"
                            value={amount}
                            onChange={(e) => setAmount(e.target.value)}
                        />
                        <small>
                            Le montant doit être identique au montant déclaré (
                            {formatMoney(remittance.amount, 'XOF')}).
                        </small>
                    </label>

                    <label className="field">
                        <span>
                            Observation <em>facultatif</em>
                        </span>
                        <input
                            className="control"
                            type="text"
                            value={note}
                            onChange={(e) => setNote(e.target.value)}
                            placeholder="Ex. Reçu au guichet en présence du convoyeur"
                        />
                    </label>
                </div>

                <div className="cash-modal-actions">
                    <button
                        type="button"
                        className="btn btn-ghost"
                        onClick={onClose}
                        disabled={processing}
                    >
                        Annuler
                    </button>
                    <button
                        type="submit"
                        className="btn btn-primary"
                        disabled={!isValid || processing}
                    >
                        {processing
                            ? 'Confirmation…'
                            : 'Confirmer la réception'}
                    </button>
                </div>
            </form>
        </div>
    );
}

function RejectRemittanceDialog({
    remittance,
    onClose,
}: {
    remittance: RecoveryRemittance;
    onClose: () => void;
}) {
    const [reason, setReason] = useState('');
    const [processing, setProcessing] = useState(false);

    const isValid = reason.trim().length > 0;

    const handleSubmit = (event: React.FormEvent) => {
        event.preventDefault();

        if (!isValid || processing) {
            return;
        }

        setProcessing(true);

        router.post(
            reject.url(remittance.uuid),
            {
                reason: reason.trim(),
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    toast.success('Reversement convoyeur contesté et rejeté.');
                    onClose();
                    router.reload({
                        only: ['recovery', 'operations'],
                    });
                },
                onError: (errors) => {
                    setProcessing(false);
                    const errorMsg =
                        errors.reason ??
                        errors.remittance ??
                        errors.message ??
                        'Erreur lors du rejet du reversement.';
                    toast.error(String(errorMsg));
                },
            },
        );
    };

    return (
        <div className="cash-modal-backdrop" role="presentation">
            <form
                className="cash-modal"
                role="dialog"
                aria-modal="true"
                onSubmit={handleSubmit}
            >
                <div className="cash-modal-head">
                    <div>
                        <span className="section-kicker text-destructive">
                            Contestation
                        </span>
                        <h3>Contester le reversement convoyeur</h3>
                        <p>
                            Rejeter ce reversement rouvrira la créance du
                            convoyeur.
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

                <div className="mb-4 rounded-xl border border-destructive/20 bg-destructive/10 p-3 text-xs leading-5 text-destructive dark:text-red-400">
                    <p>
                        <strong>Convoyeur :</strong>{' '}
                        {remittance.conductor?.name ?? 'Non renseigné'}
                    </p>
                    <p>
                        <strong>Montant contesté :</strong>{' '}
                        {formatMoney(remittance.amount, 'XOF')}
                    </p>
                </div>

                <label className="field">
                    <span>
                        Motif de la contestation <b>*</b>
                    </span>
                    <textarea
                        className="control min-h-24"
                        value={reason}
                        onChange={(e) => setReason(e.target.value)}
                        placeholder="Ex. Espèces non parvenues ou montant inférieur au montant déclaré."
                        required
                    />
                    <small>
                        Ce motif sera consigné dans l'historique d'audit.
                    </small>
                </label>

                <div className="cash-modal-actions">
                    <button
                        type="button"
                        className="btn btn-ghost"
                        onClick={onClose}
                        disabled={processing}
                    >
                        Annuler
                    </button>
                    <button
                        type="submit"
                        className="btn btn-navy bg-destructive text-white hover:bg-destructive/90"
                        disabled={!isValid || processing}
                    >
                        {processing
                            ? 'Rejet en cours…'
                            : 'Rejeter le reversement'}
                    </button>
                </div>
            </form>
        </div>
    );
}

function VerifyMomoDialog({
    item,
    onClose,
}: {
    item: NonNullable<RecoveryBoard>['momoPending'][number];
    onClose: () => void;
}) {
    const [note, setNote] = useState('');
    const [processing, setProcessing] = useState(false);

    const handleSubmit = (event: React.FormEvent) => {
        event.preventDefault();

        if (processing) {
            return;
        }

        setProcessing(true);

        router.post(
            verify.url(item.uuid),
            {
                decision: 'verified',
                note: note.trim() || undefined,
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    toast.success('Dépôt Mobile Money validé et rapproché.');
                    onClose();
                    router.reload({
                        only: ['recovery', 'operations'],
                    });
                },
                onError: (errors) => {
                    setProcessing(false);
                    const errorMsg =
                        errors.decision ??
                        errors.receivable ??
                        errors.message ??
                        'Erreur lors de la validation du dépôt MoMo.';
                    toast.error(String(errorMsg));
                },
            },
        );
    };

    return (
        <div className="cash-modal-backdrop" role="presentation">
            <form
                className="cash-modal"
                role="dialog"
                aria-modal="true"
                onSubmit={handleSubmit}
            >
                <div className="cash-modal-head">
                    <div>
                        <span className="section-kicker">
                            Rapprochement Mobile Money
                        </span>
                        <h3>Vérifier le dépôt Mobile Money</h3>
                        <p>
                            Validez la bonne arrivée des fonds sur le compte
                            opérateur de l'agence.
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

                <div className="mb-4 rounded-xl bg-muted/40 p-3 text-xs leading-5">
                    <p>
                        <strong>Convoyeur :</strong> {item.conductor.name}
                    </p>
                    <p>
                        <strong>Montant déclaré :</strong>{' '}
                        {formatMoney(item.amount, 'XOF')}
                    </p>
                    <p>
                        <strong>Référence paiement :</strong>{' '}
                        {item.reference ?? 'Non renseigné'}
                    </p>
                </div>

                <label className="field">
                    <span>
                        Note de rapprochement <em>facultatif</em>
                    </span>
                    <input
                        className="control"
                        type="text"
                        value={note}
                        onChange={(e) => setNote(e.target.value)}
                        placeholder="Ex. Reçu sur le relevé MTN du 14/12"
                    />
                </label>

                <div className="cash-modal-actions">
                    <button
                        type="button"
                        className="btn btn-ghost"
                        onClick={onClose}
                        disabled={processing}
                    >
                        Annuler
                    </button>
                    <button
                        type="submit"
                        className="btn btn-primary"
                        disabled={processing}
                    >
                        {processing ? 'Validation…' : 'Valider le dépôt'}
                    </button>
                </div>
            </form>
        </div>
    );
}

function RejectMomoDialog({
    item,
    onClose,
}: {
    item: NonNullable<RecoveryBoard>['momoPending'][number];
    onClose: () => void;
}) {
    const [note, setNote] = useState('');
    const [processing, setProcessing] = useState(false);

    const isValid = note.trim().length > 0;

    const handleSubmit = (event: React.FormEvent) => {
        event.preventDefault();

        if (!isValid || processing) {
            return;
        }

        setProcessing(true);

        router.post(
            verify.url(item.uuid),
            {
                decision: 'rejected',
                note: note.trim(),
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    toast.success('Déclaration Mobile Money rejetée.');
                    onClose();
                    router.reload({
                        only: ['recovery', 'operations'],
                    });
                },
                onError: (errors) => {
                    setProcessing(false);
                    const errorMsg =
                        errors.note ??
                        errors.receivable ??
                        errors.message ??
                        'Erreur lors du rejet du dépôt MoMo.';
                    toast.error(String(errorMsg));
                },
            },
        );
    };

    return (
        <div className="cash-modal-backdrop" role="presentation">
            <form
                className="cash-modal"
                role="dialog"
                aria-modal="true"
                onSubmit={handleSubmit}
            >
                <div className="cash-modal-head">
                    <div>
                        <span className="section-kicker text-destructive">
                            Anomalie Mobile Money
                        </span>
                        <h3>Rejeter la déclaration Mobile Money</h3>
                        <p>
                            Indiquez le motif de rejet de ce paiement déclaré
                            par le convoyeur.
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

                <div className="mb-4 rounded-xl border border-destructive/20 bg-destructive/10 p-3 text-xs leading-5 text-destructive dark:text-red-400">
                    <p>
                        <strong>Convoyeur :</strong> {item.conductor.name}
                    </p>
                    <p>
                        <strong>Montant déclaré :</strong>{' '}
                        {formatMoney(item.amount, 'XOF')}
                    </p>
                    <p>
                        <strong>Référence :</strong>{' '}
                        {item.reference ?? 'Non renseigné'}
                    </p>
                </div>

                <label className="field">
                    <span>
                        Motif du rejet <b>*</b>
                    </span>
                    <textarea
                        className="control min-h-24"
                        value={note}
                        onChange={(e) => setNote(e.target.value)}
                        placeholder="Ex. Référence de transaction introuvable sur le compte opérateur."
                        required
                    />
                </label>

                <div className="cash-modal-actions">
                    <button
                        type="button"
                        className="btn btn-ghost"
                        onClick={onClose}
                        disabled={processing}
                    >
                        Annuler
                    </button>
                    <button
                        type="submit"
                        className="btn btn-navy bg-destructive text-white hover:bg-destructive/90"
                        disabled={!isValid || processing}
                    >
                        {processing
                            ? 'Rejet en cours…'
                            : 'Rejeter la déclaration'}
                    </button>
                </div>
            </form>
        </div>
    );
}

function BulkRejectMomoDialog({
    uuids,
    totalAmount,
    onClose,
    onSuccess,
}: {
    uuids: string[];
    totalAmount: number;
    onClose: () => void;
    onSuccess: () => void;
}) {
    const [note, setNote] = useState('');
    const [processing, setProcessing] = useState(false);

    const isValid = note.trim().length > 0;

    const handleSubmit = async (event: React.FormEvent) => {
        event.preventDefault();

        if (!isValid || processing) {
            return;
        }

        setProcessing(true);

        try {
            const response = await fetch(bulkMomo.url(), {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': xsrfToken(),
                },
                body: JSON.stringify({
                    receivable_uuids: uuids,
                    decision: 'rejected',
                    note: note.trim(),
                }),
            });

            const json = await response.json().catch(() => null);

            if (!response.ok) {
                throw new Error(
                    json?.message ?? 'Erreur lors du rejet en masse.',
                );
            }

            const data: {
                processed: number;
                failed: Array<{ uuid: string; message: string }>;
            } = json?.data ?? { processed: 0, failed: [] };

            if (data.failed.length === 0) {
                toast.success(
                    `${data.processed} déclaration${data.processed > 1 ? 's' : ''} Mobile Money rejetée${data.processed > 1 ? 's' : ''} avec succès.`,
                );
            } else if (data.processed > 0) {
                toast.warning(
                    `${data.processed} rejetée${data.processed > 1 ? 's' : ''}, ${data.failed.length} échec${data.failed.length > 1 ? 's' : ''} : ${data.failed.map((f) => f.message).join(', ')}`,
                );
            } else {
                toast.error(
                    `Échec du traitement (${data.failed.length}) : ${data.failed.map((f) => f.message).join(', ')}`,
                );
            }

            onSuccess();
            router.reload({ only: ['recovery'] });
        } catch (error) {
            toast.error(
                error instanceof Error
                    ? error.message
                    : 'Erreur lors du rejet en masse.',
            );
        } finally {
            setProcessing(false);
        }
    };

    return (
        <div className="cash-modal-backdrop" role="presentation">
            <form
                className="cash-modal"
                role="dialog"
                aria-modal="true"
                onSubmit={handleSubmit}
            >
                <div className="cash-modal-head">
                    <div>
                        <span className="section-kicker text-destructive">
                            Rejet groupé
                        </span>
                        <h3>Rejeter les déclarations Mobile Money</h3>
                        <p>
                            Indiquez le motif de rejet pour les{' '}
                            {uuids.length} déclarations sélectionnées.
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

                <div className="mb-4 rounded-xl border border-destructive/20 bg-destructive/10 p-3 text-xs leading-5 text-destructive dark:text-red-400">
                    <p>
                        <strong>Déclarations sélectionnées :</strong>{' '}
                        {uuids.length}
                    </p>
                    <p>
                        <strong>Montant total cumulé :</strong>{' '}
                        {formatMoney(totalAmount, 'XOF')}
                    </p>
                </div>

                <label className="field">
                    <span>
                        Motif du rejet groupé <b>*</b>
                    </span>
                    <textarea
                        className="control min-h-24"
                        value={note}
                        onChange={(e) => setNote(e.target.value)}
                        placeholder="Ex. Références introuvables sur les relevés opérateurs."
                        required
                    />
                </label>

                <div className="cash-modal-actions">
                    <button
                        type="button"
                        className="btn btn-ghost"
                        onClick={onClose}
                        disabled={processing}
                    >
                        Annuler
                    </button>
                    <button
                        type="submit"
                        className="btn btn-navy bg-destructive text-white hover:bg-destructive/90"
                        disabled={!isValid || processing}
                    >
                        {processing
                            ? 'Rejet en cours…'
                            : `Rejeter les ${uuids.length} déclarations`}
                    </button>
                </div>
            </form>
        </div>
    );
}
