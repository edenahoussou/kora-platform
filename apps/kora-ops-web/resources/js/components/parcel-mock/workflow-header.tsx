import { Mi } from '@/components/parcel-mock/material-icon';
import type { RouteSelection } from '@/components/parcel-mock/screen-route';

const STEPS = [
    'Trajet & Départ',
    'Pesée & Coordonnées',
    'Tarification & Encaissement',
    'Étiquette & Reçu',
];

type WorkflowHeaderProps = {
    currentStep: number;
    mode: RouteSelection['mode'];
    onModeChange: (mode: RouteSelection['mode']) => void;
};

export function WorkflowHeader({
    currentStep,
    mode,
    onModeChange,
}: WorkflowHeaderProps) {
    return (
        <header className="flex w-full flex-col gap-5 pt-6">
            <div className="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                <div>
                    <nav
                        aria-label="Fil d’Ariane"
                        className="kora-breadcrumb mb-2 flex items-center gap-1.5 text-[0.6875rem] text-muted-foreground"
                    >
                        <span>KORA OPS</span>
                        <span aria-hidden="true">/</span>
                        <span>Vente</span>
                        <span aria-hidden="true">/</span>
                        <span className="font-bold text-foreground">Colis</span>
                    </nav>
                    <h1 className="text-[clamp(1.8rem,3vw,2.65rem)] font-extrabold tracking-[-0.055em] text-foreground">
                        Enregistrement &amp; Dépôt de Colis au Guichet
                    </h1>
                </div>

                <div
                    aria-label="Mode d'arrivée du client"
                    className="inline-flex self-start rounded-xl border border-pg-line bg-pg-mid p-1 lg:self-auto"
                    role="group"
                >
                    <button
                        aria-pressed={mode === 'direct'}
                        className={`flex items-center gap-2 rounded-lg px-4 py-2.5 text-[13px] leading-[18px] font-semibold transition-all duration-150 active:scale-95 ${
                            mode === 'direct'
                                ? 'bg-gold text-kora'
                                : 'text-pg-ink hover:text-kora'
                        }`}
                        onClick={() => onModeChange('direct')}
                        type="button"
                    >
                        <Mi name="add_box" className="text-lg" />
                        <span>Nouvel Envoi Direct</span>
                        <kbd className="rounded bg-white/70 px-1.5 py-0.5 text-[11px] font-bold text-kora">
                            Alt+N
                        </kbd>
                    </button>
                    <button
                        aria-pressed={mode === 'prereg'}
                        className={`flex items-center gap-2 rounded-lg px-4 py-2.5 text-[13px] leading-[18px] font-semibold transition-all duration-150 active:scale-95 ${
                            mode === 'prereg'
                                ? 'bg-gold text-kora'
                                : 'text-pg-ink hover:text-kora'
                        }`}
                        onClick={() => onModeChange('prereg')}
                        type="button"
                    >
                        <Mi name="qr_code_2" className="text-lg" />
                        <span>Pré-enregistrement Client</span>
                        <span className="rounded-full bg-kora px-2 py-0.5 text-[11px] font-bold text-white">
                            5 en attente
                        </span>
                        <kbd className="rounded bg-white px-1.5 py-0.5 text-[11px] font-bold text-pg-ink">
                            Alt+R
                        </kbd>
                    </button>
                </div>
            </div>

            <ol
                aria-label="Progression de l'enregistrement"
                className="grid grid-cols-1 gap-3 rounded-xl border border-pg-line bg-white p-4 sm:grid-cols-2 lg:grid-cols-4"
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
                                    ? 'parcel-mock-step-current border-gold bg-pg-low'
                                    : 'border-pg-line bg-pg-bright'
                            }`}
                            key={label}
                        >
                            <span
                                className={`flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-[11px] font-bold ${
                                    isActive
                                        ? 'bg-gold text-kora'
                                        : isComplete
                                          ? 'bg-pg-ok text-white'
                                          : 'bg-pg-high text-pg-ink'
                                }`}
                            >
                                {isComplete ? (
                                    <Mi
                                        name="check"
                                        className="parcel-mock-check-in text-base"
                                    />
                                ) : (
                                    step
                                )}
                            </span>
                            <div className="flex min-w-0 flex-col">
                                <span
                                    className={`truncate text-[13px] leading-[18px] font-semibold ${
                                        isActive
                                            ? 'text-kora'
                                            : isComplete
                                              ? 'text-pg-ok'
                                              : 'text-pg-ink'
                                    }`}
                                >
                                    {step}. {label}
                                </span>
                                <span className="text-[12px] text-pg-ink">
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
