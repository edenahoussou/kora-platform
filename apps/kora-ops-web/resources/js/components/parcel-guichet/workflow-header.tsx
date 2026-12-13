import { Mi } from '@/components/parcel-guichet/material-icon';
import { ParcelChoiceButton } from '@/components/parcel-guichet/parcel-choice-button';

const STEPS = [
    'Trajet & Départ',
    'Pesée & Coordonnées',
    'Tarification & Encaissement',
    'Étiquette & Reçu',
];

type WorkflowHeaderProps = {
    currentStep: number;
    mode: 'direct' | 'prereg';
    onModeChange: (mode: 'direct' | 'prereg') => void;
    preregCount: number;
};

export function WorkflowHeader({
    currentStep,
    mode,
    onModeChange,
    preregCount,
}: WorkflowHeaderProps) {
    return (
        <header className="flex w-full flex-col gap-5">
            <div className="kora-page-head">
                <nav
                    aria-label="Fil d’Ariane"
                    className="kora-breadcrumb mb-2 flex items-center gap-1.5 text-[0.6875rem] text-muted-foreground"
                >
                    <span>KORA OPS</span>
                    <span aria-hidden="true">/</span>
                    <span>Vente</span>
                    <span aria-hidden="true">/</span>
                    <span className="font-bold text-foreground">
                        Colis Guichet
                    </span>
                </nav>
                <div className="flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between">
                    <h1 className="text-[clamp(1.8rem,3vw,2.65rem)] font-extrabold tracking-[-0.055em] text-foreground">
                        Enregistrement &amp; Dépôt de Colis au Guichet
                    </h1>
                    <div
                        aria-label="Mode d'arrivée du client"
                        className="inline-flex self-start rounded-xl border border-border bg-muted p-1 lg:self-auto"
                        role="group"
                    >
                        <ParcelChoiceButton
                            hint="Créer un nouvel envoi au guichet."
                            aria-pressed={mode === 'direct'}
                            className={`flex items-center gap-2 rounded-lg px-4 py-2.5 text-[13px] leading-[18px] font-semibold transition-all duration-150 active:scale-95 ${
                                mode === 'direct'
                                    ? 'bg-gold text-kora'
                                    : 'text-muted-foreground hover:text-foreground'
                            }`}
                            onClick={() => onModeChange('direct')}
                            type="button"
                        >
                            <Mi name="touch_app" className="text-lg" />
                            <span>Nouvel Envoi Direct</span>
                            <kbd className="rounded bg-white/70 px-1.5 py-0.5 text-[11px] font-bold text-kora">
                                Alt+N
                            </kbd>
                        </ParcelChoiceButton>
                        <ParcelChoiceButton
                            hint="Accéder à la recherche des pré-enregistrements."
                            aria-controls="parcel-preregistrations"
                            className={`flex items-center gap-2 rounded-lg px-4 py-2.5 text-[13px] leading-[18px] font-semibold transition-all duration-150 active:scale-95 ${
                                mode === 'prereg'
                                    ? 'bg-gold text-kora'
                                    : 'text-muted-foreground hover:text-foreground'
                            }`}
                            onClick={() => onModeChange('prereg')}
                            type="button"
                        >
                            <Mi name="touch_app" className="text-lg" />
                            <span>Pré-enregistrements</span>
                            {preregCount > 0 && (
                                <span className="rounded-full bg-kora px-2 py-0.5 text-[11px] font-bold text-white">
                                    {preregCount} en attente
                                </span>
                            )}
                            <kbd className="rounded bg-card px-1.5 py-0.5 text-[11px] font-bold text-muted-foreground">
                                Alt+R
                            </kbd>
                        </ParcelChoiceButton>
                    </div>
                </div>
            </div>

            <ol
                aria-label="Progression de l'enregistrement"
                className="grid grid-cols-1 gap-3 rounded-xl border border-border bg-card p-4 sm:grid-cols-2 lg:grid-cols-4"
            >
                {STEPS.map((label, index) => {
                    const step = index + 1;
                    const isActive = step === currentStep;
                    const isComplete = step < currentStep;

                    return (
                        <li
                            aria-current={isActive ? 'step' : undefined}
                            className={`flex items-center gap-3 rounded-lg border p-2.5 transition-all duration-300 ease-out ${
                                isActive
                                    ? 'parcel-workflow-step-current border-gold bg-muted'
                                    : 'border-border bg-muted'
                            }`}
                            key={label}
                        >
                            <span
                                className={`flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-[11px] font-bold ${
                                    isActive
                                        ? 'bg-gold text-kora'
                                        : isComplete
                                          ? 'bg-emerald-600 text-white'
                                          : 'bg-muted text-muted-foreground'
                                }`}
                            >
                                {isComplete ? (
                                    <Mi
                                        name="check"
                                        className="parcel-workflow-check-in text-base"
                                    />
                                ) : (
                                    step
                                )}
                            </span>
                            <div className="flex min-w-0 flex-col">
                                <span
                                    className={`truncate text-[13px] leading-[18px] font-semibold ${
                                        isActive
                                            ? 'text-foreground'
                                            : isComplete
                                              ? 'text-emerald-600 dark:text-emerald-400'
                                              : 'text-muted-foreground'
                                    }`}
                                >
                                    {step}. {label}
                                </span>
                                <span className="text-[12px] text-muted-foreground">
                                    {isActive
                                        ? 'En cours'
                                        : isComplete
                                          ? 'Terminé'
                                          : 'À suivre'}
                                </span>
                            </div>
                        </li>
                    );
                })}
            </ol>
        </header>
    );
}
