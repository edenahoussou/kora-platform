import { Head, usePoll } from '@inertiajs/react';
import { ArrowLeft, Plus } from 'lucide-react';
import { useState } from 'react';
import type { RecoveryBoard } from '@/components/cash/cash-shared';
import {
    ConductorRecoveryPanel,
    DeclareRemittanceDialog,
} from '@/components/cash/conductor-recovery-panel';
import { cash } from '@/routes';

type Props = {
    recovery: RecoveryBoard;
};

export default function CashReversementsPage({ recovery }: Props) {
    usePoll(30000, { only: ['recovery'] });

    const [declareOpen, setDeclareOpen] = useState(false);
    const [selectedConductorUuid, setSelectedConductorUuid] = useState<
        string | undefined
    >(undefined);

    const openDeclare = () => {
        setSelectedConductorUuid(undefined);
        setDeclareOpen(true);
    };

    return (
        <>
            <Head title="Reversements convoyeurs" />
            <div className="cash-page">
                <div className="kora-page-head cash-reveal mb-6 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                    <div>
                        <div className="kora-breadcrumb mb-2 text-[0.6875rem] text-muted-foreground">
                            <a
                                href={cash.url()}
                                className="hover:text-foreground"
                            >
                                KORA OPS / Finance / Caisse
                            </a>{' '}
                            / Reversements convoyeurs
                        </div>
                        <h1 className="text-[clamp(1.8rem,3vw,2.65rem)] font-extrabold tracking-[-0.055em] text-foreground">
                            Reversements convoyeurs
                        </h1>
                        <p className="mt-1.5 text-[0.8125rem] leading-6 text-muted-foreground">
                            Suivez les créances des convoyeurs, déclarez et
                            réceptionnez les reversements d'espèces, et
                            rapprochez les dépôts Mobile Money.
                        </p>
                    </div>
                    <div className="actions flex items-center gap-2">
                        {recovery?.canManage && (
                            <button
                                type="button"
                                className="btn btn-primary"
                                onClick={openDeclare}
                            >
                                <Plus className="size-4" /> Déclarer un
                                reversement
                            </button>
                        )}
                        <a href={cash.url()} className="btn btn-ghost">
                            <ArrowLeft className="size-4" /> Retour à la caisse
                        </a>
                    </div>
                </div>

                {recovery !== null && (
                    <ConductorRecoveryPanel recovery={recovery} />
                )}

                {declareOpen && recovery && (
                    <DeclareRemittanceDialog
                        conductors={recovery.conductors}
                        initialConductorUuid={selectedConductorUuid}
                        onClose={() => setDeclareOpen(false)}
                    />
                )}
            </div>
        </>
    );
}
