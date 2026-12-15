import { Head, Link, router, usePoll } from '@inertiajs/react';
import {
    BookOpen,
    CalendarClock,
    ChevronLeft,
    ChevronRight,
    CircleHelp,
    FilePlus2,
    Filter,
    HelpCircle,
    Layers,
    ListChecks,
    Loader2,
    Lock,
    Plus,
    RotateCcw,
    Send,
    Settings2,
    Sparkles,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { OnboardingTour } from '@/components/onboarding/onboarding-tour';
import type { OnboardingStep } from '@/components/onboarding/onboarding-tour';
import { ItemPanel } from '@/components/programming/item-panel';
import {
    freshDeparture,
    fromSaved,
    stopCatalog,
    useCurrentMinute,
} from '@/components/programming/one-off';
import type {
    OneOffDeparture,
    PhysicalPoint,
    SavedOneOff,
} from '@/components/programming/one-off';
import '@/components/programming/one-off-motion.css';
import { OneOffEditor } from '@/components/programming/one-off-editor';
import { PlanningCalendar } from '@/components/programming/planning-calendar';
import { ProgrammePanel } from '@/components/programming/programme-panel';
import {
    ProgrammingButton as Button,
    ProgrammingInput as Input,
    Confirm,
    dateLabel,
    Empty,
    Errors,
    PrimaryButton,
    SearchInput,
    SelectField,
    shiftDate,
    StateBadge,
    states,
    Surface,
    today,
    useProgrammingRequest,
} from '@/components/programming/shared';
import { corridorTimezoneOptions } from '@/components/programming/timezone-utils';
import type {
    PlanningItem,
    Programme,
    References,
    Run,
    Template,
} from '@/components/programming/types';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useOnboarding } from '@/hooks/use-onboarding';
import { cn } from '@/lib/utils';
import departures from '@/routes/departures';
import programming from '@/routes/programming';
import itemRoutes from '@/routes/programming/items';
import programmeRoutes from '@/routes/programming/programmes';
import templateRoutes from '@/routes/programming/templates';

type Props = {
    items: PlanningItem[];
    references: References;
    templates: Template[];
    programmes: Programme[];
    runs: Run[];
    from: string;
    until: string;
    filters: Record<string, string>;
    counts: Record<string, number>;
    canCancel: boolean;
    oneOffStops: PhysicalPoint[];
    oneOffDepartures: SavedOneOff[];
};

type DepartureRevision = Pick<PlanningItem, 'uuid' | 'revision'>;
type MutationResult = {
    processed: number;
    queued?: number;
    errors: Record<string, string>;
};

const ONBOARDING_STEPS: OnboardingStep[] = [
    {
        target: '[data-onboarding="prog-header"]',
        title: 'Bienvenue sur la Programmation',
        body: "C'est ici que vous générez vos départs réguliers depuis des modèles types, affectez vos bus et publiez vos plannings pour la vente.",
        side: 'bottom',
    },
    {
        target: '[data-onboarding="prog-flow"]',
        title: 'Le parcours en 3 étapes',
        body: "Créez d'abord un modèle de départs (semaine type), puis préparez une période (programme), et enfin contrôlez et publiez le planning.",
        side: 'bottom',
    },
    {
        target: '[data-onboarding="prog-stats"]',
        title: 'Suivi opérationnel',
        body: "Suivez en temps réel combien de départs sont prêts à publier, à corriger ou déjà en vente. Cliquez sur l'icône d'aide pour afficher les compteurs.",
        side: 'right',
    },
    {
        target: '[data-onboarding="prog-tabs"]',
        title: 'Onglets de navigation',
        body: 'Basculez entre la grille du planning (vue semaine/mois/liste), les modèles de départs et les programmes de périodes.',
        side: 'bottom',
    },
    {
        target: '[data-onboarding="prog-calendar"]',
        title: 'Grille du planning',
        body: 'Visualisez tous les départs générés. Cliquez sur un départ pour voir le détail, ou sélectionnez-en plusieurs pour des actions en lot.',
        side: 'right',
    },
    {
        target: '[data-onboarding="prog-bulk"]',
        title: 'Actions en lot',
        body: 'Sélectionnez plusieurs départs puis publiez-les, affectez un bus ou excluez des dates. La barre apparaît automatiquement.',
        side: 'top',
    },
    {
        target: '[data-onboarding="prog-guide"]',
        title: 'Guide rapide',
        body: 'Créez votre premier modèle si vos départs ont des horaires fixes, puis appliquez-le pour générer vos programmes.',
        side: 'left',
    },
];

