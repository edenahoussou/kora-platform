import {
    AlertTriangle,
    ArrowLeftRight,
    Archive,
    Calculator,
    CheckCircle2,
    CopyPlus,
    FileText,
    Globe2,
    History,
    Info,
    Loader2,
    Package,
    PencilLine,
    Percent,
    Plus,
    Save,
    Scale,
    ShieldAlert,
    Trash2,
    X,
} from 'lucide-react';
import { useCallback, useEffect, useMemo, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import { toast } from 'sonner';
import { ParcelButton } from '@/components/parcels/parcel-button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { cn } from '@/lib/utils';

type RuleKind =
    | 'weight_tier'
    | 'zone_multiplier'
    | 'value_surcharge'
    | 'customs_provision'
    | 'out_of_gauge';

type TariffRule = {
    scope: string | null;
    item_code?: string | null;
    from_grams: number | null;
    to_grams: number | null;
    from_value_fcfa: number | null;
    to_value_fcfa: number | null;
    amount_fcfa: number | null;
    basis_points: number | null;
    minimum_basis_points: number | null;
    maximum_basis_points: number | null;
    multiplier: number | null;
    notes: string | null;
};

type Category = { uuid: string; code: string; label: string; active: boolean };
type CatalogueItem = {
    code: string;
    label: string;
    family: string;
    handling_label: string | null;
    requires_registration_number: boolean;
    requires_fuel_drained: boolean;
    active: boolean;
};
type Version = {
    uuid: string;
    version_number: number;
    status: 'draft' | 'published';
    high_value_threshold_fcfa: number;
    return_amount_fcfa: number | null;
    effective_at: string | null;
    published_at: string | null;
};
type Policy = {
    selected_version: Version;
    versions: Version[];
    rules: Record<RuleKind, TariffRule[]>;
    ready: boolean;
    pending: string[];
    catalogue: {
        zones: string[];
        categories: Category[];
        out_of_gauge_items: CatalogueItem[];
    };
};
type Draft = {
    threshold: number;
    returnAmount: number | null;
    rules: Record<RuleKind, TariffRule[]>;
};
type Result = {
    status: 'incomplete' | 'complete' | 'approval_required';
    missing?: string[];
    components?: {
        transport: number;
        value_surcharge: number;
        customs_provision: number;
    };
    total?: number;
    out_of_gauge_items?: {
        code: string;
        quantity: number;
        unit_price_fcfa: number;
        total_fcfa: number;
    }[];
    rates?: {
        zone_multiplier: number;
        value_reference_basis_points: number;
        value_applied_basis_points: number;
        customs_basis_points: number | null;
    };
    approval_reasons?: string[];
    exceeds_configured_maximum?: boolean;
};

const RULE_KINDS: RuleKind[] = [
    'weight_tier',
    'zone_multiplier',
    'value_surcharge',
    'customs_provision',
    'out_of_gauge',
];
const EMPTY_RULES: Record<RuleKind, TariffRule[]> = {
    weight_tier: [],
    zone_multiplier: [],
    value_surcharge: [],
    customs_provision: [],
    out_of_gauge: [],
};
const TABS = [
    { id: 'weight_tier', label: 'Poids', icon: Scale },
    { id: 'zone_multiplier', label: 'Zones', icon: Globe2 },
    { id: 'out_of_gauge', label: 'Catalogue hors gabarit', icon: Package },
    { id: 'value_surcharge', label: 'Valeur', icon: Percent },
    { id: 'customs_provision', label: 'Douane', icon: FileText },
] as const;

const CATALOGUE_ZONES = [
    { code: 'national', label: 'National' },
    { code: 'A', label: 'Zone A' },
    { code: 'B', label: 'Zone B' },
    { code: 'C', label: 'Zone C' },
];

const ZONE_META: Record<string, { label: string; pairs: string }> = {
    A: { label: 'Zone A : Proximité', pairs: 'Bénin ↔ Togo, Togo ↔ Ghana' },
    B: { label: 'Zone B : Médiane', pairs: 'Bénin ↔ Ghana' },
    C: {
        label: 'Zone C : Longue distance',
        pairs: "Bénin, Togo ou Ghana ↔ Côte d'Ivoire",
    },
};

function xsrfToken(): string {
    const match = document.cookie.match(/XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

function emptyRule(kind: RuleKind, scope: string | null = null): TariffRule {
    return {
        scope,
        from_grams: kind === 'weight_tier' ? 1 : null,
        to_grams: null,
        from_value_fcfa: kind === 'value_surcharge' ? 0 : null,
        to_value_fcfa: null,
        amount_fcfa: null,
        basis_points: null,
        minimum_basis_points: null,
        maximum_basis_points: null,
        multiplier: null,
        notes: null,
    };
}

function toDraft(policy: Policy): Draft {
    const rules = { ...EMPTY_RULES, ...policy.rules };

    for (const zone of ['A', 'B', 'C']) {
        if (!rules.zone_multiplier.some((rule) => rule.scope === zone)) {
            rules.zone_multiplier.push(emptyRule('zone_multiplier', zone));
        }
    }

    for (const category of policy.catalogue.categories) {
        if (
            !rules.customs_provision.some(
                (rule) => rule.scope === category.code,
            )
        ) {
            rules.customs_provision.push(
                emptyRule('customs_provision', category.code),
            );
        }
    }

    return {
        threshold: policy.selected_version.high_value_threshold_fcfa,
        returnAmount: policy.selected_version.return_amount_fcfa,
        rules,
    };
}

function basisPoints(rate: number | null): number | null {
    return rate === null ? null : Math.round(rate * 100);
}

function displayRate(value: number | null): string {
    return value === null ? '' : String(value / 100);
}

function parseNumber(raw: string): number | null {
    const cleaned = raw.trim().replace(',', '.');

    return cleaned === '' || Number.isNaN(Number(cleaned))
        ? null
        : Number(cleaned);
}

function roundHalfUp(value: number): number {
    return Math.floor(value + 0.5);
}

function formatMoney(value: number): string {
    return new Intl.NumberFormat('fr-FR').format(value);
}

function formatFcfa(value: number | null | undefined): string {
    if (value === null || value === undefined || Number.isNaN(value)) {
        return 'Non renseigné';
    }

    return `${formatMoney(Math.round(value))} FCFA`;
}

function formatRateLabel(basis: number | null | undefined): string {
    if (basis === null || basis === undefined) {
        return 'Non renseigné';
    }

    return `${(basis / 100).toFixed(1).replace('.', ',')} %`;
}

function formatMultiplier(value: number | null | undefined): string {
    if (value === null || value === undefined) {
        return 'Non renseigné';
    }

    return `×${value.toFixed(2).replace('.', ',')}`;
}

function formatKg(grams: number | null): string {
    if (grams === null) {
        return '';
    }

    return String(grams / 1000);
}

function formatValueBand(rule: TariffRule, index: number): string {
    if (rule.from_value_fcfa === null && rule.to_value_fcfa === null) {
        return `Tranche ${index + 1}`;
    }

    if (rule.from_value_fcfa === null) {
        return `jusqu’à ${formatMoney(rule.to_value_fcfa ?? 0)} FCFA`;
    }

    if (rule.to_value_fcfa === null) {
        return `à partir de ${formatMoney(rule.from_value_fcfa)} FCFA`;
    }

    return `${formatMoney(rule.from_value_fcfa)} à ${formatMoney(rule.to_value_fcfa)} FCFA`;
}

function displayFromKg(fromGrams: number | null): string {
    if (fromGrams === null) {
        return '';
    }

    return fromGrams === 1 ? '0' : String((fromGrams - 1) / 1000);
}

function commitFromKg(raw: string): number | null {
    const kg = parseNumber(raw);

    return kg === null ? null : Math.round(kg * 1000) + 1;
}

function commitToKg(raw: string): number | null {
    const kg = parseNumber(raw);

    return kg === null ? null : Math.round(kg * 1000);
}

function isScheduledVersion(version: Version, now: number): boolean {
    return (
        version.status === 'published' &&
        version.effective_at !== null &&
        new Date(version.effective_at).getTime() > now
    );
}

function statusLabel(
    version: Version,
    now: number,
    activeVersionUuid: string | null,
): string {
    if (version.status === 'draft') {
        return 'Brouillon';
    }

    if (isScheduledVersion(version, now)) {
        return 'Programmée';
    }

    if (activeVersionUuid !== null && version.uuid !== activeVersionUuid) {
        return 'Remplacée';
    }

    return 'En vigueur';
}

function formatDate(iso: string | null): string {
    if (iso === null) {
        return 'Non renseigné';
    }

    return new Intl.DateTimeFormat('fr-FR', {
        day: 'numeric',
        month: 'long',
        year: 'numeric',
    }).format(new Date(iso));
}

async function send<T>(
    url: string,
    method: 'GET' | 'POST' | 'PUT' | 'DELETE',
    payload?: unknown,
): Promise<T> {
    const response = await fetch(url, {
        method,
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            ...(method === 'GET'
                ? {}
                : {
                      'Content-Type': 'application/json',
                      'X-XSRF-TOKEN': xsrfToken(),
                  }),
        },
        ...(payload === undefined ? {} : { body: JSON.stringify(payload) }),
    });
    const body = (await response.json().catch(() => null)) as
        (T & { message?: string; errors?: Record<string, string[]> }) | null;

    if (!response.ok) {
        const firstError = body?.errors
            ? Object.values(body.errors).flat()[0]
            : undefined;

        throw new Error(
            firstError ?? body?.message ?? 'La demande n’a pas abouti.',
        );
    }

    return body as T;
}

export function ParcelTariffPolicyPanel({ canManage }: { canManage: boolean }) {
    const [policy, setPolicy] = useState<Policy | null>(null);
    const [draft, setDraft] = useState<Draft | null>(null);
    const [activeTab, setActiveTab] =
        useState<(typeof TABS)[number]['id']>('weight_tier');
    const [mobilePane, setMobilePane] = useState<'editor' | 'simulator'>(
        'editor',
    );
    const [historyOpen, setHistoryOpen] = useState(false);
    const [deleteDraftOpen, setDeleteDraftOpen] = useState(false);
    const [creatingDraft, setCreatingDraft] = useState(false);
    const [deletingDraft, setDeletingDraft] = useState(false);
    const [deleteDraftError, setDeleteDraftError] = useState<string | null>(
        null,
    );
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [publishing, setPublishing] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [formError, setFormError] = useState<string | null>(null);
    const [savedAt, setSavedAt] = useState<string | null>(null);
    const [categoryForm, setCategoryForm] = useState({
        code: '',
        label: '',
        rate: '',
    });
    const [catalogueSaving, setCatalogueSaving] = useState(false);
    const [itemToArchive, setItemToArchive] = useState<CatalogueItem | null>(
        null,
    );
    const [categorySaving, setCategorySaving] = useState(false);
    const [effectiveAt, setEffectiveAt] = useState('');
    const [simulationFailed, setSimulationFailed] = useState(false);
    const [simulation, setSimulation] = useState({
        outOfGauge: false,
        items: [] as { code: string; quantity: number }[],
        weight: '10',
        zone: 'C',
        declaredValue: '200000',
        category: '',
        rate: '',
    });
    const [activeScenario, setActiveScenario] = useState('reference');
    const [result, setResult] = useState<Result | null>(null);
    const [comparisonUuid, setComparisonUuid] = useState('');
    const [comparisonResult, setComparisonResult] = useState<Result | null>(
        null,
    );
    const [now, setNow] = useState(0);

    useEffect(() => {
        if (!historyOpen) {
            return;
        }

        const onKeyDown = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                setHistoryOpen(false);
            }
        };

        window.addEventListener('keydown', onKeyDown);

        return () => window.removeEventListener('keydown', onKeyDown);
    }, [historyOpen]);

    const load = useCallback(async (versionUuid?: string) => {
        setLoading(true);
        setError(null);

        try {
            const query = versionUuid
                ? `?version_uuid=${encodeURIComponent(versionUuid)}`
                : '';
            const body = await send<{ data: { values: Policy } }>(
                `/parcels/data/tariff-policy${query}`,
                'GET',
            );
            setPolicy(body.data.values);
            setDraft(toDraft(body.data.values));
            setNow(Date.now());
            setSimulation((current) => ({
                ...current,
                category: body.data.values.catalogue.categories.some(
                    (category) => category.code === current.category,
                )
                    ? current.category
                    : body.data.values.catalogue.categories[0]?.code || '',
            }));
            setComparisonUuid((current) => {
                const candidates = body.data.values.versions.filter(
                    (version) =>
                        version.status === 'published' &&
                        version.uuid !== body.data.values.selected_version.uuid,
                );

                return candidates.some((version) => version.uuid === current)
                    ? current
                    : candidates[0]?.uuid || '';
            });
        } catch (loadError) {
            setError(
                loadError instanceof Error
                    ? loadError.message
                    : 'La grille tarifaire n’a pas pu être chargée.',
            );
        } finally {
            setLoading(false);
        }
    }, []);

    useEffect(() => {
        // The initial fetch owns loading state while also supporting later version changes.
        // eslint-disable-next-line react-hooks/set-state-in-effect
        void load();
    }, [load]);

    const isDraft = policy?.selected_version.status === 'draft';
    const editingDisabled = !canManage || !isDraft;
    const isDirty = useMemo(
        () =>
            policy !== null &&
            draft !== null &&
            JSON.stringify(draft) !== JSON.stringify(toDraft(policy)),
        [draft, policy],
    );
    const categories = policy?.catalogue.categories ?? [];
    const catalogueItems = policy?.catalogue.out_of_gauge_items ?? [];

    const updateRule = (
        kind: RuleKind,
        index: number,
        patch: Partial<TariffRule>,
    ) => {
        setDraft((current) => {
            if (current === null) {
                return current;
            }

            return {
                ...current,
                rules: {
                    ...current.rules,
                    [kind]: current.rules[kind].map((rule, cursor) =>
                        cursor === index ? { ...rule, ...patch } : rule,
                    ),
                },
            };
        });
    };

    const addRule = (kind: RuleKind) => {
        setDraft((current) =>
            current === null
                ? current
                : {
                      ...current,
                      rules: {
                          ...current.rules,
                          [kind]: [...current.rules[kind], emptyRule(kind)],
                      },
                  },
        );
    };

    const removeRule = (kind: RuleKind, index: number) => {
        setDraft((current) =>
            current === null
                ? current
                : {
                      ...current,
                      rules: {
                          ...current.rules,
                          [kind]: current.rules[kind].filter(
                              (_, cursor) => cursor !== index,
                          ),
                      },
                  },
        );
    };

    const rulesPayload = useMemo(() => {
        if (draft === null) {
            return [];
        }

        return RULE_KINDS.flatMap((kind) =>
            draft.rules[kind]
                .filter((rule) =>
                    Object.entries(rule).some(
                        ([key, value]) =>
                            key !== 'notes' && value !== null && value !== '',
                    ),
                )
                .map((rule) => ({ kind, ...rule })),
        );
    }, [draft]);

    const save = async () => {
        if (draft === null || policy === null || !isDraft) {
            return;
        }

        setSaving(true);
        setFormError(null);

        try {
            const body = await send<{ data: { values: Policy } }>(
                '/parcels/data/tariff-policy',
                'PUT',
                {
                    version_uuid: policy.selected_version.uuid,
                    high_value_threshold_fcfa: draft.threshold,
                    return_amount_fcfa: draft.returnAmount,
                    rules: rulesPayload,
                },
            );
            setPolicy(body.data.values);
            setDraft(toDraft(body.data.values));
            setSavedAt(
                new Date().toLocaleTimeString('fr-FR', {
                    hour: '2-digit',
                    minute: '2-digit',
                }),
            );
            toast.success('Brouillon enregistré.');
        } catch (saveError) {
            setFormError(
                saveError instanceof Error
                    ? saveError.message
                    : 'Le brouillon n’a pas été enregistré.',
            );
        } finally {
            setSaving(false);
        }
    };

    const createDraft = async (blank: boolean) => {
        if (policy === null || creatingDraft || isDirty) {
            return;
        }

        setCreatingDraft(true);

        try {
            const body = await send<{ data: { values: Policy } }>(
                '/parcels/data/tariff-policy/versions',
                'POST',
                blank
                    ? { blank: true }
                    : { source_uuid: policy.selected_version.uuid },
            );
            setPolicy(body.data.values);
            setDraft(toDraft(body.data.values));
            setSavedAt(null);
            toast.success('Nouveau brouillon créé.');
        } catch (createError) {
            toast.error(
                createError instanceof Error
                    ? createError.message
                    : 'Le brouillon n’a pas été créé.',
            );
        } finally {
            setCreatingDraft(false);
        }
    };

    const deleteDraft = async () => {
        if (policy === null || policy.selected_version.status !== 'draft') {
            return;
        }

        setDeletingDraft(true);
        setDeleteDraftError(null);

        try {
            await send(
                `/parcels/data/tariff-policy/versions/${encodeURIComponent(policy.selected_version.uuid)}`,
                'DELETE',
            );
            setDeleteDraftOpen(false);
            setSavedAt(null);
            await load();
            toast.success(
                `Le brouillon Version ${policy.selected_version.version_number} a été supprimé.`,
            );
        } catch (deleteError) {
            setDeleteDraftError(
                deleteError instanceof Error
                    ? deleteError.message
                    : 'Le brouillon n’a pas pu être supprimé.',
            );
        } finally {
            setDeletingDraft(false);
        }
    };

    const publish = async () => {
        if (policy === null || !policy.ready) {
            return;
        }

        setPublishing(true);
        setFormError(null);

        try {
            const body = await send<{ data: { values: Policy } }>(
                '/parcels/data/tariff-policy/publish',
                'POST',
                {
                    version_uuid: policy.selected_version.uuid,
                    ...(effectiveAt
                        ? { effective_at: new Date(effectiveAt).toISOString() }
                        : {}),
                },
            );
            setPolicy(body.data.values);
            setDraft(toDraft(body.data.values));
            setEffectiveAt('');
            toast.success('Grille publiée.');
        } catch (publishError) {
            setFormError(
                publishError instanceof Error
                    ? publishError.message
                    : 'La grille n’a pas pu être publiée.',
            );
        } finally {
            setPublishing(false);
        }
    };

    const setCataloguePrice = (code: string, zone: string, amount: string) => {
        if (draft === null) {
            return;
        }

        const index = draft.rules.out_of_gauge.findIndex(
            (rule) => rule.item_code === code && rule.scope === zone,
        );

        const price = amount === '' ? null : Number(amount);

        if (
            price !== null &&
            (!Number.isInteger(price) || price < 0 || price > 1_000_000_000)
        ) {
            toast.error(
                'Saisissez un montant entier de 0 à 1 000 000 000 FCFA.',
            );

            return;
        }

        if (price === null) {
            if (index >= 0) {
                removeRule('out_of_gauge', index);
            }

            return;
        }

        if (index >= 0) {
            updateRule('out_of_gauge', index, { amount_fcfa: price });

            return;
        }

        setDraft({
            ...draft,
            rules: {
                ...draft.rules,
                out_of_gauge: [
                    ...draft.rules.out_of_gauge,
                    {
                        ...emptyRule('out_of_gauge', zone),
                        item_code: code,
                        amount_fcfa: price,
                    },
                ],
            },
        });
    };

    const addCatalogueItem = async (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        if (policy === null || editingDisabled || catalogueSaving) {
            return;
        }

        const form = event.currentTarget;
        const fields = new FormData(form);
        setCatalogueSaving(true);

        try {
            const body = await send<{ data: { values: Policy } }>(
                '/parcels/data/tariff-policy/out-of-gauge-items',
                'POST',
                {
                    version_uuid: policy.selected_version.uuid,
                    code: fields.get('code'),
                    label: fields.get('label'),
                    family: fields.get('family'),
                    handling_label: fields.get('handling_label'),
                    requires_registration_number: fields.has('registration'),
                    requires_fuel_drained: fields.has('fuel'),
                    prices: {},
                },
            );
            setPolicy(body.data.values);
            form.reset();
            toast.success('Article ajouté au catalogue.');
        } catch (error) {
            toast.error(
                error instanceof Error
                    ? error.message
                    : 'L’article n’a pas été ajouté.',
            );
        } finally {
            setCatalogueSaving(false);
        }
    };

    const archiveCatalogueItem = async (item: CatalogueItem) => {
        if (policy === null || editingDisabled || catalogueSaving) {
            return;
        }

        setCatalogueSaving(true);

        try {
            const body = await send<{ data: { values: Policy } }>(
                `/parcels/data/tariff-policy/out-of-gauge-items/${encodeURIComponent(item.code)}/archive`,
                'POST',
                { version_uuid: policy.selected_version.uuid },
            );
            setPolicy(body.data.values);
            setDraft((current) =>
                current === null
                    ? null
                    : {
                          ...current,
                          rules: {
                              ...current.rules,
                              out_of_gauge: current.rules.out_of_gauge.filter(
                                  (rule) => rule.item_code !== item.code,
                              ),
                          },
                      },
            );
            setItemToArchive(null);
            toast.success('Article retiré du catalogue actif.');
        } catch (error) {
            toast.error(
                error instanceof Error
                    ? error.message
                    : 'L’article n’a pas été retiré.',
            );
        } finally {
            setCatalogueSaving(false);
        }
    };

    const addCategory = async (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        if (policy === null || categorySaving) {
            return;
        }

        setCategorySaving(true);

        try {
            const body = await send<{
                data: { category: Category; values: Policy };
            }>('/parcels/data/tariff-policy/categories', 'POST', {
                version_uuid: policy.selected_version.uuid,
                code: categoryForm.code.trim().toLowerCase(),
                label: categoryForm.label.trim(),
                provision_basis_points: basisPoints(Number(categoryForm.rate)),
            });
            setPolicy((current) =>
                current === null
                    ? current
                    : {
                          ...current,
                          catalogue: body.data.values.catalogue,
                          pending: body.data.values.pending,
                          ready: body.data.values.ready,
                      },
            );
            setDraft((current) =>
                current === null
                    ? current
                    : {
                          ...current,
                          rules: {
                              ...current.rules,
                              customs_provision: [
                                  ...current.rules.customs_provision,
                                  {
                                      ...emptyRule(
                                          'customs_provision',
                                          body.data.category.code,
                                      ),
                                      basis_points: basisPoints(
                                          Number(categoryForm.rate),
                                      ),
                                  },
                              ],
                          },
                      },
            );
            setCategoryForm({ code: '', label: '', rate: '' });
            toast.success('Catégorie ajoutée dans la grille.');
        } catch (categoryError) {
            toast.error(
                categoryError instanceof Error
                    ? categoryError.message
                    : 'La catégorie n’a pas été ajoutée.',
            );
        } finally {
            setCategorySaving(false);
        }
    };

    const archiveCategory = async (code: string) => {
        if (policy === null) {
            return;
        }

        try {
            const body = await send<{ data: { values: Policy } }>(
                `/parcels/data/tariff-policy/categories/${encodeURIComponent(code)}/archive`,
                'POST',
                { version_uuid: policy.selected_version.uuid },
            );
            setPolicy(body.data.values);
            setDraft((current) =>
                current === null
                    ? current
                    : {
                          ...current,
                          rules: {
                              ...current.rules,
                              customs_provision:
                                  current.rules.customs_provision.filter(
                                      (rule) => rule.scope !== code,
                                  ),
                          },
                      },
            );
            setSimulation((current) => ({
                ...current,
                category: current.category === code ? '' : current.category,
            }));
            toast.success('Catégorie retirée des choix disponibles.');
        } catch (archiveError) {
            toast.error(
                archiveError instanceof Error
                    ? archiveError.message
                    : 'La catégorie n’a pas été retirée.',
            );
        }
    };

    const weightGrams = Math.round(Number(simulation.weight) * 1000) || 0;
    const declaredValueNumber = Number(simulation.declaredValue) || 0;

    const simulationInput = useMemo(
        () => ({
            weight_grams: simulation.outOfGauge ? null : weightGrams,
            is_out_of_gauge: simulation.outOfGauge,
            out_of_gauge_items: simulation.outOfGauge ? simulation.items : [],
            zone: simulation.zone,
            declared_value: declaredValueNumber,
            goods_category: simulation.category || null,
            surcharge_basis_points:
                simulation.rate === ''
                    ? null
                    : basisPoints(Number(simulation.rate)),
        }),
        [simulation, weightGrams, declaredValueNumber],
    );

    useEffect(() => {
        if (policy === null || draft === null) {
            return;
        }

        let current = true;
        const timeout = window.setTimeout(() => {
            void send<{ data: Result }>(
                '/parcels/data/tariff-policy/simulate',
                'POST',
                {
                    version_uuid: policy.selected_version.uuid,
                    ...simulationInput,
                    high_value_threshold_fcfa: draft.threshold,
                    rules: rulesPayload,
                },
            )
                .then((body) => {
                    if (current) {
                        setResult(body.data);
                        setSimulationFailed(false);
                    }
                })
                .catch(() => {
                    if (current) {
                        setResult(null);
                        setSimulationFailed(true);
                    }
                });
        }, 250);

        return () => {
            current = false;
            window.clearTimeout(timeout);
        };
    }, [draft, policy, rulesPayload, simulationInput]);

    const activeVersionUuid =
        policy?.versions
            .filter(
                (version) =>
                    version.status === 'published' &&
                    !isScheduledVersion(version, now),
            )
            .sort((left, right) => {
                const leftEffectiveAt = new Date(
                    left.effective_at ?? left.published_at ?? 0,
                ).getTime();
                const rightEffectiveAt = new Date(
                    right.effective_at ?? right.published_at ?? 0,
                ).getTime();

                return (
                    rightEffectiveAt - leftEffectiveAt ||
                    right.version_number - left.version_number
                );
            })[0]?.uuid ?? null;

    const sortVersionsForDisplay = (versions: Version[]) =>
        [...versions].sort((left, right) => {
            const rank = (version: Version) => {
                if (version.uuid === activeVersionUuid) {
                    return 0;
                }

                if (version.status === 'draft') {
                    return 1;
                }

                return isScheduledVersion(version, now) ? 2 : 3;
            };

            return (
                rank(left) - rank(right) ||
                right.version_number - left.version_number
            );
        });

    const comparableVersions = policy
        ? sortVersionsForDisplay(
              policy.versions.filter(
                  (version) =>
                      version.status === 'published' &&
                      version.uuid !== policy.selected_version.uuid,
              ),
          )
        : [];

    useEffect(() => {
        if (policy === null || comparisonUuid === '') {
            return;
        }

        let current = true;
        const timeout = window.setTimeout(() => {
            void send<{ data: Result }>(
                '/parcels/data/tariff-policy/simulate',
                'POST',
                {
                    version_uuid: comparisonUuid,
                    ...simulationInput,
                },
            )
                .then((body) => {
                    if (current) {
                        setComparisonResult(body.data);
                    }
                })
                .catch(() => {
                    if (current) {
                        setComparisonResult(null);
                    }
                });
        }, 250);

        return () => {
            current = false;
            window.clearTimeout(timeout);
        };
    }, [comparisonUuid, policy, simulationInput]);

    if (loading) {
        return (
            <div className="flex items-center gap-2 text-sm text-muted-foreground">
                <Loader2 className="size-4 animate-spin" /> Chargement des
                paramètres tarifaires…
            </div>
        );
    }

    if (error !== null || policy === null || draft === null) {
        return (
            <div className="rounded-lg border border-amber-500/30 bg-amber-500/5 p-4 text-sm">
                {error ?? 'Paramètres tarifaires indisponibles.'}
            </div>
        );
    }

    const selected = policy.selected_version;
    const scheduled =
        selected.status === 'published' &&
        selected.effective_at !== null &&
        new Date(selected.effective_at).getTime() > now;
    const sortedVersions = sortVersionsForDisplay(policy.versions);
    const historyVersions = sortedVersions;

    const matchedWeightTier = simulation.outOfGauge
        ? undefined
        : draft.rules.weight_tier.find(
              (rule) =>
                  rule.from_grams !== null &&
                  rule.from_grams <= weightGrams &&
                  (rule.to_grams === null || rule.to_grams >= weightGrams),
          );
    const matchedValueTier =
        declaredValueNumber > 0
            ? draft.rules.value_surcharge.find(
                  (rule) =>
                      rule.from_value_fcfa !== null &&
                      rule.from_value_fcfa <= declaredValueNumber &&
                      (rule.to_value_fcfa === null ||
                          rule.to_value_fcfa >= declaredValueNumber),
              )
            : undefined;
    const zoneMultiplier =
        draft.rules.zone_multiplier.find((rule) => rule.scope === 'C')
            ?.multiplier ?? null;
    const pendingCount = policy.pending.length;
    const uncalibratedValueTiers = draft.rules.value_surcharge.filter(
        (rule) =>
            rule.basis_points === null ||
            rule.minimum_basis_points === null ||
            rule.maximum_basis_points === null,
    ).length;
    const incompleteValueTierDetails = draft.rules.value_surcharge.flatMap(
        (rule, index) => {
            const missing = [
                rule.basis_points === null ? 'taux proposé' : null,
                rule.minimum_basis_points === null ? 'plancher agent' : null,
                rule.maximum_basis_points === null ? 'plafond réseau' : null,
            ].filter((item): item is string => item !== null);

            return missing.length === 0
                ? []
                : [`${formatValueBand(rule, index)} : ${missing.join(', ')}`];
        },
    );

    const versionStatusTone =
        selected.status === 'draft'
            ? 'is-draft'
            : scheduled
              ? 'is-scheduled'
              : 'is-active';
    const versionStatusBadge =
        selected.status === 'draft' ? (
            <span className="pt-badge pt-badge-gold-solid">Brouillon</span>
        ) : scheduled ? (
            <span className="pt-badge pt-badge-blue">Programmée</span>
        ) : (
            <span className="pt-badge pt-badge-emerald">
                Version en vigueur
            </span>
        );
    const versionHeading = isDraft
        ? `Version ${selected.version_number} : édition libre avant publication`
        : scheduled
          ? `Version ${selected.version_number} : entrée en vigueur programmée`
          : `Version ${selected.version_number} : en vigueur sur le réseau`;
    const versionNote = isDraft
        ? 'Les ajustements de ce brouillon restent sans effet sur la grille appliquée en agence. Enregistrez puis publiez pour le mettre en vigueur.'
        : scheduled
          ? `Application prévue le ${formatDate(selected.effective_at)}. La version publiée reste immuable.`
          : 'Cette version est publiée et immuable : toute évolution passe par un nouveau brouillon.';

    const scenarios = [
        { id: 'reference', label: 'Exemple de référence' },
        { id: 'high-value', label: 'Forte valeur' },
        { id: 'missing', label: 'Données manquantes' },
        ...(catalogueItems.some((item) => item.code === 'VELO') &&
        catalogueItems.some((item) => item.code === 'SIEGE')
            ? [
                  { id: 'oversize-a', label: 'Lot hors gabarit · Zone A' },
                  {
                      id: 'oversize-national',
                      label: 'Lot hors gabarit · National',
                  },
              ]
            : []),
    ];

    const applyScenario = (id: string) => {
        setResult(null);
        setComparisonResult(null);
        setActiveScenario(id);
        const base = {
            outOfGauge: false,
            items: [],
            weight: '10',
            zone: 'C',
            declaredValue: '200000',
            category: categories[0]?.code ?? '',
            rate: '',
        };

        if (id === 'oversize-a' || id === 'oversize-national') {
            setSimulation({
                ...base,
                outOfGauge: true,
                items: [
                    { code: 'VELO', quantity: 1 },
                    { code: 'SIEGE', quantity: 2 },
                ],
                zone: id === 'oversize-a' ? 'A' : 'national',
                declaredValue: '100000',
                category:
                    categories.find(
                        (category) => category.code === 'personal_goods',
                    )?.code ?? '',
            });
        } else if (id === 'high-value') {
            setSimulation({
                ...base,
                declaredValue: String(draft.threshold + 250000),
            });
        } else if (id === 'missing') {
            setSimulation({
                ...base,
                weight: '',
                declaredValue: '',
                category: '',
            });
        } else {
            setSimulation(base);
        }
    };

    const setSim = (patch: Partial<typeof simulation>) => {
        setResult(null);
        setComparisonResult(null);
        setSimulation((current) => ({ ...current, ...patch }));
        setActiveScenario('');
    };

    const simTotalLabel =
        result?.total !== undefined
            ? `${formatMoney(result.total)} F`
            : 'Incomplet';

    return (
        <div className="parcel-tariff">
            <section
                className="pt-version-bar"
                aria-label="Gestion des versions tarifaires"
            >
                <div className="pt-version-bar-left">
                    <div
                        className="pt-version-pills"
                        role="group"
                        aria-label="Sélecteur de version"
                    >
                        {sortedVersions.map((version) => {
                            const selectedPill = version.uuid === selected.uuid;
                            const tone =
                                version.status === 'draft'
                                    ? 'pt-badge-gold-solid'
                                    : version.uuid === activeVersionUuid
                                      ? 'pt-badge-emerald'
                                      : isScheduledVersion(version, now)
                                        ? 'pt-badge-amber'
                                        : 'pt-badge-muted';

                            return (
                                <button
                                    key={version.uuid}
                                    type="button"
                                    className={cn(
                                        'pt-version-pill',
                                        selectedPill && 'is-selected',
                                    )}
                                    aria-pressed={selectedPill}
                                    onClick={() => void load(version.uuid)}
                                >
                                    <span className="font-mono">
                                        Version {version.version_number}
                                    </span>
                                    <span className={cn('pt-badge', tone)}>
                                        {statusLabel(
                                            version,
                                            now,
                                            activeVersionUuid,
                                        )}
                                    </span>
                                </button>
                            );
                        })}
                    </div>
                    <div className="pt-version-meta">
                        <span>
                            {isDraft ? (
                                'Brouillon en préparation'
                            ) : scheduled ? (
                                <>
                                    Entrée en vigueur le{' '}
                                    <strong className="text-foreground">
                                        {formatDate(selected.effective_at)}
                                    </strong>
                                </>
                            ) : (
                                <>
                                    En vigueur depuis le{' '}
                                    <strong className="text-foreground">
                                        {formatDate(selected.effective_at)}
                                    </strong>
                                </>
                            )}
                        </span>
                        {isDirty ? (
                            <span className="pt-badge pt-badge-gold">
                                Modifications non enregistrées
                            </span>
                        ) : null}
                        {pendingCount > 0 ? (
                            <span className="pt-badge pt-badge-amber">
                                {pendingCount} paramètre
                                {pendingCount > 1 ? 's' : ''} à compléter
                            </span>
                        ) : (
                            <span className="pt-badge pt-badge-emerald">
                                Grille complète
                            </span>
                        )}
                    </div>
                </div>

                <div className="pt-version-bar-actions">
                    {savedAt !== null ? (
                        <span className="pt-save-feedback" aria-live="polite">
                            <CheckCircle2 className="size-3.5" /> Enregistré à{' '}
                            {savedAt}
                        </span>
                    ) : null}
                    <ParcelButton
                        variant="ghost"
                        size="sm"
                        onClick={() => setHistoryOpen(true)}
                        title="Consulter l’historique des versions"
                    >
                        <History className="size-3.5" /> Historique
                    </ParcelButton>
                    {canManage ? (
                        <>
                            <ParcelButton
                                variant={isDraft ? 'ghost' : 'primary'}
                                size="sm"
                                disabled={
                                    creatingDraft ||
                                    saving ||
                                    publishing ||
                                    deletingDraft ||
                                    isDirty
                                }
                                onClick={() => void createDraft(true)}
                                title={
                                    isDirty
                                        ? 'Enregistrez les modifications avant de changer de version'
                                        : 'Créer une grille vierge'
                                }
                            >
                                <Plus className="size-3.5" /> Nouveau brouillon
                            </ParcelButton>
                            <ParcelButton
                                variant="ghost"
                                size="sm"
                                disabled={
                                    creatingDraft ||
                                    saving ||
                                    publishing ||
                                    deletingDraft ||
                                    isDirty
                                }
                                onClick={() => void createDraft(false)}
                                title={
                                    isDirty
                                        ? 'Enregistrez les modifications avant de changer de version'
                                        : 'Créer un brouillon à partir de cette version'
                                }
                            >
                                <CopyPlus className="size-3.5" /> Dupliquer en
                                brouillon
                            </ParcelButton>
                        </>
                    ) : null}
                    {canManage && isDraft ? (
                        <>
                            <ParcelButton
                                variant="primary"
                                size="sm"
                                onClick={() => void save()}
                                disabled={saving || !isDirty || deletingDraft}
                            >
                                {saving ? (
                                    <Loader2 className="size-3.5 animate-spin" />
                                ) : (
                                    <Save className="size-3.5" />
                                )}
                                Enregistrer
                            </ParcelButton>
                            <ParcelButton
                                variant="danger"
                                size="sm"
                                disabled={deletingDraft || saving || publishing}
                                onClick={() => {
                                    setDeleteDraftError(null);
                                    setDeleteDraftOpen(true);
                                }}
                                title="Supprimer définitivement ce brouillon"
                            >
                                <Trash2 className="size-3.5" />
                                Supprimer le brouillon
                            </ParcelButton>
                        </>
                    ) : null}
                </div>
            </section>

            <div
                className={cn('pt-status-banner', versionStatusTone)}
                role="status"
            >
                <div className="pt-status-banner-main">
                    <div className="pt-status-banner-icon" aria-hidden="true">
                        {isDraft ? (
                            <PencilLine className="size-4" />
                        ) : scheduled ? (
                            <ShieldAlert className="size-4" />
                        ) : (
                            <CheckCircle2 className="size-4" />
                        )}
                    </div>
                    <div className="pt-status-banner-copy">
                        <div className="flex flex-wrap items-center gap-2">
                            {versionStatusBadge}
                            <strong>{versionHeading}</strong>
                        </div>
                        <p>{versionNote}</p>
                        {isDraft && pendingCount > 0 ? (
                            <ul>
                                {policy.pending.map((item) => (
                                    <li key={item}>{item}</li>
                                ))}
                            </ul>
                        ) : null}
                    </div>
                </div>
                <div className="pt-status-banner-aside">
                    {selected.published_at !== null ? (
                        <span className="font-mono text-[11px] text-muted-foreground">
                            Publiée le {formatDate(selected.published_at)}
                        </span>
                    ) : null}
                    {canManage && isDraft ? (
                        <>
                            <input
                                type="datetime-local"
                                className="pt-control"
                                style={{ width: 'auto', height: 34 }}
                                aria-label="Date d’effet (facultative)"
                                value={effectiveAt}
                                onChange={(event) =>
                                    setEffectiveAt(event.target.value)
                                }
                            />
                            <ParcelButton
                                variant="navy"
                                size="sm"
                                onClick={() => void publish()}
                                disabled={
                                    publishing || !policy.ready || isDirty
                                }
                                title={
                                    !policy.ready
                                        ? 'Consultez les règles à compléter dans le bandeau au-dessus.'
                                        : isDirty
                                          ? 'Enregistrez le brouillon avant de publier.'
                                          : 'Publier cette version'
                                }
                            >
                                {publishing ? (
                                    <Loader2 className="size-3.5 animate-spin" />
                                ) : (
                                    <CheckCircle2 className="size-3.5" />
                                )}
                                Publier
                            </ParcelButton>
                        </>
                    ) : null}
                </div>
            </div>

            {formError ? (
                <div role="alert" className="pt-callout pt-callout-amber">
                    <AlertTriangle className="pt-callout-icon size-4" />
                    <div>{formError}</div>
                </div>
            ) : null}

            <div
                className="pt-mobile-switcher"
                role="tablist"
                aria-label="Affichage éditeur ou simulateur"
            >
                <button
                    type="button"
                    role="tab"
                    aria-selected={mobilePane === 'editor'}
                    className={cn(
                        'pt-mobile-tab',
                        mobilePane === 'editor' && 'is-active',
                    )}
                    onClick={() => setMobilePane('editor')}
                >
                    <PencilLine className="size-3.5" /> Éditeur de grille
                </button>
                <button
                    type="button"
                    role="tab"
                    aria-selected={mobilePane === 'simulator'}
                    className={cn(
                        'pt-mobile-tab',
                        mobilePane === 'simulator' && 'is-active',
                    )}
                    onClick={() => setMobilePane('simulator')}
                >
                    <Calculator className="size-3.5" /> Simulateur
                    <span className="tab-pill-val">{simTotalLabel}</span>
                </button>
            </div>

            <div className="pt-workspace" data-mobile-pane={mobilePane}>
                <section
                    className="pt-editor-column pt-panel-card"
                    aria-label="Éditeur de grille tarifaire"
                >
                    <div className="pt-tabs-bar">
                        <div
                            className="pt-tablist"
                            role="tablist"
                            aria-label="Onglets de paramétrage tarifaire"
                        >
                            {TABS.map((tab) => {
                                const Icon = tab.icon;
                                const selectedTab = activeTab === tab.id;

                                return (
                                    <button
                                        key={tab.id}
                                        type="button"
                                        role="tab"
                                        aria-selected={selectedTab}
                                        tabIndex={selectedTab ? 0 : -1}
                                        className="pt-tab"
                                        onClick={() => setActiveTab(tab.id)}
                                    >
                                        <Icon className="size-3.5" />
                                        {tab.label}
                                        {tab.id === 'value_surcharge' &&
                                        uncalibratedValueTiers > 0 ? (
                                            <span className="pt-tab-alert">
                                                {uncalibratedValueTiers} à
                                                compléter
                                            </span>
                                        ) : null}
                                    </button>
                                );
                            })}
                        </div>
                        <span className="pt-badge pt-badge-muted font-mono">
                            Version {selected.version_number} ·{' '}
                            {statusLabel(selected, now, activeVersionUuid)}
                        </span>
                    </div>

                    {activeTab === 'weight_tier' ? (
                        <div
                            className="pt-editor-body"
                            role="tabpanel"
                            aria-label="Barème au poids"
                        >
                            <div className="pt-section-head">
                                <div>
                                    <h3>Barème national au poids</h3>
                                    <p>
                                        Tarif de base en FCFA selon le poids
                                        mesuré au guichet, avant application du
                                        coefficient de zone.
                                    </p>
                                </div>
                                <ParcelButton
                                    variant="ghost"
                                    size="sm"
                                    disabled={editingDisabled}
                                    onClick={() => addRule('weight_tier')}
                                >
                                    <Plus className="size-3.5" /> Ajouter une
                                    tranche
                                </ParcelButton>
                            </div>

                            <div className="pt-callout pt-callout-blue">
                                <Info className="pt-callout-icon size-4" />
                                <div>
                                    Le poids maximal d’un colis standard est de
                                    30 kg. Au-delà, refusez-le. S’il peut être
                                    réparti, pesez et tarifez chaque colis
                                    séparément.
                                </div>
                            </div>

                            <div className="pt-table-wrap">
                                <table className="pt-table">
                                    <thead>
                                        <tr>
                                            <th>De (kg)</th>
                                            <th>À (kg)</th>
                                            <th>Base nat. (FCFA)</th>
                                            <th>
                                                Zone C (
                                                {formatMultiplier(
                                                    zoneMultiplier,
                                                )}
                                                )
                                            </th>
                                            <th>Statut</th>
                                            <th className="text-right">
                                                Action
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {draft.rules.weight_tier.map(
                                            (rule, index) => {
                                                const matched =
                                                    matchedWeightTier === rule;
                                                const previewC =
                                                    rule.amount_fcfa !== null &&
                                                    zoneMultiplier !== null
                                                        ? roundHalfUp(
                                                              rule.amount_fcfa *
                                                                  zoneMultiplier,
                                                          )
                                                        : null;

                                                return (
                                                    <tr
                                                        key={`weight-${index}`}
                                                        className={cn(
                                                            rule.amount_fcfa ===
                                                                null &&
                                                                'is-row-uncalibrated',
                                                            matched &&
                                                                'is-row-highlighted',
                                                        )}
                                                    >
                                                        <td>
                                                            <CellInput
                                                                aria-label={`Poids minimum tranche ${index + 1}`}
                                                                step="0.5"
                                                                min="0"
                                                                width={62}
                                                                disabled={
                                                                    editingDisabled
                                                                }
                                                                value={displayFromKg(
                                                                    rule.from_grams,
                                                                )}
                                                                onCommit={(
                                                                    raw,
                                                                ) =>
                                                                    updateRule(
                                                                        'weight_tier',
                                                                        index,
                                                                        {
                                                                            from_grams:
                                                                                commitFromKg(
                                                                                    raw,
                                                                                ),
                                                                        },
                                                                    )
                                                                }
                                                            />
                                                        </td>
                                                        <td>
                                                            <CellInput
                                                                aria-label={`Poids maximum tranche ${index + 1}`}
                                                                step="0.5"
                                                                min="0.5"
                                                                width={62}
                                                                disabled={
                                                                    editingDisabled
                                                                }
                                                                value={formatKg(
                                                                    rule.to_grams,
                                                                )}
                                                                onCommit={(
                                                                    raw,
                                                                ) =>
                                                                    updateRule(
                                                                        'weight_tier',
                                                                        index,
                                                                        {
                                                                            to_grams:
                                                                                commitToKg(
                                                                                    raw,
                                                                                ),
                                                                        },
                                                                    )
                                                                }
                                                            />
                                                        </td>
                                                        <td>
                                                            <CellInput
                                                                aria-label={`Montant FCFA tranche ${index + 1}`}
                                                                step="100"
                                                                min="0"
                                                                width={90}
                                                                placeholder="Non renseigné"
                                                                missing={
                                                                    rule.amount_fcfa ===
                                                                    null
                                                                }
                                                                disabled={
                                                                    editingDisabled
                                                                }
                                                                value={
                                                                    rule.amount_fcfa ===
                                                                    null
                                                                        ? ''
                                                                        : String(
                                                                              rule.amount_fcfa,
                                                                          )
                                                                }
                                                                onCommit={(
                                                                    raw,
                                                                ) =>
                                                                    updateRule(
                                                                        'weight_tier',
                                                                        index,
                                                                        {
                                                                            amount_fcfa:
                                                                                parseNumber(
                                                                                    raw,
                                                                                ),
                                                                        },
                                                                    )
                                                                }
                                                            />
                                                        </td>
                                                        <td className="text-brand-ink font-mono font-bold whitespace-nowrap">
                                                            {previewC !==
                                                            null ? (
                                                                formatFcfa(
                                                                    previewC,
                                                                )
                                                            ) : (
                                                                <span className="pt-badge pt-badge-amber">
                                                                    Incomplet
                                                                </span>
                                                            )}
                                                        </td>
                                                        <td>
                                                            {matched ? (
                                                                <span className="pt-badge pt-badge-gold-solid">
                                                                    Simulée
                                                                </span>
                                                            ) : rule.amount_fcfa ===
                                                              null ? (
                                                                <span className="pt-badge pt-badge-amber">
                                                                    À compléter
                                                                </span>
                                                            ) : (
                                                                <span className="pt-badge pt-badge-emerald">
                                                                    Active
                                                                </span>
                                                            )}
                                                        </td>
                                                        <td className="text-right">
                                                            <button
                                                                type="button"
                                                                className="btn btn-danger-ghost btn-sm"
                                                                style={{
                                                                    padding:
                                                                        '0 7px',
                                                                }}
                                                                disabled={
                                                                    editingDisabled ||
                                                                    draft.rules
                                                                        .weight_tier
                                                                        .length <=
                                                                        1
                                                                }
                                                                aria-label={`Supprimer la tranche ${index + 1}`}
                                                                title="Supprimer cette tranche"
                                                                onClick={() =>
                                                                    removeRule(
                                                                        'weight_tier',
                                                                        index,
                                                                    )
                                                                }
                                                            >
                                                                <Trash2 className="size-3.5" />
                                                            </button>
                                                        </td>
                                                    </tr>
                                                );
                                            },
                                        )}
                                    </tbody>
                                </table>
                            </div>

                            <div className="pt-sub-grid">
                                <div className="pt-sub-box">
                                    <label htmlFor="pt-return">
                                        Forfait retour (FCFA)
                                    </label>
                                    <CellInput
                                        id="pt-return"
                                        min="1"
                                        step="1"
                                        disabled={editingDisabled}
                                        value={
                                            draft.returnAmount === null
                                                ? ''
                                                : String(draft.returnAmount)
                                        }
                                        onCommit={(raw) =>
                                            setDraft({
                                                ...draft,
                                                returnAmount:
                                                    parseNumber(raw) ?? null,
                                            })
                                        }
                                    />
                                    <small>
                                        Montant facturé pour un colis retourné à
                                        l’expéditeur.
                                    </small>
                                </div>
                                <div className="pt-sub-box">
                                    <label htmlFor="pt-high-value">
                                        Seuil de forte valeur (FCFA)
                                    </label>
                                    <CellInput
                                        id="pt-high-value"
                                        step="50000"
                                        min="0"
                                        disabled={editingDisabled}
                                        value={String(draft.threshold)}
                                        onCommit={(raw) =>
                                            setDraft({
                                                ...draft,
                                                threshold: Math.round(
                                                    parseNumber(raw) ?? 0,
                                                ),
                                            })
                                        }
                                    />
                                    <small>
                                        Au-delà de ce montant déclaré, tout taux
                                        de majoration exige l’accord du
                                        Responsable d’Agence.
                                    </small>
                                </div>
                            </div>
                        </div>
                    ) : null}

                    {activeTab === 'zone_multiplier' ? (
                        <div
                            className="pt-editor-body"
                            role="tabpanel"
                            aria-label="Bandes de distance"
                        >
                            <div className="pt-section-head">
                                <div>
                                    <h3>
                                        Zones selon les pays de départ et
                                        d’arrivée transfrontaliers
                                    </h3>
                                    <p>
                                        Le poids détermine d’abord le tarif de
                                        base. Le coefficient de la zone le
                                        multiplie pour calculer le transport.
                                        Les taux liés à la valeur déclarée sont
                                        calculés séparément.
                                    </p>
                                </div>
                            </div>

                            <div className="pt-callout pt-callout-blue">
                                <Info className="pt-callout-icon size-4" />
                                <div>
                                    <strong>
                                        Le coefficient transforme le tarif de
                                        base en tarif de transport pour ce
                                        trajet.
                                    </strong>{' '}
                                    Par exemple, avec un tarif de base de 3 000
                                    FCFA et un coefficient de 1,30, le transport
                                    coûte 3 900 FCFA (3 000 × 1,30). Un
                                    coefficient de 1,00 ne change pas le prix.
                                    Le coefficient s’applique aux trajets
                                    internationaux selon leur zone; dans un même
                                    pays, le tarif de base reste inchangé. La
                                    majoration sur la valeur déclarée et la
                                    provision douanière sont calculées à part.
                                </div>
                            </div>

                            <div className="pt-table-wrap">
                                <table className="pt-table">
                                    <thead>
                                        <tr>
                                            <th>Bande</th>
                                            <th>Corridors couverts</th>
                                            <th>Multiplicateur</th>
                                            <th>Note</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr
                                            className={cn(
                                                simulation.zone ===
                                                    'national' &&
                                                    'is-row-highlighted',
                                            )}
                                        >
                                            <td>
                                                <strong className="text-brand-ink block">
                                                    National (même pays)
                                                </strong>
                                                <span className="font-mono text-[10px] text-muted-foreground">
                                                    NAT
                                                </span>
                                            </td>
                                            <td className="max-w-[210px]">
                                                Envoi domestique
                                            </td>
                                            <td>
                                                <span className="font-mono font-bold">
                                                    ×1,00
                                                </span>
                                            </td>
                                            <td className="max-w-[220px] text-muted-foreground">
                                                Tarif de base, sans majoration
                                                liée au trajet
                                            </td>
                                        </tr>
                                        {draft.rules.zone_multiplier.map(
                                            (rule, index) => {
                                                const meta = rule.scope
                                                    ? ZONE_META[rule.scope]
                                                    : undefined;
                                                const matched =
                                                    simulation.zone ===
                                                    rule.scope;

                                                return (
                                                    <tr
                                                        key={`zone-${rule.scope}-${index}`}
                                                        className={cn(
                                                            rule.multiplier ===
                                                                null &&
                                                                'is-row-uncalibrated',
                                                            matched &&
                                                                'is-row-highlighted',
                                                        )}
                                                    >
                                                        <td>
                                                            <strong className="text-brand-ink block">
                                                                {meta?.label ??
                                                                    `Zone ${rule.scope ?? ''}`}
                                                            </strong>
                                                            <span className="font-mono text-[10px] text-muted-foreground">
                                                                ZONE-
                                                                {rule.scope}
                                                            </span>
                                                            {matched ? (
                                                                <div>
                                                                    <span className="pt-badge pt-badge-gold-solid mt-1">
                                                                        Zone
                                                                        simulée
                                                                    </span>
                                                                </div>
                                                            ) : null}
                                                        </td>
                                                        <td className="max-w-[210px]">
                                                            {meta?.pairs ??
                                                                'Non renseigné'}
                                                        </td>
                                                        <td>
                                                            <CellInput
                                                                aria-label={`Multiplicateur ${meta?.label ?? rule.scope}`}
                                                                step="0.05"
                                                                min="1"
                                                                width={76}
                                                                placeholder="Non renseigné"
                                                                missing={
                                                                    rule.multiplier ===
                                                                    null
                                                                }
                                                                disabled={
                                                                    editingDisabled
                                                                }
                                                                value={
                                                                    rule.multiplier ===
                                                                    null
                                                                        ? ''
                                                                        : String(
                                                                              rule.multiplier,
                                                                          )
                                                                }
                                                                onCommit={(
                                                                    raw,
                                                                ) =>
                                                                    updateRule(
                                                                        'zone_multiplier',
                                                                        index,
                                                                        {
                                                                            multiplier:
                                                                                parseNumber(
                                                                                    raw,
                                                                                ),
                                                                        },
                                                                    )
                                                                }
                                                            />
                                                        </td>
                                                        <td className="max-w-[220px]">
                                                            <CellInput
                                                                kind="text"
                                                                aria-label={`Note ${meta?.label ?? rule.scope}`}
                                                                placeholder="Note de décision"
                                                                disabled={
                                                                    editingDisabled
                                                                }
                                                                value={
                                                                    rule.notes ??
                                                                    ''
                                                                }
                                                                onCommit={(
                                                                    raw,
                                                                ) =>
                                                                    updateRule(
                                                                        'zone_multiplier',
                                                                        index,
                                                                        {
                                                                            notes:
                                                                                raw.trim() ===
                                                                                ''
                                                                                    ? null
                                                                                    : raw.trim(),
                                                                        },
                                                                    )
                                                                }
                                                            />
                                                        </td>
                                                    </tr>
                                                );
                                            },
                                        )}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    ) : null}

                    {activeTab === 'out_of_gauge' ? (
                        <div
                            className="pt-editor-body"
                            role="tabpanel"
                            aria-label="Catalogue hors gabarit"
                        >
                            <div className="pt-section-head">
                                <div>
                                    <h3>
                                        Transport et manutention par article
                                    </h3>
                                    <p>
                                        Renseignez le prix TTC par pièce selon
                                        le trajet. Les cellules du tableau sont
                                        modifiables dans un brouillon.
                                    </p>
                                </div>
                            </div>

                            <div className="pt-callout pt-callout-blue">
                                <Info className="pt-callout-icon size-4" />
                                <div>
                                    <strong>Prix à la pièce.</strong> Le guichet
                                    multiplie le tarif de la zone par la
                                    quantité. Une cellule vide indique qu’un
                                    devis dédié est requis pour cet article sur
                                    ce trajet.
                                </div>
                            </div>

                            {catalogueItems.length > 0 &&
                            draft.rules.out_of_gauge.every(
                                (rule) => rule.amount_fcfa === null,
                            ) ? (
                                <div className="pt-callout pt-callout-amber">
                                    <AlertTriangle className="pt-callout-icon size-4" />
                                    <div>
                                        <strong>
                                            Aucun tarif renseigné dans cette
                                            version.
                                        </strong>{' '}
                                        Enregistrez puis publiez le brouillon
                                        pour rendre les tarifs disponibles au
                                        guichet.
                                    </div>
                                </div>
                            ) : null}

                            <div className="pt-table-wrap">
                                <table className="pt-table">
                                    <thead>
                                        <tr>
                                            <th scope="col">Article</th>
                                            {CATALOGUE_ZONES.map((zone) => (
                                                <th key={zone.code} scope="col">
                                                    {zone.label}
                                                </th>
                                            ))}
                                            <th scope="col">Statut</th>
                                            <th
                                                scope="col"
                                                className="text-right"
                                            >
                                                Action
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {catalogueItems.length === 0 ? (
                                            <tr>
                                                <td
                                                    colSpan={7}
                                                    className="text-center text-muted-foreground"
                                                >
                                                    Aucun article dans le
                                                    catalogue.
                                                </td>
                                            </tr>
                                        ) : null}
                                        {catalogueItems.map((item) => {
                                            const rules =
                                                draft.rules.out_of_gauge.filter(
                                                    (rule) =>
                                                        rule.item_code ===
                                                        item.code,
                                                );
                                            const priced = rules.some(
                                                (rule) =>
                                                    rule.amount_fcfa !== null,
                                            );

                                            return (
                                                <tr
                                                    key={item.code}
                                                    className={cn(
                                                        item.active &&
                                                            !priced &&
                                                            'is-row-uncalibrated',
                                                    )}
                                                >
                                                    <td className="min-w-36">
                                                        <strong className="text-brand-ink block">
                                                            {item.label}
                                                        </strong>
                                                        <span className="font-mono text-[10px] text-muted-foreground">
                                                            {item.code}
                                                        </span>
                                                        <span className="ml-2 text-[11px] text-muted-foreground">
                                                            {item.family}
                                                        </span>
                                                        {item.handling_label ? (
                                                            <p className="mt-1 text-[11px] text-muted-foreground">
                                                                {
                                                                    item.handling_label
                                                                }
                                                            </p>
                                                        ) : null}
                                                        {item.requires_registration_number ||
                                                        item.requires_fuel_drained ? (
                                                            <p className="mt-1 text-[11px] text-muted-foreground">
                                                                {[
                                                                    item.requires_registration_number &&
                                                                        'Carte grise',
                                                                    item.requires_fuel_drained &&
                                                                        'Vidange du réservoir',
                                                                ]
                                                                    .filter(
                                                                        Boolean,
                                                                    )
                                                                    .join(
                                                                        ' · ',
                                                                    )}
                                                            </p>
                                                        ) : null}
                                                    </td>
                                                    {CATALOGUE_ZONES.map(
                                                        (zone) => {
                                                            const price =
                                                                rules.find(
                                                                    (rule) =>
                                                                        rule.scope ===
                                                                        zone.code,
                                                                )
                                                                    ?.amount_fcfa ??
                                                                null;

                                                            return (
                                                                <td
                                                                    key={
                                                                        zone.code
                                                                    }
                                                                >
                                                                    {editingDisabled ? (
                                                                        <span className="font-mono font-bold whitespace-nowrap">
                                                                            {price ===
                                                                            null
                                                                                ? '—'
                                                                                : formatMoney(
                                                                                      price,
                                                                                  )}
                                                                        </span>
                                                                    ) : (
                                                                        <CellInput
                                                                            aria-label={`Prix TTC ${item.label}, ${zone.label} (FCFA)`}
                                                                            disabled={
                                                                                !item.active
                                                                            }
                                                                            min="0"
                                                                            max="1000000000"
                                                                            step="1"
                                                                            width={
                                                                                81
                                                                            }
                                                                            placeholder="—"
                                                                            value={
                                                                                price ===
                                                                                null
                                                                                    ? ''
                                                                                    : String(
                                                                                          price,
                                                                                      )
                                                                            }
                                                                            onCommit={(
                                                                                value,
                                                                            ) =>
                                                                                setCataloguePrice(
                                                                                    item.code,
                                                                                    zone.code,
                                                                                    value,
                                                                                )
                                                                            }
                                                                        />
                                                                    )}
                                                                </td>
                                                            );
                                                        },
                                                    )}
                                                    <td>
                                                        {!item.active ? (
                                                            <span className="pt-badge pt-badge-muted">
                                                                Archivé
                                                            </span>
                                                        ) : priced ? (
                                                            <span className="pt-badge pt-badge-emerald">
                                                                Tarif renseigné
                                                            </span>
                                                        ) : (
                                                            <span className="pt-badge pt-badge-amber">
                                                                Devis dédié
                                                            </span>
                                                        )}
                                                    </td>
                                                    <td className="text-right">
                                                        <ParcelButton
                                                            variant="ghost"
                                                            size="sm"
                                                            aria-label={`Retirer ${item.label}`}
                                                            disabled={
                                                                editingDisabled ||
                                                                !item.active ||
                                                                catalogueSaving
                                                            }
                                                            onClick={() =>
                                                                setItemToArchive(
                                                                    item,
                                                                )
                                                            }
                                                        >
                                                            <Archive className="size-3.5" />{' '}
                                                            Retirer
                                                        </ParcelButton>
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>

                            {!editingDisabled ? (
                                <form
                                    onSubmit={(event) =>
                                        void addCatalogueItem(event)
                                    }
                                    className="pt-inline-form"
                                >
                                    <p className="text-brand-ink flex items-center gap-2 text-[13px] font-bold">
                                        <Plus className="size-4" /> Ajouter un
                                        article
                                    </p>
                                    <div className="pt-inline-form-grid">
                                        <div className="pt-field">
                                            <label htmlFor="pt-item-code">
                                                <Package className="mr-1 inline size-3.5" />
                                                Code{' '}
                                                <span className="text-destructive">
                                                    *
                                                </span>
                                            </label>
                                            <input
                                                id="pt-item-code"
                                                name="code"
                                                className="pt-control font-mono"
                                                placeholder="Ex. PIANO"
                                                required
                                                maxLength={32}
                                                pattern="[A-Za-z][A-Za-z0-9\-]*"
                                                disabled={catalogueSaving}
                                            />
                                        </div>
                                        <div className="pt-field">
                                            <label htmlFor="pt-item-label">
                                                <PencilLine className="mr-1 inline size-3.5" />
                                                Désignation{' '}
                                                <span className="text-destructive">
                                                    *
                                                </span>
                                            </label>
                                            <input
                                                id="pt-item-label"
                                                name="label"
                                                className="pt-control"
                                                placeholder="Ex. Piano droit"
                                                required
                                                minLength={2}
                                                maxLength={120}
                                                disabled={catalogueSaving}
                                            />
                                        </div>
                                        <div className="pt-field">
                                            <label htmlFor="pt-item-family">
                                                <Package className="mr-1 inline size-3.5" />
                                                Famille
                                            </label>
                                            <input
                                                id="pt-item-family"
                                                name="family"
                                                className="pt-control"
                                                placeholder="Ex. Mobilier"
                                                maxLength={40}
                                                disabled={catalogueSaving}
                                            />
                                        </div>
                                        <ParcelButton
                                            type="submit"
                                            variant="primary"
                                            size="sm"
                                            disabled={catalogueSaving}
                                        >
                                            {catalogueSaving ? (
                                                <Loader2 className="size-3.5 animate-spin" />
                                            ) : (
                                                <Plus className="size-3.5" />
                                            )}{' '}
                                            Ajouter
                                        </ParcelButton>
                                    </div>
                                    <details>
                                        <summary className="w-fit cursor-pointer text-xs font-semibold text-muted-foreground">
                                            Conditions de prise en charge
                                        </summary>
                                        <div className="mt-3 flex flex-wrap items-end gap-x-4 gap-y-2">
                                            <div className="pt-field min-w-48 flex-1">
                                                <label htmlFor="pt-item-handling">
                                                    <Info className="mr-1 inline size-3.5" />
                                                    Consigne de manutention
                                                </label>
                                                <input
                                                    id="pt-item-handling"
                                                    name="handling_label"
                                                    className="pt-control"
                                                    maxLength={160}
                                                    disabled={catalogueSaving}
                                                />
                                            </div>
                                            <label className="flex items-center gap-1.5 py-2 text-xs font-medium">
                                                <FileText className="size-3.5" />
                                                <input
                                                    name="registration"
                                                    type="checkbox"
                                                    disabled={catalogueSaving}
                                                />
                                                Carte grise requise
                                            </label>
                                            <label className="flex items-center gap-1.5 py-2 text-xs font-medium">
                                                <ShieldAlert className="size-3.5" />
                                                <input
                                                    name="fuel"
                                                    type="checkbox"
                                                    disabled={catalogueSaving}
                                                />
                                                Vidange requise
                                            </label>
                                        </div>
                                    </details>
                                </form>
                            ) : null}

                            <Dialog
                                open={itemToArchive !== null}
                                onOpenChange={(open) => {
                                    if (!open && !catalogueSaving) {
                                        setItemToArchive(null);
                                    }
                                }}
                            >
                                <DialogContent>
                                    <DialogHeader>
                                        <DialogTitle>
                                            Retirer l’article du catalogue ?
                                        </DialogTitle>
                                        <DialogDescription>
                                            « {itemToArchive?.label} » sera
                                            retiré des nouvelles ventes. Les
                                            tarifs des versions publiées restent
                                            dans l’historique.
                                        </DialogDescription>
                                    </DialogHeader>
                                    <DialogFooter>
                                        <ParcelButton
                                            variant="ghost"
                                            disabled={catalogueSaving}
                                            onClick={() =>
                                                setItemToArchive(null)
                                            }
                                        >
                                            Annuler
                                        </ParcelButton>
                                        <ParcelButton
                                            variant="danger"
                                            disabled={
                                                catalogueSaving ||
                                                itemToArchive === null
                                            }
                                            onClick={() => {
                                                if (itemToArchive !== null) {
                                                    void archiveCatalogueItem(
                                                        itemToArchive,
                                                    );
                                                }
                                            }}
                                        >
                                            {catalogueSaving ? (
                                                <Loader2 className="size-3.5 animate-spin" />
                                            ) : (
                                                <Archive className="size-3.5" />
                                            )}{' '}
                                            Retirer
                                        </ParcelButton>
                                    </DialogFooter>
                                </DialogContent>
                            </Dialog>
                        </div>
                    ) : null}

                    {activeTab === 'value_surcharge' ? (
                        <div
                            className="pt-editor-body"
                            role="tabpanel"
                            aria-label="Majoration sur valeur déclarée"
                        >
                            <div className="pt-section-head">
                                <div>
                                    <h3>
                                        Majoration sur valeur déclarée : taux,
                                        plancher &amp; plafond
                                    </h3>
                                    <p>
                                        Le taux proposé s’applique par défaut.
                                        L’agent peut le baisser jusqu’au
                                        plancher configuré; une baisse sous ce
                                        seuil ou une hausse au-dessus du taux
                                        proposé demande l’accord du Responsable
                                        d’Agence. Le plafond réseau ne peut pas
                                        être dépassé, même avec cet accord.
                                    </p>
                                </div>
                                <ParcelButton
                                    variant="ghost"
                                    size="sm"
                                    disabled={editingDisabled}
                                    onClick={() => addRule('value_surcharge')}
                                >
                                    <Plus className="size-3.5" /> Ajouter une
                                    tranche
                                </ParcelButton>
                            </div>

                            {uncalibratedValueTiers > 0 ? (
                                <div
                                    className="pt-callout pt-callout-amber"
                                    role="alert"
                                >
                                    <AlertTriangle className="pt-callout-icon size-4" />
                                    <div className="grid gap-2">
                                        <strong>
                                            {uncalibratedValueTiers === 1
                                                ? 'Une tranche de valeur reste incomplète. Publication impossible :'
                                                : `${uncalibratedValueTiers} tranches de valeur restent incomplètes. Publication impossible :`}
                                        </strong>
                                        <ul className="list-disc space-y-1 pl-4">
                                            {incompleteValueTierDetails.map(
                                                (detail) => (
                                                    <li key={detail}>
                                                        {detail}
                                                    </li>
                                                ),
                                            )}
                                        </ul>
                                        <p>
                                            Renseignez les champs indiqués.
                                            Entrez 0 % si cette tranche ne doit
                                            pas appliquer de majoration. Un
                                            champ vide signifie que la règle
                                            reste à définir, ce n’est pas un
                                            taux de 0 %.
                                        </p>
                                    </div>
                                </div>
                            ) : (
                                <div className="pt-callout pt-callout-blue">
                                    <Info className="pt-callout-icon size-4" />
                                    <div>
                                        Les trois taux sont renseignés pour
                                        chaque tranche. Vérifiez aussi les
                                        tranches de poids, les zones et les
                                        provisions douanières avant de publier.
                                    </div>
                                </div>
                            )}

                            <div className="pt-table-wrap">
                                <table className="pt-table">
                                    <thead>
                                        <tr>
                                            <th>Tranche (FCFA)</th>
                                            <th>Proposé (%)</th>
                                            <th>Plancher (%)</th>
                                            <th>Plafond (%)</th>
                                            <th>Statut</th>
                                            <th className="text-right">
                                                Action
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {draft.rules.value_surcharge.map(
                                            (rule, index) => {
                                                const hasNull =
                                                    rule.basis_points ===
                                                        null ||
                                                    rule.minimum_basis_points ===
                                                        null ||
                                                    rule.maximum_basis_points ===
                                                        null;
                                                const matched =
                                                    matchedValueTier === rule;

                                                return (
                                                    <tr
                                                        key={`value-${index}`}
                                                        className={cn(
                                                            hasNull &&
                                                                'is-row-uncalibrated',
                                                            matched &&
                                                                'is-row-highlighted',
                                                        )}
                                                    >
                                                        <td className="min-w-[158px]">
                                                            <div className="flex items-center gap-1">
                                                                <CellInput
                                                                    aria-label={`Valeur min tranche ${index + 1}`}
                                                                    step="10000"
                                                                    min="0"
                                                                    max="1000000000"
                                                                    width={74}
                                                                    disabled={
                                                                        editingDisabled
                                                                    }
                                                                    value={
                                                                        rule.from_value_fcfa ===
                                                                        null
                                                                            ? ''
                                                                            : String(
                                                                                  rule.from_value_fcfa,
                                                                              )
                                                                    }
                                                                    onCommit={(
                                                                        raw,
                                                                    ) =>
                                                                        updateRule(
                                                                            'value_surcharge',
                                                                            index,
                                                                            {
                                                                                from_value_fcfa:
                                                                                    parseNumber(
                                                                                        raw,
                                                                                    ),
                                                                            },
                                                                        )
                                                                    }
                                                                />
                                                                <span
                                                                    aria-hidden="true"
                                                                    className="text-[11px] text-muted-foreground"
                                                                >
                                                                    –
                                                                </span>
                                                                <CellInput
                                                                    aria-label={`Valeur max tranche ${index + 1}`}
                                                                    step="10000"
                                                                    min="0"
                                                                    max="1000000000"
                                                                    width={82}
                                                                    placeholder="Sans limite"
                                                                    disabled={
                                                                        editingDisabled
                                                                    }
                                                                    value={
                                                                        rule.to_value_fcfa ===
                                                                        null
                                                                            ? ''
                                                                            : String(
                                                                                  rule.to_value_fcfa,
                                                                              )
                                                                    }
                                                                    onCommit={(
                                                                        raw,
                                                                    ) =>
                                                                        updateRule(
                                                                            'value_surcharge',
                                                                            index,
                                                                            {
                                                                                to_value_fcfa:
                                                                                    parseNumber(
                                                                                        raw,
                                                                                    ),
                                                                            },
                                                                        )
                                                                    }
                                                                />
                                                            </div>
                                                            <CellInput
                                                                kind="text"
                                                                aria-label={`Note tranche ${index + 1}`}
                                                                placeholder="Note de décision"
                                                                disabled={
                                                                    editingDisabled
                                                                }
                                                                value={
                                                                    rule.notes ??
                                                                    ''
                                                                }
                                                                onCommit={(
                                                                    raw,
                                                                ) =>
                                                                    updateRule(
                                                                        'value_surcharge',
                                                                        index,
                                                                        {
                                                                            notes:
                                                                                raw.trim() ===
                                                                                ''
                                                                                    ? null
                                                                                    : raw.trim(),
                                                                        },
                                                                    )
                                                                }
                                                            />
                                                            {matched ? (
                                                                <span className="pt-badge pt-badge-gold-solid mt-1">
                                                                    Tranche
                                                                    simulée
                                                                </span>
                                                            ) : null}
                                                        </td>
                                                        <td>
                                                            <RateCell
                                                                aria-label={`Taux proposé tranche ${index + 1}`}
                                                                disabled={
                                                                    editingDisabled
                                                                }
                                                                value={
                                                                    rule.basis_points
                                                                }
                                                                onCommit={(
                                                                    raw,
                                                                ) =>
                                                                    updateRule(
                                                                        'value_surcharge',
                                                                        index,
                                                                        {
                                                                            basis_points:
                                                                                raw,
                                                                        },
                                                                    )
                                                                }
                                                            />
                                                        </td>
                                                        <td>
                                                            <RateCell
                                                                aria-label={`Plancher tranche ${index + 1}`}
                                                                disabled={
                                                                    editingDisabled
                                                                }
                                                                value={
                                                                    rule.minimum_basis_points
                                                                }
                                                                onCommit={(
                                                                    raw,
                                                                ) =>
                                                                    updateRule(
                                                                        'value_surcharge',
                                                                        index,
                                                                        {
                                                                            minimum_basis_points:
                                                                                raw,
                                                                        },
                                                                    )
                                                                }
                                                            />
                                                        </td>
                                                        <td>
                                                            <RateCell
                                                                aria-label={`Plafond tranche ${index + 1}`}
                                                                disabled={
                                                                    editingDisabled
                                                                }
                                                                value={
                                                                    rule.maximum_basis_points
                                                                }
                                                                onCommit={(
                                                                    raw,
                                                                ) =>
                                                                    updateRule(
                                                                        'value_surcharge',
                                                                        index,
                                                                        {
                                                                            maximum_basis_points:
                                                                                raw,
                                                                        },
                                                                    )
                                                                }
                                                            />
                                                        </td>
                                                        <td>
                                                            {hasNull ? (
                                                                <span className="pt-badge pt-badge-amber">
                                                                    <AlertTriangle className="size-2.5" />
                                                                    À compléter
                                                                </span>
                                                            ) : rule.basis_points ===
                                                              0 ? (
                                                                <span className="pt-badge pt-badge-muted">
                                                                    Sans
                                                                    majoration
                                                                </span>
                                                            ) : (
                                                                <span className="pt-badge pt-badge-emerald">
                                                                    <CheckCircle2 className="size-2.5" />
                                                                    Complète
                                                                </span>
                                                            )}
                                                        </td>
                                                        <td className="text-right">
                                                            <button
                                                                type="button"
                                                                className="btn btn-danger-ghost btn-sm"
                                                                style={{
                                                                    padding:
                                                                        '0 7px',
                                                                }}
                                                                disabled={
                                                                    editingDisabled ||
                                                                    draft.rules
                                                                        .value_surcharge
                                                                        .length <=
                                                                        1
                                                                }
                                                                aria-label={`Supprimer la tranche de valeur ${index + 1}`}
                                                                title="Supprimer cette tranche"
                                                                onClick={() =>
                                                                    removeRule(
                                                                        'value_surcharge',
                                                                        index,
                                                                    )
                                                                }
                                                            >
                                                                <Trash2 className="size-3.5" />
                                                            </button>
                                                        </td>
                                                    </tr>
                                                );
                                            },
                                        )}
                                    </tbody>
                                </table>
                            </div>

                            <div
                                className="pt-rules-legend"
                                aria-label="Règles de délégation"
                            >
                                <div className="pt-rule-tile">
                                    <strong>
                                        <span className="pt-badge pt-badge-blue">
                                            Plancher → Proposé
                                        </span>
                                        Délégation guichet
                                    </strong>
                                    <span>
                                        L’agent peut réduire la majoration
                                        jusqu’au plancher configuré, avec saisie
                                        d’un motif enregistré.
                                    </span>
                                </div>
                                <div className="pt-rule-tile">
                                    <strong>
                                        <span className="pt-badge pt-badge-amber">
                                            Sous plancher / &gt; Proposé
                                        </span>
                                        Accord Responsable d’Agence
                                    </strong>
                                    <span>
                                        Exige une validation explicite. Si le
                                        responsable approuve sa propre demande,
                                        l’auto-validation est tracée.
                                    </span>
                                </div>
                                <div className="pt-rule-tile">
                                    <strong>
                                        <span className="pt-badge pt-badge-destructive">
                                            &gt; Plafond réseau
                                        </span>
                                        Limite absolue
                                    </strong>
                                    <span>
                                        Le plafond réseau s’impose aussi au
                                        Responsable d’Agence : aucun dépassement
                                        confirmable.
                                    </span>
                                </div>
                                <div className="pt-rule-tile">
                                    <strong>
                                        <span className="pt-badge pt-badge-amber">
                                            Non renseigné
                                        </span>
                                        Blocage de publication
                                    </strong>
                                    <span>
                                        Un champ vide signifie que la règle
                                        n’est pas encore définie, pas que son
                                        taux est de 0 %. Renseignez le taux
                                        proposé, le plancher et le plafond pour
                                        chaque tranche avant publication.
                                    </span>
                                </div>
                            </div>
                        </div>
                    ) : null}

                    {activeTab === 'customs_provision' ? (
                        <div
                            className="pt-editor-body"
                            role="tabpanel"
                            aria-label="Provision douane par catégorie"
                        >
                            <div className="pt-section-head">
                                <div>
                                    <h3>
                                        Provision douane transfrontalière par
                                        catégorie
                                    </h3>
                                    <p>
                                        Pourcentage appliqué sur la valeur
                                        déclarée uniquement pour les liaisons
                                        internationales. Par exemple, une
                                        provision de 15 % sur une valeur
                                        déclarée de 100 000 FCFA représente 15
                                        000 FCFA. Le national n’applique aucune
                                        provision douanière.
                                    </p>
                                </div>
                            </div>

                            <div className="pt-callout pt-callout-blue">
                                <Info className="pt-callout-icon size-4" />
                                <div>
                                    <strong>Catégories de biens :</strong>{' '}
                                    choisissez la catégorie correspondant aux
                                    biens déclarés. Pour un colis mixte ou un
                                    doute entre deux catégories, appliquez le
                                    taux le plus élevé à toute la valeur
                                    déclarée. Une catégorie retirée reste
                                    disponible dans les anciennes grilles.
                                </div>
                            </div>

                            <div className="pt-table-wrap">
                                <table className="pt-table">
                                    <thead>
                                        <tr>
                                            <th>Catégorie</th>
                                            <th>Code</th>
                                            <th>Taux provision (%)</th>
                                            <th>Statut</th>
                                            <th className="text-right">
                                                Action
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {categories.length === 0 ? (
                                            <tr>
                                                <td
                                                    colSpan={5}
                                                    className="text-center text-muted-foreground"
                                                >
                                                    Ajoutez une catégorie avec
                                                    son taux de provision dans
                                                    le formulaire ci-dessous.
                                                </td>
                                            </tr>
                                        ) : null}
                                        {categories.map((category) => {
                                            const ruleIndex =
                                                draft.rules.customs_provision.findIndex(
                                                    (rule) =>
                                                        rule.scope ===
                                                        category.code,
                                                );
                                            const rule =
                                                ruleIndex >= 0
                                                    ? draft.rules
                                                          .customs_provision[
                                                          ruleIndex
                                                      ]
                                                    : emptyRule(
                                                          'customs_provision',
                                                          category.code,
                                                      );
                                            const matched =
                                                simulation.category ===
                                                category.code;
                                            const uncalibrated =
                                                rule.basis_points === null;

                                            return (
                                                <tr
                                                    key={category.uuid}
                                                    className={cn(
                                                        uncalibrated &&
                                                            'is-row-uncalibrated',
                                                        matched &&
                                                            'is-row-highlighted',
                                                    )}
                                                >
                                                    <td>
                                                        <strong className="text-brand-ink block">
                                                            {category.label}
                                                        </strong>
                                                        {matched ? (
                                                            <div>
                                                                <span className="pt-badge pt-badge-gold-solid mt-1">
                                                                    Catégorie
                                                                    simulée
                                                                </span>
                                                            </div>
                                                        ) : null}
                                                    </td>
                                                    <td className="font-mono">
                                                        {category.code}
                                                    </td>
                                                    <td>
                                                        <RateCell
                                                            aria-label={`Taux douane ${category.label}`}
                                                            disabled={
                                                                editingDisabled
                                                            }
                                                            value={
                                                                rule.basis_points
                                                            }
                                                            onCommit={(
                                                                value,
                                                            ) =>
                                                                ruleIndex < 0
                                                                    ? setDraft(
                                                                          (
                                                                              current,
                                                                          ) =>
                                                                              current ===
                                                                              null
                                                                                  ? current
                                                                                  : {
                                                                                        ...current,
                                                                                        rules: {
                                                                                            ...current.rules,
                                                                                            customs_provision:
                                                                                                [
                                                                                                    ...current
                                                                                                        .rules
                                                                                                        .customs_provision,
                                                                                                    {
                                                                                                        ...rule,
                                                                                                        basis_points:
                                                                                                            value,
                                                                                                    },
                                                                                                ],
                                                                                        },
                                                                                    },
                                                                      )
                                                                    : updateRule(
                                                                          'customs_provision',
                                                                          ruleIndex,
                                                                          {
                                                                              basis_points:
                                                                                  value,
                                                                          },
                                                                      )
                                                            }
                                                        />
                                                    </td>
                                                    <td>
                                                        {!category.active ? (
                                                            <span className="pt-badge pt-badge-muted">
                                                                Archivée
                                                            </span>
                                                        ) : uncalibrated ? (
                                                            <span className="pt-badge pt-badge-amber">
                                                                Non renseigné
                                                            </span>
                                                        ) : (
                                                            <span className="pt-badge pt-badge-emerald">
                                                                Renseigné
                                                            </span>
                                                        )}
                                                    </td>
                                                    <td className="text-right">
                                                        <ParcelButton
                                                            variant="ghost"
                                                            size="sm"
                                                            disabled={
                                                                editingDisabled ||
                                                                !category.active
                                                            }
                                                            onClick={() =>
                                                                void archiveCategory(
                                                                    category.code,
                                                                )
                                                            }
                                                        >
                                                            <Archive className="size-3.5" />{' '}
                                                            Retirer
                                                        </ParcelButton>
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>

                            <form
                                onSubmit={(event) => void addCategory(event)}
                                className="pt-inline-form"
                            >
                                <p className="text-brand-ink flex items-center gap-2 text-[13px] font-bold">
                                    <Plus className="size-4" /> Ajouter une
                                    catégorie
                                </p>
                                <div className="pt-inline-form-grid">
                                    <div className="pt-field">
                                        <label htmlFor="pt-cat-code">
                                            Code
                                        </label>
                                        <input
                                            id="pt-cat-code"
                                            required
                                            pattern="[a-z][a-z0-9_]*"
                                            maxLength={32}
                                            placeholder="ex. textile"
                                            className="pt-control font-mono"
                                            value={categoryForm.code}
                                            disabled={
                                                editingDisabled ||
                                                categorySaving
                                            }
                                            onChange={(event) =>
                                                setCategoryForm({
                                                    ...categoryForm,
                                                    code: event.target.value
                                                        .toLowerCase()
                                                        .replace(
                                                            /[^a-z0-9_]/g,
                                                            '',
                                                        ),
                                                })
                                            }
                                        />
                                    </div>
                                    <div className="pt-field">
                                        <label htmlFor="pt-cat-label">
                                            Libellé
                                        </label>
                                        <input
                                            id="pt-cat-label"
                                            required
                                            minLength={2}
                                            maxLength={100}
                                            placeholder="Ex. Textiles"
                                            className="pt-control"
                                            value={categoryForm.label}
                                            disabled={
                                                editingDisabled ||
                                                categorySaving
                                            }
                                            onChange={(event) =>
                                                setCategoryForm({
                                                    ...categoryForm,
                                                    label: event.target.value,
                                                })
                                            }
                                        />
                                    </div>
                                    <div className="pt-field">
                                        <label htmlFor="pt-cat-rate">
                                            Provision (%)
                                        </label>
                                        <input
                                            id="pt-cat-rate"
                                            required
                                            type="number"
                                            min={0}
                                            max={100}
                                            step="0.01"
                                            placeholder="Ex. 15"
                                            className="pt-control font-mono"
                                            value={categoryForm.rate}
                                            disabled={
                                                editingDisabled ||
                                                categorySaving
                                            }
                                            onChange={(event) =>
                                                setCategoryForm({
                                                    ...categoryForm,
                                                    rate: event.target.value,
                                                })
                                            }
                                        />
                                    </div>
                                    <ParcelButton
                                        type="submit"
                                        variant="primary"
                                        size="sm"
                                        disabled={
                                            editingDisabled ||
                                            categorySaving ||
                                            categoryForm.code.trim() === '' ||
                                            categoryForm.label.trim() === '' ||
                                            categoryForm.rate === ''
                                        }
                                    >
                                        {categorySaving ? (
                                            <Loader2 className="size-3.5 animate-spin" />
                                        ) : (
                                            <Plus className="size-3.5" />
                                        )}{' '}
                                        Ajouter
                                    </ParcelButton>
                                </div>
                            </form>
                        </div>
                    ) : null}
                </section>

                <aside
                    className="pt-simulator-column"
                    aria-label="Simulateur tarifaire en temps réel"
                >
                    <div className="pt-panel-card">
                        <div className="pt-sim-head">
                            <div>
                                <span className="kicker">Moteur indicatif</span>
                                <h3>Simulateur en temps réel</h3>
                                <p>
                                    Calcul instantané par le serveur sur la
                                    grille sélectionnée, sans écriture en
                                    caisse.
                                </p>
                            </div>
                            <span className="pt-badge pt-badge-gold-solid font-mono">
                                Version {selected.version_number}
                            </span>
                        </div>

                        <div className="pt-sim-body">
                            <div>
                                <div className="mb-[7px] text-[10px] font-black tracking-[0.1em] text-muted-foreground uppercase">
                                    Scénarios de vérification rapide
                                </div>
                                <div
                                    className="pt-scenario-bar"
                                    role="group"
                                    aria-label="Scénarios de simulation"
                                >
                                    {scenarios.map((scenario) => (
                                        <button
                                            key={scenario.id}
                                            type="button"
                                            className={cn(
                                                'pt-scenario-chip',
                                                activeScenario ===
                                                    scenario.id && 'is-active',
                                            )}
                                            onClick={() =>
                                                applyScenario(scenario.id)
                                            }
                                        >
                                            {scenario.label}
                                        </button>
                                    ))}
                                </div>
                            </div>

                            <div className="pt-sim-form">
                                <SimField
                                    full
                                    label="Mode de tarification"
                                    htmlFor="sim-format"
                                >
                                    <select
                                        id="sim-format"
                                        className="pt-control"
                                        value={
                                            simulation.outOfGauge
                                                ? 'out-of-gauge'
                                                : 'standard'
                                        }
                                        onChange={(event) =>
                                            setSim({
                                                outOfGauge:
                                                    event.target.value ===
                                                    'out-of-gauge',
                                            })
                                        }
                                    >
                                        <option value="standard">
                                            Standard · Au poids
                                        </option>
                                        <option value="out-of-gauge">
                                            Hors gabarit · À la pièce
                                        </option>
                                    </select>
                                </SimField>
                                {!simulation.outOfGauge ? (
                                    <SimField
                                        label="Poids mesuré"
                                        hint="(kg)"
                                        htmlFor="sim-weight"
                                    >
                                        <input
                                            id="sim-weight"
                                            type="number"
                                            step="0.1"
                                            min="0"
                                            placeholder="Ex. 10"
                                            className={cn(
                                                'pt-control font-mono',
                                                (simulation.weight === '' ||
                                                    Number(simulation.weight) <=
                                                        0) &&
                                                    'is-invalid',
                                            )}
                                            value={simulation.weight}
                                            onChange={(event) =>
                                                setSim({
                                                    weight: event.target.value,
                                                })
                                            }
                                        />
                                    </SimField>
                                ) : null}
                                <SimField
                                    label="Bande de distance"
                                    hint="Corridor"
                                    htmlFor="sim-zone"
                                >
                                    <select
                                        id="sim-zone"
                                        className="pt-control"
                                        value={simulation.zone}
                                        onChange={(event) =>
                                            setSim({
                                                zone: event.target.value,
                                            })
                                        }
                                    >
                                        <option value="national">
                                            National (même pays)
                                        </option>
                                        <option value="A">
                                            Zone A : Proximité
                                        </option>
                                        <option value="B">
                                            Zone B : Médiane
                                        </option>
                                        <option value="C">
                                            Zone C : Longue distance
                                        </option>
                                    </select>
                                </SimField>
                                {simulation.outOfGauge ? (
                                    <SimField
                                        full
                                        label="Articles du lot"
                                        htmlFor="sim-add-item"
                                    >
                                        <div className="grid gap-2">
                                            {simulation.items.map(
                                                (item, index) => {
                                                    const label =
                                                        catalogueItems.find(
                                                            (entry) =>
                                                                entry.code ===
                                                                item.code,
                                                        )?.label ?? item.code;

                                                    return (
                                                        <div
                                                            key={item.code}
                                                            className="flex items-center gap-2"
                                                        >
                                                            <span className="flex-1 text-xs font-semibold">
                                                                {label}
                                                            </span>
                                                            <CellInput
                                                                aria-label={`Quantité pour ${label}`}
                                                                min="1"
                                                                max="99"
                                                                step="1"
                                                                width={64}
                                                                value={String(
                                                                    item.quantity,
                                                                )}
                                                                onCommit={(
                                                                    raw,
                                                                ) => {
                                                                    const quantity =
                                                                        Number(
                                                                            raw,
                                                                        );

                                                                    if (
                                                                        Number.isInteger(
                                                                            quantity,
                                                                        ) &&
                                                                        quantity >=
                                                                            1 &&
                                                                        quantity <=
                                                                            99
                                                                    ) {
                                                                        setSim({
                                                                            items: simulation.items.map(
                                                                                (
                                                                                    entry,
                                                                                    cursor,
                                                                                ) =>
                                                                                    cursor ===
                                                                                    index
                                                                                        ? {
                                                                                              ...entry,
                                                                                              quantity,
                                                                                          }
                                                                                        : entry,
                                                                            ),
                                                                        });
                                                                    }
                                                                }}
                                                            />
                                                            <ParcelButton
                                                                size="sm"
                                                                aria-label={`Retirer ${label} de la simulation`}
                                                                onClick={() =>
                                                                    setSim({
                                                                        items: simulation.items.filter(
                                                                            (
                                                                                entry,
                                                                            ) =>
                                                                                entry.code !==
                                                                                item.code,
                                                                        ),
                                                                    })
                                                                }
                                                            >
                                                                <X className="size-3.5" />
                                                            </ParcelButton>
                                                        </div>
                                                    );
                                                },
                                            )}
                                            <select
                                                id="sim-add-item"
                                                className="pt-control"
                                                value=""
                                                disabled={
                                                    simulation.items.length >=
                                                        20 ||
                                                    catalogueItems.length === 0
                                                }
                                                onChange={(event) =>
                                                    setSim({
                                                        items: [
                                                            ...simulation.items,
                                                            {
                                                                code: event
                                                                    .target
                                                                    .value,
                                                                quantity: 1,
                                                            },
                                                        ],
                                                    })
                                                }
                                            >
                                                <option value="" disabled>
                                                    Ajouter un article…
                                                </option>
                                                {catalogueItems
                                                    .filter(
                                                        (item) =>
                                                            !simulation.items.some(
                                                                (entry) =>
                                                                    entry.code ===
                                                                    item.code,
                                                            ),
                                                    )
                                                    .map((item) => (
                                                        <option
                                                            key={item.code}
                                                            value={item.code}
                                                        >
                                                            {item.label}
                                                        </option>
                                                    ))}
                                            </select>
                                        </div>
                                    </SimField>
                                ) : null}
                                <SimField
                                    full
                                    label="Catégorie de marchandise"
                                    hint="Assiette douane"
                                    htmlFor="sim-category"
                                >
                                    <select
                                        id="sim-category"
                                        className={cn(
                                            'pt-control',
                                            simulation.zone !== 'national' &&
                                                declaredValueNumber > 0 &&
                                                simulation.category === '' &&
                                                'is-invalid',
                                        )}
                                        value={simulation.category}
                                        onChange={(event) =>
                                            setSim({
                                                category: event.target.value,
                                            })
                                        }
                                    >
                                        <option value="">
                                            Sélectionner une catégorie…
                                        </option>
                                        {categories.map((category) => (
                                            <option
                                                key={category.uuid}
                                                value={category.code}
                                            >
                                                {category.label}
                                                {!category.active
                                                    ? ' (archivée)'
                                                    : ''}
                                            </option>
                                        ))}
                                    </select>
                                </SimField>
                                <SimField
                                    full
                                    label="Valeur déclarée"
                                    hint="(FCFA)"
                                    htmlFor="sim-value"
                                >
                                    <input
                                        id="sim-value"
                                        type="number"
                                        step="1000"
                                        min="0"
                                        placeholder="Ex. 200000"
                                        className={cn(
                                            'pt-control font-mono',
                                            (simulation.declaredValue === '' ||
                                                Number(
                                                    simulation.declaredValue,
                                                ) < 0) &&
                                                'is-invalid',
                                        )}
                                        value={simulation.declaredValue}
                                        onChange={(event) =>
                                            setSim({
                                                declaredValue:
                                                    event.target.value,
                                            })
                                        }
                                    />
                                </SimField>
                                {declaredValueNumber > 0 ? (
                                    <SimField
                                        full
                                        label="Ajustement facultatif : taux de majoration (%)"
                                        htmlFor="sim-adjustment"
                                        hint={
                                            matchedValueTier
                                                ? `Taux proposé : ${formatRateLabel(matchedValueTier.basis_points)} · Plancher : ${formatRateLabel(matchedValueTier.minimum_basis_points)} · Plafond : ${formatRateLabel(matchedValueTier.maximum_basis_points)}`
                                                : 'Tranche de valeur non résolue'
                                        }
                                    >
                                        <div className="pt-adjustment-row">
                                            <input
                                                id="sim-adjustment"
                                                type="number"
                                                step="0.1"
                                                min="0"
                                                placeholder="Vide = taux proposé"
                                                className="pt-control font-mono"
                                                value={simulation.rate}
                                                onChange={(event) =>
                                                    setSim({
                                                        rate: event.target
                                                            .value,
                                                    })
                                                }
                                            />
                                            <ParcelButton
                                                variant="ghost"
                                                size="sm"
                                                title="Revenir au taux proposé par la tranche"
                                                onClick={() =>
                                                    setSim({ rate: '' })
                                                }
                                            >
                                                Taux proposé
                                            </ParcelButton>
                                        </div>
                                    </SimField>
                                ) : null}
                            </div>

                            <SimStatus
                                failed={simulationFailed}
                                result={result}
                            />

                            {result !== null &&
                            result.status !== 'incomplete' &&
                            result.total !== undefined ? (
                                <div className="pt-breakdown">
                                    <div className="pt-breakdown-meta">
                                        <span className="pt-badge pt-badge-navy">
                                            {simulation.zone === 'national'
                                                ? 'National (même pays)'
                                                : (ZONE_META[simulation.zone]
                                                      ?.label ??
                                                  `Zone ${simulation.zone}`)}
                                        </span>
                                        <span className="pt-badge pt-badge-blue">
                                            Taux appliqué :{' '}
                                            {formatRateLabel(
                                                result.rates
                                                    ?.value_applied_basis_points,
                                            )}
                                        </span>
                                        <span className="pt-badge pt-badge-muted">
                                            Simulation indicative
                                        </span>
                                    </div>
                                    <div className="pt-breakdown-lines">
                                        <div className="pt-breakdown-line">
                                            <div>
                                                {simulation.outOfGauge ? (
                                                    <>
                                                        <strong>
                                                            1. Transport et
                                                            manutention à la
                                                            pièce
                                                        </strong>
                                                        {result.out_of_gauge_items?.map(
                                                            (item) => (
                                                                <small
                                                                    key={
                                                                        item.code
                                                                    }
                                                                >
                                                                    {catalogueItems.find(
                                                                        (
                                                                            entry,
                                                                        ) =>
                                                                            entry.code ===
                                                                            item.code,
                                                                    )?.label ??
                                                                        item.code}
                                                                    {' · '}
                                                                    {
                                                                        item.quantity
                                                                    }{' '}
                                                                    ×{' '}
                                                                    {formatFcfa(
                                                                        item.unit_price_fcfa,
                                                                    )}
                                                                    {' = '}
                                                                    {formatFcfa(
                                                                        item.total_fcfa,
                                                                    )}
                                                                </small>
                                                            ),
                                                        )}
                                                    </>
                                                ) : (
                                                    <>
                                                        <strong>
                                                            1. Transport (
                                                            {simulation.weight ||
                                                                '0'}{' '}
                                                            kg)
                                                        </strong>
                                                        <small>
                                                            Base nationale{' '}
                                                            {formatFcfa(
                                                                matchedWeightTier?.amount_fcfa,
                                                            )}{' '}
                                                            ·{' '}
                                                            {formatMultiplier(
                                                                result.rates
                                                                    ?.zone_multiplier,
                                                            )}
                                                        </small>
                                                    </>
                                                )}
                                            </div>
                                            <span className="pt-breakdown-amount">
                                                {formatFcfa(
                                                    result.components
                                                        ?.transport,
                                                )}
                                            </span>
                                        </div>
                                        <div className="pt-breakdown-line">
                                            <div>
                                                <strong>
                                                    2. Majoration sur valeur
                                                    déclarée
                                                </strong>
                                                <small>
                                                    {formatFcfa(
                                                        declaredValueNumber,
                                                    )}{' '}
                                                    ×{' '}
                                                    {formatRateLabel(
                                                        result.rates
                                                            ?.value_applied_basis_points,
                                                    )}
                                                </small>
                                            </div>
                                            <span className="pt-breakdown-amount">
                                                {formatFcfa(
                                                    result.components
                                                        ?.value_surcharge,
                                                )}
                                            </span>
                                        </div>
                                        <div className="pt-breakdown-line">
                                            <div>
                                                <strong>
                                                    3. Provision douane
                                                    transfrontalière
                                                </strong>
                                                <small>
                                                    {simulation.zone ===
                                                    'national'
                                                        ? 'Envoi national : exonéré de provision'
                                                        : `${formatFcfa(declaredValueNumber)} × ${formatRateLabel(result.rates?.customs_basis_points)}`}
                                                </small>
                                            </div>
                                            <span className="pt-breakdown-amount">
                                                {formatFcfa(
                                                    result.components
                                                        ?.customs_provision,
                                                )}
                                            </span>
                                        </div>
                                    </div>
                                    <div className="pt-breakdown-total">
                                        <div>
                                            <span>
                                                Total indicatif, version{' '}
                                                {selected.version_number}
                                            </span>
                                            <small>
                                                Arrondi au franc supérieur par
                                                composante
                                            </small>
                                        </div>
                                        <strong>
                                            {formatFcfa(result.total)}
                                        </strong>
                                    </div>
                                </div>
                            ) : (
                                <div className="pt-breakdown">
                                    <div className="px-1.5 py-3 text-center text-xs text-muted-foreground">
                                        <strong className="mb-1 block text-foreground">
                                            Décompte indisponible
                                        </strong>
                                        Complétez les données manquantes
                                        ci-dessus pour obtenir les composantes
                                        détaillées.
                                    </div>
                                </div>
                            )}

                            {comparableVersions.length > 0 ? (
                                <div
                                    className="pt-compare-box"
                                    aria-label="Comparaison entre versions"
                                >
                                    <div className="pt-compare-head">
                                        <strong>
                                            <ArrowLeftRight className="size-3.5" />
                                            Comparaison de versions
                                        </strong>
                                        <label
                                            htmlFor="pt-compare-select"
                                            className="sr-only"
                                        >
                                            Version à comparer
                                        </label>
                                        <select
                                            id="pt-compare-select"
                                            className="pt-compare-select"
                                            value={comparisonUuid}
                                            onChange={(event) => {
                                                setComparisonResult(null);
                                                setComparisonUuid(
                                                    event.target.value,
                                                );
                                            }}
                                        >
                                            <option value="">
                                                Aucune comparaison
                                            </option>
                                            {comparableVersions.map(
                                                (version) => (
                                                    <option
                                                        key={version.uuid}
                                                        value={version.uuid}
                                                    >
                                                        vs Version{' '}
                                                        {version.version_number}{' '}
                                                        (
                                                        {statusLabel(
                                                            version,
                                                            now,
                                                            activeVersionUuid,
                                                        )}
                                                        )
                                                    </option>
                                                ),
                                            )}
                                        </select>
                                    </div>
                                    {comparisonUuid !== '' ? (
                                        <div className="overflow-x-auto">
                                            <table className="pt-compare-table">
                                                <thead>
                                                    <tr>
                                                        <th>Composante</th>
                                                        <th>
                                                            Version{' '}
                                                            {comparableVersions.find(
                                                                (version) =>
                                                                    version.uuid ===
                                                                    comparisonUuid,
                                                            )?.version_number ??
                                                                '…'}
                                                        </th>
                                                        <th>
                                                            Version{' '}
                                                            {
                                                                selected.version_number
                                                            }{' '}
                                                            (sel.)
                                                        </th>
                                                        <th>Écart</th>
                                                    </tr>
                                                </thead>
                                                <tbody className="font-mono">
                                                    <CompareRow
                                                        label="Transport"
                                                        current={
                                                            result?.components
                                                                ?.transport
                                                        }
                                                        other={
                                                            comparisonResult
                                                                ?.components
                                                                ?.transport
                                                        }
                                                    />
                                                    <CompareRow
                                                        label="Majoration"
                                                        current={
                                                            result?.components
                                                                ?.value_surcharge
                                                        }
                                                        other={
                                                            comparisonResult
                                                                ?.components
                                                                ?.value_surcharge
                                                        }
                                                    />
                                                    <CompareRow
                                                        label="Provision douane"
                                                        current={
                                                            result?.components
                                                                ?.customs_provision
                                                        }
                                                        other={
                                                            comparisonResult
                                                                ?.components
                                                                ?.customs_provision
                                                        }
                                                    />
                                                    <CompareRow
                                                        label="Total indicatif"
                                                        current={result?.total}
                                                        other={
                                                            comparisonResult?.total
                                                        }
                                                    />
                                                </tbody>
                                            </table>
                                        </div>
                                    ) : null}
                                </div>
                            ) : null}

                            <p className="text-[11px] leading-relaxed text-muted-foreground">
                                Simulation indicative. Elle ne crée ni dossier,
                                ni charge, ni paiement.
                            </p>
                        </div>
                    </div>
                </aside>
            </div>

            {historyOpen ? (
                <div
                    className="pt-drawer-backdrop"
                    role="dialog"
                    aria-modal="true"
                    aria-labelledby="pt-history-title"
                    onClick={(event) => {
                        if (event.target === event.currentTarget) {
                            setHistoryOpen(false);
                        }
                    }}
                >
                    <div className="pt-drawer-panel">
                        <div className="pt-drawer-head">
                            <div>
                                <h2 id="pt-history-title">
                                    Historique des versions
                                </h2>
                                <p>
                                    Traçabilité des publications et révisions de
                                    la grille.
                                </p>
                            </div>
                            <button
                                type="button"
                                className="pt-drawer-close"
                                aria-label="Fermer l’historique"
                                onClick={() => setHistoryOpen(false)}
                            >
                                <X className="size-4" />
                            </button>
                        </div>
                        <div className="pt-drawer-body">
                            <div className="pt-callout pt-callout-amber">
                                <AlertTriangle className="pt-callout-icon size-4" />
                                <div>
                                    <strong>Versions immuables :</strong> une
                                    version publiée est reproduite à l’identique
                                    pour toute charge confirmée. Toute révision
                                    passe par un nouveau brouillon daté.
                                </div>
                            </div>

                            <div className="pt-timeline">
                                {historyVersions.map((version) => {
                                    const isVersionDraft =
                                        version.status === 'draft';
                                    const scheduledVersion =
                                        !isVersionDraft &&
                                        version.effective_at !== null &&
                                        new Date(
                                            version.effective_at,
                                        ).getTime() > now;
                                    const activeVersion =
                                        version.uuid === activeVersionUuid;

                                    return (
                                        <button
                                            key={version.uuid}
                                            type="button"
                                            className={cn(
                                                'pt-timeline-item',
                                                isVersionDraft
                                                    ? 'is-pending'
                                                    : 'is-resolved',
                                                version.uuid ===
                                                    selected.uuid &&
                                                    'is-current',
                                            )}
                                            onClick={() => {
                                                setHistoryOpen(false);
                                                void load(version.uuid);
                                            }}
                                        >
                                            <span className="pt-timeline-item-head">
                                                <strong>
                                                    Version{' '}
                                                    {version.version_number}
                                                </strong>
                                                <span
                                                    className={cn(
                                                        'pt-badge',
                                                        isVersionDraft
                                                            ? 'pt-badge-gold-solid'
                                                            : activeVersion
                                                              ? 'pt-badge-emerald'
                                                              : scheduledVersion
                                                                ? 'pt-badge-amber'
                                                                : 'pt-badge-muted',
                                                    )}
                                                >
                                                    {statusLabel(
                                                        version,
                                                        now,
                                                        activeVersionUuid,
                                                    )}
                                                </span>
                                            </span>
                                            <p>
                                                {isVersionDraft
                                                    ? 'Brouillon en préparation, non publié.'
                                                    : scheduledVersion
                                                      ? `Entrée en vigueur programmée le ${formatDate(version.effective_at)}.`
                                                      : activeVersion
                                                        ? `En vigueur depuis le ${formatDate(version.effective_at)}.`
                                                        : 'Remplacée par une version plus récente.'}
                                            </p>
                                            <small>
                                                {version.published_at !== null
                                                    ? `Publiée le ${formatDate(version.published_at)}`
                                                    : 'Jamais publiée'}
                                                {version.uuid === selected.uuid
                                                    ? ' · version affichée'
                                                    : ''}
                                            </small>
                                        </button>
                                    );
                                })}
                            </div>
                        </div>
                    </div>
                </div>
            ) : null}

            <Dialog
                open={deleteDraftOpen}
                onOpenChange={(open) => {
                    if (!deletingDraft) {
                        setDeleteDraftOpen(open);

                        if (!open) {
                            setDeleteDraftError(null);
                        }
                    }
                }}
            >
                <DialogContent
                    showClose={false}
                    className="max-w-md rounded-2xl"
                >
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2 text-base font-bold text-destructive">
                            <Trash2 className="size-5" />
                            Supprimer définitivement le brouillon ?
                        </DialogTitle>
                        <DialogDescription>
                            La Version {selected.version_number} et tous ses
                            paramètres seront supprimés, y compris les
                            modifications non enregistrées. Cette action est
                            irréversible. La version actuellement en vigueur
                            restera intacte.
                        </DialogDescription>
                    </DialogHeader>
                    {deleteDraftError !== null ? (
                        <p className="text-sm text-destructive" role="alert">
                            {deleteDraftError}
                        </p>
                    ) : null}
                    <DialogFooter>
                        <ParcelButton
                            disabled={deletingDraft}
                            onClick={() => setDeleteDraftOpen(false)}
                        >
                            Annuler
                        </ParcelButton>
                        <ParcelButton
                            variant="danger"
                            disabled={deletingDraft}
                            onClick={() => void deleteDraft()}
                        >
                            {deletingDraft ? (
                                <Loader2 className="size-3.5 animate-spin" />
                            ) : (
                                <Trash2 className="size-3.5" />
                            )}
                            Supprimer définitivement
                        </ParcelButton>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}

function CellInput({
    value,
    onCommit,
    kind = 'number',
    disabled = false,
    missing = false,
    width,
    step,
    min,
    max,
    placeholder,
    id,
    'aria-label': ariaLabel,
}: {
    value: string;
    onCommit: (raw: string) => void;
    kind?: 'number' | 'text';
    disabled?: boolean;
    missing?: boolean;
    width?: number;
    step?: string;
    min?: string;
    max?: string;
    placeholder?: string;
    id?: string;
    'aria-label'?: string;
}) {
    return (
        <input
            key={value}
            id={id}
            type={kind}
            step={step}
            min={min}
            max={max}
            defaultValue={value}
            placeholder={placeholder}
            disabled={disabled}
            aria-label={ariaLabel}
            className={cn('cell-input', missing && 'is-missing')}
            style={width !== undefined ? { width } : undefined}
            onBlur={(event) => {
                if (event.target.value !== value) {
                    onCommit(event.target.value);
                }
            }}
            onKeyDown={(event) => {
                if (event.key === 'Enter') {
                    event.currentTarget.blur();
                }
            }}
        />
    );
}

function RateCell({
    value,
    onCommit,
    disabled,
    'aria-label': ariaLabel,
}: {
    value: number | null;
    onCommit: (basisPoints: number | null) => void;
    disabled: boolean;
    'aria-label': string;
}) {
    const missing = value === null;

    return (
        <div className="pt-uncalibrated-cell">
            <div className="pt-uncalibrated-inline">
                <CellInput
                    aria-label={ariaLabel}
                    step="0.5"
                    min="0"
                    max="100"
                    width={64}
                    placeholder="Non renseigné"
                    missing={missing}
                    disabled={disabled}
                    value={displayRate(value)}
                    onCommit={(raw) => {
                        const parsed = parseNumber(raw);

                        onCommit(parsed === null ? null : basisPoints(parsed));
                    }}
                />
                {!disabled && !missing ? (
                    <button
                        type="button"
                        className="btn btn-ghost btn-sm"
                        style={{
                            padding: '0 5px',
                            minHeight: 28,
                            minWidth: 24,
                            fontSize: 11,
                        }}
                        title="Effacer pour marquer non renseigné"
                        aria-label={`Marquer ${ariaLabel} comme non renseigné`}
                        onClick={() => onCommit(null)}
                    >
                        <X className="size-3" />
                    </button>
                ) : null}
            </div>
            {missing ? (
                <span
                    className="pt-badge pt-badge-amber"
                    style={{ width: 'fit-content', padding: '2px 6px' }}
                >
                    <AlertTriangle className="size-2.5" />
                    Non renseigné
                </span>
            ) : null}
        </div>
    );
}

function SimField({
    label,
    hint,
    full = false,
    htmlFor,
    children,
}: {
    label: string;
    hint?: ReactNode;
    full?: boolean;
    htmlFor: string;
    children: ReactNode;
}) {
    return (
        <div className={cn('pt-field', full && 'is-full')}>
            <label htmlFor={htmlFor}>
                {label}
                {hint !== undefined ? <small>{hint}</small> : null}
            </label>
            {children}
        </div>
    );
}

function SimStatus({
    failed,
    result,
}: {
    failed: boolean;
    result: Result | null;
}) {
    if (result === null) {
        return (
            <div className="pt-sim-status" role="status">
                <p className="pt-sim-status-desc text-muted-foreground">
                    {failed
                        ? 'Calcul impossible : vérifiez le poids, la zone et les articles saisis.'
                        : 'Calcul en cours…'}
                </p>
            </div>
        );
    }

    const weightLimitMessage = result.missing?.find((item) =>
        item.startsWith('Poids supérieur au maximum standard autorisé'),
    );

    if (weightLimitMessage !== undefined) {
        return (
            <div className="pt-sim-status state-blocked" role="alert">
                <div className="pt-sim-status-head">
                    <div className="pt-sim-status-title">
                        <ShieldAlert className="size-4" /> Colis standard
                        au-dessus de la limite
                    </div>
                    <span className="pt-badge pt-badge-destructive">
                        Refusé
                    </span>
                </div>
                <p className="pt-sim-status-desc">{weightLimitMessage}</p>
            </div>
        );
    }

    if (result.status === 'incomplete') {
        return (
            <div className="pt-sim-status state-missing" role="alert">
                <div className="pt-sim-status-head">
                    <div className="pt-sim-status-title">
                        <X className="size-4" /> Données manquantes : calcul
                        suspendu
                    </div>
                    <span className="pt-badge pt-badge-destructive">
                        Incomplet
                    </span>
                </div>
                <p className="pt-sim-status-desc">
                    Renseignez ou complétez les éléments suivants pour produire
                    un prix indicatif :
                </p>
                <ul className="pt-missing-list">
                    {result.missing?.map((item) => (
                        <li key={item}>{item}</li>
                    ))}
                </ul>
            </div>
        );
    }

    if (
        result.status === 'approval_required' &&
        result.exceeds_configured_maximum === true
    ) {
        return (
            <div className="pt-sim-status state-blocked" role="alert">
                <div className="pt-sim-status-head">
                    <div className="pt-sim-status-title">
                        <ShieldAlert className="size-4" /> Plafond réseau
                        dépassé : confirmation bloquée
                    </div>
                    <span className="pt-badge pt-badge-destructive">
                        Bloqué
                    </span>
                </div>
                <p className="pt-sim-status-desc">
                    {result.approval_reasons?.join(' · ')}. Même un Responsable
                    d’Agence ne peut pas dépasser ce plafond.
                </p>
            </div>
        );
    }

    if (result.status === 'approval_required') {
        return (
            <div className="pt-sim-status state-approval" role="alert">
                <div className="pt-sim-status-head">
                    <div className="pt-sim-status-title">
                        <AlertTriangle className="size-4" /> Accord requis :
                        Responsable d’Agence
                    </div>
                    <span className="pt-badge pt-badge-amber">
                        Accord requis
                    </span>
                </div>
                <p className="pt-sim-status-desc">
                    {result.approval_reasons?.join(' · ')}. Le dossier n’est pas
                    encaissable tant que l’accord n’est pas validé.
                </p>
            </div>
        );
    }

    return (
        <div className="pt-sim-status state-ok" role="status">
            <div className="pt-sim-status-head">
                <div className="pt-sim-status-title">
                    <CheckCircle2 className="size-4" /> Tarif indicatif prêt
                    pour confirmation guichet
                </div>
                <span className="pt-badge pt-badge-emerald">Conforme</span>
            </div>
            <p className="pt-sim-status-desc">
                Tous les paramètres de cette simulation sont renseignés et dans
                la délégation standard.
            </p>
        </div>
    );
}

function CompareRow({
    label,
    current,
    other,
}: {
    label: string;
    current: number | undefined;
    other: number | undefined;
}) {
    const cell = (value: number | undefined) =>
        value === undefined ? (
            <span className="delta-flat">Incomplet</span>
        ) : (
            formatFcfa(value)
        );
    const delta =
        current === undefined || other === undefined ? (
            <span className="delta-flat">Non renseigné</span>
        ) : current === other ? (
            <span className="delta-flat">0 F</span>
        ) : (
            <span className={current > other ? 'delta-up' : 'delta-down'}>
                {current > other ? '+' : ''}
                {formatMoney(current - other)} F
            </span>
        );

    return (
        <tr>
            <td>{label}</td>
            <td>{cell(other)}</td>
            <td>{cell(current)}</td>
            <td>{delta}</td>
        </tr>
    );
}