export default function ProgrammingPage({
    items,
    references: refs,
    templates,
    programmes,
    runs,
    from,
    until,
    filters,
    counts,
    canCancel,
    oneOffStops,
    oneOffDepartures,
}: Props) {
    const [editor, setEditor] = useState<{
        entry: OneOffDeparture;
        tariffOnly: boolean;
    } | null>(null);
    const [highlighted, setHighlighted] = useState<{
        id: string;
        revision: number;
    } | null>(null);
    const oneOffButton = useRef<HTMLButtonElement>(null);
    const workspaceDate = new Intl.DateTimeFormat('sv-SE', {
        timeZone: refs.timezone,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    }).format(new Date());
    const now = useCurrentMinute();
    const catalog = stopCatalog(refs.lines, oneOffStops);
    const filteredRoute = catalog.routes.find(
        (route) => route.uuid === filters.line,
    );
    const timezones = corridorTimezoneOptions(refs.timezones);
    const defaultTimezone = timezones.some(({ uuid }) => uuid === refs.timezone)
        ? refs.timezone
        : '';
    const [selected, setSelected] = useState<string[]>([]);
    const [detail, setDetail] = useState<PlanningItem | null>(null);
    const [programme, setProgramme] = useState<Programme | null>(null);
    const [action, setAction] = useState<
        'publish' | 'assign' | 'exclude' | null
    >(null);
    const [bus, setBus] = useState('');
    const [search, setSearch] = useState('');
    const [archive, setArchive] = useState<Template | null>(null);
    const [cancelPeriodOpen, setCancelPeriodOpen] = useState(false);
    const [publication, setPublication] = useState<DepartureRevision[] | null>(
        null,
    );
    const [cancelPassword, setCancelPassword] = useState('');
    const [result, setResult] = useState('');
    const [loading, setLoading] = useState(false);
    const [showGuide, setShowGuide] = useState(
        templates.length === 0 && programmes.length === 0,
    );
    const api = useProgrammingRequest();
    usePoll(15000, {
        only: ['runs', 'programmes', 'items', 'counts', 'oneOffDepartures'],
    });
    const onboarding = useOnboarding('programming');

    // Auto-start the tour on first visit, then hand control to the user.
    useEffect(() => {
        if (onboarding.shouldAutoStart && !editor) {
            const timer = setTimeout(() => onboarding.start(), 400);

            return () => clearTimeout(timer);
        }
    }, [onboarding.shouldAutoStart, editor]); // eslint-disable-line react-hooks/exhaustive-deps

    const tab = filters.tab ?? 'planning';
    const visibleReady = items.filter(
        (item) =>
            !item.manual &&
            item.state === 'ready' &&
            item.date >= from &&
            item.date <= until,
    );
    const visibleRevisions = new Map(
        visibleReady.map((item) => [item.uuid, item.revision]),
    );
    const confirmedItems =
        publication?.filter(
            (item) => visibleRevisions.get(item.uuid) === item.revision,
        ) ?? [];
    const publicationLabel =
        confirmedItems.length === 1
            ? 'Publier 1 départ'
            : `Publier ${confirmedItems.length} départs`;

    function periodDate(direction: number) {
        if (filters.view === 'month') {
            const date = new Date(`${filters.date.slice(0, 7)}-01T12:00:00Z`);
            date.setUTCMonth(date.getUTCMonth() + direction);

            return date.toISOString().slice(0, 10);
        }

        return shiftDate(
            filters.date,
            direction * (filters.view === 'list' ? 1 : 7),
        );
    }

    function navigate(patch: Record<string, string>) {
        setSelected([]);
        setPublication(null);
        router.get(
            programming.index.url(),
            { ...filters, ...patch },
            {
                preserveState: true,
                preserveScroll: true,
                onStart: () => setLoading(true),
                onFinish: () => setLoading(false),
            },
        );
    }

    async function open(item: PlanningItem) {
        if (item.manual && item.departureUuid) {
            router.visit(departures.show.url(item.departureUuid));

            return;
        }

        const loaded = await api.send<PlanningItem>(
            itemRoutes.show.url(item.uuid),
            undefined,
            'get',
        );

        if (loaded) {
            setDetail(loaded);
        }
    }

    async function act() {
        const selection = items.filter((i) => selected.includes(i.uuid));
        const response = await api.send<MutationResult>(
            programming.actions.url(),
            {
                operation: action,
                items: selection.map((i) => ({
                    uuid: i.uuid,
                    revision: i.revision,
                })),
                changes: action === 'assign' ? { bus_uuid: bus || null } : {},
            },
        );

        if (response) {
            setAction(null);
            setResult(
                response.queued
                    ? `${response.queued} départs en cours de traitement. Le planning se met à jour automatiquement.`
                    : `${response.processed} départ(s) traité(s) avec succès. ${Object.keys(response.errors).length} élément(s) à vérifier.`,
            );
            api.setErrors(response.errors);
            setSelected([]);
            router.reload();
        }
    }

    async function publishVisible() {
        if (!confirmedItems.length || api.busy || loading) {
            return;
        }

        const response = await api.send<MutationResult>(
            programming.actions.url(),
            {
                operation: 'publish',
                items: confirmedItems,
                strict_selection: true,
            },
        );

        if (!response) {
            return;
        }

        setPublication(null);
        setSelected([]);
        api.setErrors(response.errors);
        setResult(
            response.queued
                ? `Publication lancée pour ${response.queued} départs. Le planning se met à jour automatiquement.`
                : response.processed === 1
                  ? '1 départ publié.'
                  : `${response.processed} départs publiés.`,
        );
        router.reload({ only: ['items', 'counts', 'runs'] });
    }

    async function cancelPeriod() {
        setLoading(true);
        const response = await api.send<{
            cancelled: number;
            protected: number;
            total: number;
        }>('/programming/cancel-period', {
            from,
            until,
            filters,
            password: cancelPassword,
        });

        setLoading(false);

        if (response) {
            setCancelPeriodOpen(false);
            setCancelPassword('');
            setResult(
                `${response.cancelled} départ(s) annulé(s) sur la période. ${response.protected} départ(s) avec passagers protégé(s) et préservé(s).`,
            );
            router.reload();
        }
    }

    const selection = items.filter((i) => selected.includes(i.uuid));
    const ready = selection.filter((i) => i.state === 'ready').length;
    const matchingTemplates = templates.filter((t) =>
        t.name.toLocaleLowerCase().includes(search.toLocaleLowerCase()),
    );
    const publishedCount = counts.published ?? 0;
    const readyCount = counts.ready ?? 0;
    const blockedCount = counts.blocked ?? 0;

    const flow = [
        {
            icon: Layers,
            title: '1. Modèles de départs',
            text: 'Configurez une semaine type (liaisons, arrêts, horaires réguliers) une seule fois.',
            href: templateRoutes.create(),
            action: 'Créer un modèle',
        },
        {
            icon: CalendarClock,
            title: '2. Préparer une période',
            text: 'Générez les départs sur une plage de dates (ex: 1 mois) avec vos exceptions.',
            href: programmeRoutes.create(),
            action: 'Nouveau programme',
        },
        {
            icon: ListChecks,
            title: '3. Contrôler & Publier',
            text: 'Affectez les bus et équipages, résolvez les alertes et mettez en vente.',
            href: programming.index({ query: { tab: 'planning' } }),
            action: 'Voir le planning',
        },
    ];

    const hasActiveFilters = Object.entries(filters).some(
        ([k, v]) =>
            [
                'line',
                'bus',
                'person',
                'programme',
                'direction',
                'exceptions',
            ].includes(k) && v,
    );

    if (editor) {
        const origin = filteredRoute?.points[0];
        const destination = filteredRoute?.points.at(-1);

        return (
            <OneOffEditor
                key={editor.entry.id}
                initial={editor.entry}
                catalog={catalog}
                people={refs.people}
                prefill={origin && destination ? { origin, destination } : null}
                timezones={timezones}
                tariffOnly={editor.tariffOnly}
                onClose={() => {
                    setEditor(null);
                    requestAnimationFrame(() => oneOffButton.current?.focus());
                }}
                onSave={(entry) => {
                    setEditor(null);
                    setHighlighted((previous) => ({
                        id: entry.id,
                        revision: (previous?.revision ?? 0) + 1,
                    }));
                    navigate({
                        tab: 'planning',
                        date: entry.date,
                        view: 'list',
                        ...(filters.line && { line: '' }),
                        ...(filters.programme && { programme: '' }),
                        ...(filters.bus &&
                            filters.bus !== entry.bus_uuid && { bus: '' }),
                        ...(filters.person &&
                            !Object.values(entry.crew).includes(
                                filters.person,
                            ) && { person: '' }),
                        ...(filters.direction === 'return' && {
                            direction: '',
                        }),
                        ...(filters.exceptions === '1' && { exceptions: '0' }),
                        ...(filters.state &&
                            filters.state !== entry.state && { state: '' }),
                    });
                }}
            />
        );
    }

    return (
        <>
            <Head title="Programmation des départs" />
            <div className="grid w-full gap-6 pb-24">
                {/* HEADER */}
                <header
                    data-onboarding="prog-header"
                    className="flex flex-col gap-5"
                >
                    <div>
                        <div className="mb-2 text-xs font-semibold text-muted-foreground">
                            KORA OPS / Exploitation / Programmation
                        </div>
                        <h1 className="text-[clamp(1.8rem,3vw,2.5rem)] font-extrabold tracking-[-0.04em] text-foreground">
                            Programmation des départs
                        </h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            Générez vos départs réguliers depuis des modèles
                            types, affectez vos bus et publiez vos plannings
                            pour la vente.
                        </p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2.5">
                        <Button
                            type="button"
                            variant="ghost"
                            onClick={onboarding.start}
                            className="h-11 rounded-xl px-3 text-xs font-bold text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                        >
                            <HelpCircle className="size-4" strokeWidth={1.8} />
                            Parcours guidé
                        </Button>
                        <Button
                            ref={oneOffButton}
                            type="button"
                            variant="outline"
                            className="cursor-pointer gap-2 border-transparent bg-emerald-700 text-white hover:border-transparent hover:bg-emerald-800 hover:text-white focus-visible:ring-emerald-500/60 dark:bg-emerald-700 dark:hover:bg-emerald-800"
                            onClick={() =>
                                setEditor({
                                    entry: freshDeparture(
                                        filters.date || workspaceDate,
                                        defaultTimezone,
                                    ),
                                    tariffOnly: false,
                                })
                            }
                        >
                            <FilePlus2 size={15} />
                            Départ ponctuel
                        </Button>
                        <PrimaryButton asChild className="gap-2 shadow-sm">
                            <Link
                                href={
                                    tab === 'templates'
                                        ? templateRoutes.create()
                                        : programmeRoutes.create()
                                }
                            >
                                <Plus size={15} />
                                {tab === 'templates'
                                    ? 'Créer un modèle'
                                    : 'Préparer une période'}
                            </Link>
                        </PrimaryButton>
                        {tab === 'planning' && (
                            <div className="flex flex-wrap items-center gap-2.5 sm:ml-auto">
                                <Button
                                    type="button"
                                    variant="outline"
                                    disabled={
                                        loading ||
                                        api.busy ||
                                        visibleReady.length === 0
                                    }
                                    onClick={() => {
                                        api.setErrors({});
                                        setPublication(
                                            visibleReady.map(
                                                ({ uuid, revision }) => ({
                                                    uuid,
                                                    revision,
                                                }),
                                            ),
                                        );
                                    }}
                                    className="cursor-pointer gap-2 border-white/15 bg-kora text-white hover:border-white/25 hover:bg-kora/90 hover:text-white dark:bg-kora dark:hover:bg-kora/80"
                                >
                                    <Send size={15} />
                                    Publier les départs prêts
                                    <span className="rounded-md bg-white/15 px-1.5 py-0.5 tabular-nums">
                                        {visibleReady.length}
                                    </span>
                                </Button>
                                {canCancel && (
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={() =>
                                            setCancelPeriodOpen(true)
                                        }
                                        className="cursor-pointer gap-2 border-destructive/35 text-destructive hover:border-destructive/60 hover:bg-destructive/10 hover:text-destructive dark:hover:bg-destructive/10"
                                    >
                                        <RotateCcw size={15} />
                                        Annuler la programmation
                                    </Button>
                                )}
                            </div>
                        )}
                    </div>
                </header>

                {/* FLOW GUIDANCE CARDS */}
                <section
                    data-onboarding="prog-flow"
                    className="grid gap-4 md:grid-cols-3"
                    aria-label="Parcours de programmation"
                >
                    {flow.map(
                        ({
                            icon: Icon,
                            title,
                            text,
                            href,
                            action: actionLabel,
                        }) => (
                            <Link
                                key={title}
                                href={href}
                                className="group flex flex-col justify-between rounded-2xl border border-border bg-card p-5 transition-all duration-200 hover:-translate-y-0.5 hover:border-gold hover:shadow-xs"
                            >
                                <div>
                                    <span className="grid size-10 place-items-center rounded-xl bg-gold/15 text-kora transition-transform group-hover:scale-105 dark:text-gold">
                                        <Icon size={20} strokeWidth={2} />
                                    </span>
                                    <h2 className="mt-4 text-sm font-extrabold tracking-[-0.02em] text-foreground">
                                        {title}
                                    </h2>
                                    <p className="mt-1.5 text-xs leading-relaxed text-muted-foreground">
                                        {text}
                                    </p>
                                </div>
                                <span className="mt-4 inline-flex items-center gap-1 text-xs font-extrabold text-kora dark:text-gold">
                                    {actionLabel}{' '}
                                    <ChevronRight
                                        size={14}
                                        className="transition-transform group-hover:translate-x-1"
                                    />
                                </span>
                            </Link>
                        ),
                    )}
                </section>

                {/* OVERVIEW STATS */}
                <section
                    data-onboarding="prog-stats"
                    className="grid grid-flow-dense gap-4 md:grid-cols-12"
                    aria-label="État de la programmation"
                >
                    <div className="rounded-2xl border border-border bg-card p-5 md:col-span-8">
                        <div className="flex items-start justify-between gap-4">
                            <div>
                                <span className="text-[0.6875rem] font-bold tracking-wider text-gold uppercase">
                                    Suivi opérationnel
                                </span>
                                <h2 className="mt-1 text-lg font-extrabold tracking-[-0.03em] text-foreground">
                                    Départs à surveiller et à publier
                                </h2>
                            </div>
                            <button
                                type="button"
                                onClick={() => setShowGuide((value) => !value)}
                                title="Afficher ou masquer les compteurs"
                                aria-expanded={showGuide}
                                className="grid size-8 shrink-0 place-items-center rounded-lg border border-border text-muted-foreground transition-colors hover:border-gold hover:text-foreground"
                            >
                                <CircleHelp size={16} />
                            </button>
                        </div>
                        {showGuide && (
                            <div className="mt-4 grid gap-3 border-t border-border pt-4 sm:grid-cols-3">
                                <div className="rounded-xl border border-gold/20 bg-gold/10 p-3.5">
                                    <span className="text-2xl font-black text-foreground tabular-nums">
                                        {readyCount}
                                    </span>
                                    <p className="mt-0.5 text-xs font-semibold text-muted-foreground">
                                        Prêts à publier (Complets)
                                    </p>
                                </div>
                                <div className="rounded-xl border border-destructive/20 bg-destructive/10 p-3.5">
                                    <span className="text-2xl font-black text-destructive tabular-nums">
                                        {blockedCount}
                                    </span>
                                    <p className="mt-0.5 text-xs font-semibold text-muted-foreground">
                                        À corriger (Alertes)
                                    </p>
                                </div>
                                <div className="rounded-xl border border-emerald-500/20 bg-emerald-500/10 p-3.5">
                                    <span className="text-2xl font-black text-emerald-600 tabular-nums dark:text-emerald-400">
                                        {publishedCount}
                                    </span>
                                    <p className="mt-0.5 text-xs font-semibold text-muted-foreground">
                                        Déjà publiés (En vente)
                                    </p>
                                </div>
                            </div>
                        )}
                    </div>

                    <div
                        data-onboarding="prog-guide"
                        className="flex flex-col justify-between rounded-2xl border border-gold/30 bg-gold/[0.08] p-5 md:col-span-4"
                    >
                        <div>
                            <div className="flex items-center gap-2 text-xs font-extrabold text-kora dark:text-gold">
                                <Settings2 size={16} />
                                Guide rapide
                            </div>
                            <p className="mt-2 text-xs leading-relaxed text-foreground/90">
                                Commencez par créer un <strong>modèle</strong>{' '}
                                si vos départs ont des horaires fixes.
                                Appliquez-le ensuite pour générer vos{' '}
                                <strong>programmes</strong>.
                            </p>
                        </div>
                        <Link
                            href={templateRoutes.create()}
                            className="mt-4 inline-flex items-center gap-1.5 text-xs font-extrabold text-kora dark:text-gold"
                        >
                            <BookOpen size={14} /> Créer votre premier modèle de
                            départs
                        </Link>
                    </div>
                </section>

                {/* TABS NAVIGATION */}
                <nav
                    data-onboarding="prog-tabs"
                    className="flex gap-2 border-b border-border pb-1"
                    aria-label="Onglets de programmation"
                >
                    {[
                        ['planning', 'Grille du Planning'],
                        ['templates', 'Modèles de départs'],
                        ['programmes', 'Programmes de périodes'],
                    ].map(([key, label]) => (
                        <button
                            key={key}
                            onClick={() => navigate({ tab: key })}
                            aria-current={tab === key ? 'page' : undefined}
                            className={`rounded-lg px-4 py-2.5 text-xs font-extrabold transition-colors ${
                                tab === key
                                    ? 'bg-kora text-white shadow-xs dark:bg-gold dark:text-kora'
                                    : 'text-muted-foreground hover:bg-muted hover:text-foreground'
                            }`}
                        >
                            {label}
                        </button>
                    ))}
                </nav>

                <Errors errors={api.errors} />

                {result && (
                    <div
                        role="status"
                        className="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-4 text-xs font-semibold text-emerald-800 dark:text-emerald-300"
                    >
                        {result}
                    </div>
                )}

                {/* PLANNING TAB */}
                {tab === 'planning' && (
                    <>
                        {/* CALENDAR CONTROLS */}
                        <div className="flex flex-wrap items-center justify-between gap-4 rounded-2xl border border-border bg-card p-4">
                            <div className="flex flex-wrap items-center gap-2">
                                <Button
                                    variant="outline"
                                    size="icon"
                                    aria-label="Période précédente"
                                    onClick={() =>
                                        navigate({
                                            date: periodDate(-1),
                                        })
                                    }
                                >
                                    <ChevronLeft size={16} />
                                </Button>
                                <Button
                                    variant="outline"
                                    onClick={() => navigate({ date: today() })}
                                >
                                    Aujourd’hui
                                </Button>
                                <Button
                                    variant="outline"
                                    size="icon"
                                    aria-label="Période suivante"
                                    onClick={() =>
                                        navigate({
                                            date: periodDate(1),
                                        })
                                    }
                                >
                                    <ChevronRight size={16} />
                                </Button>
                                <Input
                                    id="planning-date"
                                    type="date"
                                    value={filters.date}
                                    className="h-10 w-auto"
                                    onChange={(e) => {
                                        if (e.target.value) {
                                            navigate({ date: e.target.value });
                                        }
                                    }}
                                />
                                <span className="ml-2 text-xs font-extrabold text-foreground">
                                    {dateLabel(from)} — {dateLabel(until)}
                                </span>
                            </div>

                            <div className="flex rounded-[10px] border border-border bg-muted/40 p-1">
                                {[
                                    ['week', 'Semaine'],
                                    ['month', 'Mois'],
                                    ['list', 'Liste'],
                                ].map(([key, label]) => (
                                    <button
                                        key={key}
                                        aria-pressed={filters.view === key}
                                        onClick={() => navigate({ view: key })}
                                        className={`rounded-lg px-3.5 py-1.5 text-xs font-extrabold transition-all ${
                                            filters.view === key
                                                ? 'bg-card text-foreground shadow-xs'
                                                : 'text-muted-foreground hover:text-foreground'
                                        }`}
                                    >
                                        {label}
                                    </button>
                                ))}
                            </div>
                        </div>

                        {/* FILTER ACCORDION / BAR */}
                        <details className="group rounded-2xl border border-border bg-card p-4 transition-all">
                            <summary className="flex cursor-pointer items-center justify-between text-xs font-extrabold text-foreground">
                                <span className="flex items-center gap-2">
                                    <Filter
                                        size={15}
                                        className="text-kora dark:text-gold"
                                    />
                                    Filtres avancés du planning
                                    {hasActiveFilters && (
                                        <span className="rounded-full bg-gold/20 px-2 py-0.5 text-[0.6875rem] font-extrabold text-kora dark:text-gold">
                                            Filtres actifs
                                        </span>
                                    )}
                                </span>
                                <span className="text-xs font-normal text-muted-foreground">
                                    {hasActiveFilters ? 'Modifier' : 'Ouvrir'}
                                </span>
                            </summary>

                            <div className="mt-4 grid gap-4 border-t border-border pt-4 sm:grid-cols-2 xl:grid-cols-4">
                                <SelectField
                                    label="Liaison"
                                    value={filters.line}
                                    empty="Toutes les liaisons"
                                    options={refs.lines}
                                    onChange={(v) => navigate({ line: v })}
                                />
                                <SelectField
                                    label="Bus assigné"
                                    value={filters.bus}
                                    empty="Tous les bus"
                                    options={refs.buses}
                                    onChange={(v) => navigate({ bus: v })}
                                />
                                <SelectField
                                    label="Équipage / Personnel"
                                    value={filters.person}
                                    empty="Toutes les personnes"
                                    options={refs.people}
                                    onChange={(v) => navigate({ person: v })}
                                />
                                <SelectField
                                    label="Programme"
                                    value={filters.programme}
                                    empty="Tous les programmes"
                                    options={programmes.map((p) => ({
                                        uuid: p.uuid,
                                        label: p.name,
                                    }))}
                                    onChange={(v) => navigate({ programme: v })}
                                />
                                <SelectField
                                    label="Sens de trajet"
                                    value={filters.direction}
                                    empty="Tous les sens"
                                    options={[
                                        {
                                            uuid: 'outbound',
                                            label: 'Aller uniquement',
                                        },
                                        {
                                            uuid: 'return',
                                            label: 'Retour uniquement',
                                        },
                                    ]}
                                    onChange={(v) => navigate({ direction: v })}
                                />
                                <SelectField
                                    label="État précis"
                                    value={
                                        filters.state?.includes(',')
                                            ? ''
                                            : filters.state
                                    }
                                    empty="Tous les états"
                                    options={Object.entries(states).map(
                                        ([uuid, label]) => ({ uuid, label }),
                                    )}
                                    onChange={(v) => navigate({ state: v })}
                                />
                                <label className="flex cursor-pointer items-center gap-2.5 pt-6 text-xs font-bold text-foreground">
                                    <input
                                        type="checkbox"
                                        className="size-4 rounded accent-gold"
                                        checked={filters.exceptions === '1'}
                                        onChange={(e) =>
                                            navigate({
                                                exceptions: e.target.checked
                                                    ? '1'
                                                    : '',
                                            })
                                        }
                                    />
                                    Exceptions manuelles uniquement
                                </label>
                                <div className="flex items-end">
                                    <Button
                                        variant="ghost"
                                        onClick={() =>
                                            navigate({
                                                line: '',
                                                bus: '',
                                                person: '',
                                                programme: '',
                                                direction: '',
                                                state: '',
                                                exceptions: '',
                                            })
                                        }
                                        className="gap-1.5 text-xs text-muted-foreground hover:text-foreground"
                                    >
                                        <RotateCcw size={14} />
                                        Réinitialiser les filtres
                                    </Button>
                                </div>
                            </div>
                        </details>

                        {/* QUICK STATE CHIPS */}
                        <TooltipProvider delayDuration={300}>
                            <div className="flex flex-wrap items-center gap-2">
                                {[
                                    {
                                        key: '',
                                        label: 'Tout afficher',
                                        count: counts.all,
                                        solid: 'border-blue-700 bg-blue-700 text-white',
                                        hover: 'hover:border-blue-700 hover:bg-blue-700 hover:text-white',
                                        hint: 'Tous les départs de la période, hors ceux retirés du planning.',
                                    },
                                    {
                                        key: 'blocked,unassigned',
                                        label: 'À traiter',
                                        count:
                                            (counts.blocked ?? 0) +
                                            (counts.unassigned ?? 0),
                                        solid: 'border-red-600 bg-red-600 text-white',
                                        hover: 'hover:border-red-600 hover:bg-red-600 hover:text-white',
                                        hint: 'Départs incomplets : bus ou équipage à affecter, ou problème à corriger avant publication.',
                                    },
                                    {
                                        key: 'ready',
                                        label: 'À publier',
                                        count: counts.ready ?? 0,
                                        solid: 'border-amber-500 bg-amber-500 text-white',
                                        hover: 'hover:border-amber-500 hover:bg-amber-500 hover:text-white',
                                        hint: 'Départs complets, prêts à être publiés et mis en vente.',
                                    },
                                    {
                                        key: 'published',
                                        label: 'En circulation',
                                        count: counts.published ?? 0,
                                        solid: 'border-emerald-600 bg-emerald-600 text-white',
                                        hover: 'hover:border-emerald-600 hover:bg-emerald-600 hover:text-white',
                                        hint: 'Départs publiés : visibles au guichet et en vente.',
                                    },
                                    {
                                        key: 'excluded,cancelled',
                                        label: 'Ne circulent pas',
                                        count:
                                            (counts.excluded ?? 0) +
                                            (counts.cancelled ?? 0),
                                        solid: 'border-red-900 bg-red-900 text-white',
                                        hover: 'hover:border-red-900 hover:bg-red-900 hover:text-white',
                                        hint: 'Départs retirés du planning ou annulés après publication : ils ne roulent pas.',
                                    },
                                ].map(
                                    ({
                                        key,
                                        label,
                                        count,
                                        solid,
                                        hover,
                                        hint,
                                    }) => {
                                        const active =
                                            (filters.state ?? '') === key;

                                        return (
                                            <Tooltip key={key}>
                                                <TooltipTrigger asChild>
                                                    <button
                                                        aria-pressed={active}
                                                        onClick={() =>
                                                            navigate({
                                                                state: key,
                                                            })
                                                        }
                                                        className={cn(
                                                            'inline-flex cursor-pointer items-center gap-2 rounded-xl border px-3.5 py-2 text-xs font-extrabold transition-all',
                                                            active
                                                                ? solid
                                                                : cn(
                                                                      'border-border bg-card text-muted-foreground',
                                                                      hover,
                                                                  ),
                                                        )}
                                                    >
                                                        <span
                                                            className={cn(
                                                                'size-2 rounded-full',
                                                                active
                                                                    ? 'bg-white'
                                                                    : 'bg-muted-foreground/40',
                                                            )}
                                                            aria-hidden
                                                        />
                                                        {label}{' '}
                                                        <span className="font-mono tabular-nums opacity-80">
                                                            ({count})
                                                        </span>
                                                    </button>
                                                </TooltipTrigger>
                                                <TooltipContent>
                                                    {hint}
                                                </TooltipContent>
                                            </Tooltip>
                                        );
                                    },
                                )}
                            </div>
                        </TooltipProvider>

                        {/* PLANNING SURFACE */}
                        <Surface>
                            <div
                                data-onboarding="prog-calendar"
                                aria-busy={loading}
                                className={
                                    loading
                                        ? 'pointer-events-none opacity-60'
                                        : ''
                                }
                            >
                                {loading && (
                                    <p
                                        role="status"
                                        className="mb-3 text-xs font-semibold text-muted-foreground"
                                    >
                                        Mise à jour du planning…
                                    </p>
                                )}
                                <PlanningCalendar
                                    items={items}
                                    oneOff={{
                                        entries: oneOffDepartures.map((entry) =>
                                            fromSaved(entry, catalog),
                                        ),
                                        people: refs.people,
                                        buses: refs.buses,
                                        now,
                                        highlighted,
                                        onOpen: (entry, tariffOnly) =>
                                            setEditor({ entry, tariffOnly }),
                                    }}
                                    refs={refs}
                                    from={from}
                                    until={until}
                                    view={filters.view}
                                    selected={selected}
                                    onSelect={(uuid) =>
                                        setSelected(
                                            selected.includes(uuid)
                                                ? selected.filter(
                                                      (v) => v !== uuid,
                                                  )
                                                : [...selected, uuid],
                                        )
                                    }
                                    onOpen={open}
                                    onDay={(date) =>
                                        navigate({ date, view: 'list' })
                                    }
                                />
                            </div>
                        </Surface>
                    </>
                )}

                {runs.some((r) => ['queued', 'running'].includes(r.status)) && (
                    <div
                        role="status"
                        className="rounded-xl border border-digital/30 bg-digital/10 p-4 text-xs font-semibold text-digital"
                    >
                        Traitement en arrière-plan en cours :{' '}
                        {runs
                            .filter((r) =>
                                ['queued', 'running'].includes(r.status),
                            )
                            .map((r) => `${r.processed} départs`)
                            .join(' · ')}
                    </div>
                )}

                {/* TEMPLATES TAB */}
                {tab === 'templates' && (
                    <div className="grid gap-5">
                        <div className="flex flex-wrap items-center justify-between gap-4">
                            <div className="w-full sm:max-w-md">
                                <SearchInput
                                    value={search}
                                    onChange={setSearch}
                                    placeholder="Rechercher un modèle de départs…"
                                />
                            </div>
                            <PrimaryButton asChild className="gap-2 shadow-xs">
                                <Link href={templateRoutes.create()}>
                                    <Plus size={15} />
                                    Nouveau modèle
                                </Link>
                            </PrimaryButton>
                        </div>

                        <Surface>
                            {matchingTemplates.length ? (
                                <div className="grid gap-4">
                                    {matchingTemplates.map((t) => {
                                        const slots =
                                            t.versions[0]?.slots ??
                                            t.draft?.slots ??
                                            [];

                                        return (
                                            <article
                                                key={t.uuid}
                                                className="flex flex-wrap items-center justify-between gap-5 rounded-2xl border border-border bg-card p-5 transition-all hover:border-gold/60"
                                            >
                                                <div className="flex items-start gap-4">
                                                    <span className="grid size-11 shrink-0 place-items-center rounded-xl bg-gold/15 text-kora dark:text-gold">
                                                        <Layers
                                                            size={20}
                                                            strokeWidth={2}
                                                        />
                                                    </span>
                                                    <div>
                                                        <div className="flex items-center gap-2">
                                                            <h2 className="text-sm font-extrabold text-foreground">
                                                                {t.name}
                                                            </h2>
                                                            <span
                                                                className={`rounded-md px-2 py-0.5 text-[0.6875rem] font-bold ${
                                                                    t.status ===
                                                                    'available'
                                                                        ? 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300'
                                                                        : t.status ===
                                                                            'draft'
                                                                          ? 'bg-gold/20 text-kora dark:text-gold'
                                                                          : 'bg-muted text-muted-foreground'
                                                                }`}
                                                            >
                                                                {t.status ===
                                                                'available'
                                                                    ? `Version ${t.versions[0]?.number}`
                                                                    : t.status ===
                                                                        'draft'
                                                                      ? 'Brouillon'
                                                                      : 'Archivé'}
                                                            </span>
                                                        </div>

                                                        <p className="mt-1 text-xs text-muted-foreground">
                                                            {slots.length}{' '}
                                                            créneau(x)
                                                            d'horaires ·{' '}
                                                            {t.programmeCount}{' '}
                                                            programme(s)
                                                            généré(s)
                                                        </p>

                                                        <p className="mt-2 text-xs font-semibold text-foreground">
                                                            {[
                                                                ...new Set(
                                                                    slots.map(
                                                                        (s) =>
                                                                            refs.lines.find(
                                                                                (
                                                                                    l,
                                                                                ) =>
                                                                                    l.uuid ===
                                                                                    s.line_uuid,
                                                                            )
                                                                                ?.label,
                                                                    ),
                                                                ),
                                                            ]
                                                                .filter(Boolean)
                                                                .join('  ·  ')}
                                                        </p>
                                                    </div>
                                                </div>

                                                <div className="flex flex-wrap items-center gap-2">
                                                    <Button
                                                        variant="outline"
                                                        asChild
                                                        size="sm"
                                                    >
                                                        <Link
                                                            href={templateRoutes.edit(
                                                                t.uuid,
                                                            )}
                                                        >
                                                            Modifier
                                                        </Link>
                                                    </Button>
                                                    <Button
                                                        variant="ghost"
                                                        asChild
                                                        size="sm"
                                                    >
                                                        <Link
                                                            href={templateRoutes.create(
                                                                {
                                                                    query: {
                                                                        source: t.uuid,
                                                                    },
                                                                },
                                                            )}
                                                        >
                                                            Dupliquer
                                                        </Link>
                                                    </Button>
                                                    {t.status ===
                                                        'available' && (
                                                        <PrimaryButton
                                                            asChild
                                                            size="sm"
                                                            className="gap-1.5"
                                                        >
                                                            <Link
                                                                href={programmeRoutes.create(
                                                                    {
                                                                        query: {
                                                                            template:
                                                                                t.uuid,
                                                                        },
                                                                    },
                                                                )}
                                                            >
                                                                <Sparkles
                                                                    size={14}
                                                                />
                                                                Préparer une
                                                                période
                                                            </Link>
                                                        </PrimaryButton>
                                                    )}
                                                    {t.status !==
                                                        'archived' && (
                                                        <Button
                                                            variant="ghost"
                                                            size="sm"
                                                            onClick={() =>
                                                                setArchive(t)
                                                            }
                                                            className="text-muted-foreground hover:text-destructive"
                                                        >
                                                            Archiver
                                                        </Button>
                                                    )}
                                                </div>
                                            </article>
                                        );
                                    })}
                                </div>
                            ) : (
                                <Empty title="Aucun modèle de départs">
                                    Créez votre première semaine type
                                    réutilisable pour automatiser la création de
                                    vos départs.
                                    <div className="pt-3">
                                        <PrimaryButton asChild>
                                            <Link
                                                href={templateRoutes.create()}
                                            >
                                                <Plus size={15} />
                                                Créer un modèle
                                            </Link>
                                        </PrimaryButton>
                                    </div>
                                </Empty>
                            )}
                        </Surface>
                    </div>
                )}

                {/* PROGRAMMES TAB */}
                {tab === 'programmes' && (
                    <div className="grid gap-5">
                        <div className="flex justify-end">
                            <PrimaryButton asChild className="gap-2 shadow-xs">
                                <Link href={programmeRoutes.create()}>
                                    <Plus size={15} />
                                    Nouveau programme de période
                                </Link>
                            </PrimaryButton>
                        </div>

                        <Surface>
                            {programmes.length ? (
                                <div className="grid gap-3">
                                    {programmes.map((p) => (
                                        <button
                                            key={p.uuid}
                                            onClick={() => setProgramme(p)}
                                            className="flex flex-wrap items-center justify-between gap-4 rounded-2xl border border-border bg-card p-5 text-left transition-all hover:border-gold/60 hover:bg-muted/30"
                                        >
                                            <div>
                                                <h2 className="text-sm font-extrabold text-foreground">
                                                    {p.name}
                                                </h2>
                                                <p className="mt-1 text-xs text-muted-foreground">
                                                    Modèle :{' '}
                                                    <strong className="text-foreground">
                                                        {p.templateName}
                                                    </strong>{' '}
                                                    · Version {p.version}
                                                </p>
                                                <p className="mt-2 text-xs font-semibold text-kora dark:text-gold">
                                                    Du {dateLabel(p.startsOn)}{' '}
                                                    au {dateLabel(p.endsOn)}
                                                </p>
                                            </div>

                                            <div className="text-right">
                                                <span
                                                    className={`rounded-md px-2 py-0.5 text-xs font-extrabold ${
                                                        p.automatic
                                                            ? 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300'
                                                            : 'bg-muted text-muted-foreground'
                                                    }`}
                                                >
                                                    {p.automatic
                                                        ? `Auto · ${p.horizonDays} jours`
                                                        : 'Génération manuelle'}
                                                </span>
                                                <p className="mt-2 text-xs text-muted-foreground">
                                                    {p.prepared} en préparation
                                                    ·{' '}
                                                    <strong className="text-emerald-600">
                                                        {p.published} publiés
                                                    </strong>
                                                </p>
                                            </div>
                                        </button>
                                    ))}
                                </div>
                            ) : (
                                <Empty title="Aucun programme de période">
                                    Appliquez un modèle sur un mois ou une
                                    période de votre choix pour alimenter le
                                    planning.
                                    <div className="pt-3">
                                        <PrimaryButton asChild>
                                            <Link
                                                href={programmeRoutes.create()}
                                            >
                                                <Plus size={15} />
                                                Préparer une période
                                            </Link>
                                        </PrimaryButton>
                                    </div>
                                </Empty>
                            )}
                        </Surface>
                    </div>
                )}

                {/* STICKY BULK ACTION BAR */}
                {selected.length > 0 && (
                    <div
                        data-onboarding="prog-bulk"
                        className="sticky bottom-4 z-20 flex flex-wrap items-center justify-between gap-3 rounded-2xl bg-kora p-4 text-white shadow-xl ring-1 ring-white/10"
                    >
                        <div className="flex items-center gap-2">
                            <span className="grid size-6 place-items-center rounded-full bg-gold text-xs font-black text-kora">
                                {selected.length}
                            </span>
                            <span className="text-xs font-extrabold">
                                départ(s) sélectionné(s)
                            </span>
                        </div>
                        <div className="flex flex-wrap gap-2">
                            <Button
                                variant="outline"
                                onClick={() => setAction('assign')}
                                className="border-white/20 bg-white/10 text-white hover:bg-white/20 hover:text-white"
                            >
                                Affecter un bus
                            </Button>
                            <Button
                                variant="default"
                                onClick={() => setAction('publish')}
                            >
                                Publier pour la vente
                            </Button>
                            <Button
                                variant="outline"
                                disabled={!canCancel}
                                onClick={() => setAction('exclude')}
                                className="border-white/20 bg-white/10 text-white hover:bg-white/20 hover:text-white"
                            >
                                Exclure
                            </Button>
                            <Button
                                variant="ghost"
                                onClick={() => setSelected([])}
                                className="text-white/70 hover:bg-white/10 hover:text-white"
                            >
                                Désélectionner
                            </Button>
                        </div>
                    </div>
                )}
            </div>

            {detail && (
                <ItemPanel
                    key={detail.uuid + detail.revision}
                    item={detail}
                    canCancel={canCancel}
                    refs={refs}
                    onClose={() => setDetail(null)}
                />
            )}

            {programme && (
                <ProgrammePanel
                    key={programme.uuid}
                    programme={
                        programmes.find((p) => p.uuid === programme.uuid) ??
                        programme
                    }
                    runs={runs}
                    onClose={() => setProgramme(null)}
                />
            )}

            <Confirm
                open={publication !== null}
                title="Publier les départs prêts"
                busy={api.busy}
                onClose={() => setPublication(null)}
                action={
                    <Button
                        type="button"
                        variant="outline"
                        disabled={!confirmedItems.length || api.busy || loading}
                        onClick={publishVisible}
                        className="cursor-pointer bg-kora text-white hover:bg-kora/90 hover:text-white dark:bg-kora dark:hover:bg-kora/80"
                    >
                        {api.busy ? 'Publication en cours…' : publicationLabel}
                    </Button>
                }
            >
                <p className="text-sm leading-relaxed text-muted-foreground">
                    {from === until
                        ? `Planning du ${dateLabel(from)}.`
                        : `Planning du ${dateLabel(from)} au ${dateLabel(until)}.`}{' '}
                    Les départs prêts dans cette vue seront ouverts à la
                    réservation selon leurs conditions de vente.
                </p>
                <p className="text-xs text-muted-foreground">
                    Pour publier un aller-retour lié, affichez les deux trajets
                    de la rotation.
                </p>
                <div aria-live="polite" className="text-sm">
                    <p className="font-semibold text-foreground">
                        {confirmedItems.length}{' '}
                        {confirmedItems.length === 1
                            ? 'départ prêt à publier'
                            : 'départs prêts à publier'}
                    </p>
                    {publication &&
                        confirmedItems.length < publication.length && (
                            <p className="mt-1 text-muted-foreground">
                                Le planning a changé. Les départs modifiés ont
                                été retirés de cette confirmation.
                            </p>
                        )}
                </div>
                <Errors errors={publication ? api.errors : {}} />
            </Confirm>

            <Confirm
                open={action !== null}
                title={
                    action === 'publish'
                        ? 'Publication des départs sélectionnés'
                        : action === 'assign'
                          ? 'Affectation d’un bus à la sélection'
                          : 'Exclusion de dates'
                }
                busy={api.busy}
                onClose={() => setAction(null)}
                action={
                    <PrimaryButton
                        disabled={
                            api.busy ||
                            (action === 'publish' && ready === 0) ||
                            (action === 'assign' && !bus)
                        }
                        onClick={act}
                    >
                        {api.busy
                            ? 'Traitement en cours…'
                            : action === 'publish'
                              ? `Publier les ${ready} départ(s) prêt(s)`
                              : 'Confirmer'}
                    </PrimaryButton>
                }
            >
                <p className="text-xs leading-relaxed text-muted-foreground">
                    {selection.length} départs sélectionnés.{' '}
                    {action === 'publish'
                        ? 'Les départs sans blocage seront immédiatement ouverts à la réservation.'
                        : 'Confirmez l’opération pour mettre à jour les départs.'}
                </p>

                {action === 'assign' && (
                    <div className="pt-2">
                        <SelectField
                            label="Bus à affecter"
                            value={bus}
                            options={refs.buses
                                .filter((b) => b.status === 'active')
                                .map((b) => ({
                                    ...b,
                                    label: `${b.label} · ${b.capacity} places`,
                                }))}
                            onChange={setBus}
                        />
                    </div>
                )}

                <div className="max-h-60 space-y-1.5 overflow-y-auto pt-2">
                    {selection.map((i) => (
                        <div
                            key={i.uuid}
                            className="flex items-center justify-between border-b border-border/50 py-2 text-xs"
                        >
                            <span>
                                {dateLabel(i.date)} à{' '}
                                <strong>{i.snapshot.time}</strong>
                            </span>
                            <StateBadge state={i.state} />
                        </div>
                    ))}
                </div>
            </Confirm>

            <Confirm
                open={archive !== null}
                title="Archiver ce modèle de départs ?"
                onClose={() => setArchive(null)}
                action={
                    <Button
                        variant="destructive"
                        onClick={() => {
                            if (archive) {
                                router.patch(
                                    templateRoutes.archive.url(archive.uuid),
                                    { operation: 'archive' },
                                    { onSuccess: () => setArchive(null) },
                                );
                            }
                        }}
                    >
                        Archiver le modèle
                    </Button>
                }
            >
                <p className="text-xs leading-relaxed text-muted-foreground">
                    Les programmes existants continueront de fonctionner. Ce
                    modèle ne sera plus proposé pour de nouvelles périodes de
                    planification.
                </p>
            </Confirm>

            <Confirm
                open={cancelPeriodOpen}
                title="Annuler la programmation de la période"
                busy={loading}
                onClose={() => {
                    setCancelPeriodOpen(false);
                    setCancelPassword('');
                }}
                action={
                    <Button
                        variant="destructive"
                        disabled={loading || !cancelPassword.trim()}
                        onClick={cancelPeriod}
                        className="cursor-pointer gap-2 bg-destructive text-destructive-foreground hover:bg-destructive/90"
                    >
                        {loading && <Loader2 className="size-4 animate-spin" />}
                        {loading
                            ? 'Annulation en cours…'
                            : 'Confirmer l’annulation'}
                    </Button>
                }
            >
                <div className="grid gap-3 text-sm text-foreground">
                    <p>
                        Vous vous apprêtez à annuler toute la programmation pour
                        la période du <strong>{dateLabel(from)}</strong> au{' '}
                        <strong>{dateLabel(until)}</strong>.
                    </p>
                    {hasActiveFilters && (
                        <p className="rounded-xl border border-gold/40 bg-gold/10 p-3 text-xs text-foreground">
                            <strong>Filtres actifs :</strong> Seuls les départs
                            correspondant à vos filtres de recherche actuels
                            seront ciblés.
                        </p>
                    )}
                    <div className="rounded-xl border border-border bg-muted/40 p-4 text-xs leading-relaxed text-muted-foreground">
                        <strong className="block font-bold text-foreground">
                            Règles d’intégrité et protection des voyageurs :
                        </strong>
                        <ul className="mt-1.5 list-disc space-y-1 pl-4">
                            <li>
                                Les départs en préparation (brouillons) seront
                                exclus.
                            </li>
                            <li>
                                Les départs publiés sans réservations seront
                                annulés.
                            </li>
                            <li>
                                Les départs ayant déjà des passagers (billets
                                vendus ou paiements confirmés) sont{' '}
                                <strong className="text-foreground">
                                    protégés
                                </strong>{' '}
                                et ne seront pas annulés pour garantir le
                                service aux voyageurs.
                            </li>
                        </ul>
                    </div>
                    <div className="grid gap-1.5">
                        <label
                            htmlFor="cancel-period-password"
                            className="flex items-center gap-1.5 text-xs font-bold text-foreground"
                        >
                            <Lock size={13} className="text-muted-foreground" />
                            Confirmez avec votre mot de passe
                            <span className="text-destructive">*</span>
                        </label>
                        <Input
                            id="cancel-period-password"
                            type="password"
                            required
                            autoComplete="current-password"
                            value={cancelPassword}
                            disabled={loading}
                            onChange={(e) => setCancelPassword(e.target.value)}
                            placeholder="Votre mot de passe utilisateur…"
                        />
                        {typeof api.errors.password === 'string' && (
                            <p className="text-xs font-semibold text-destructive">
                                {api.errors.password}
                            </p>
                        )}
                    </div>
                </div>
            </Confirm>

            <OnboardingTour
                steps={ONBOARDING_STEPS}
                isActive={onboarding.isActive}
                onComplete={onboarding.complete}
                onDismiss={onboarding.dismiss}
            />
        </>
    );
}
