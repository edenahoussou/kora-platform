import {
    AlertTriangle,
    CheckCircle2,
    Loader2,
    Plus,
    Trash2,
} from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';
import { toast } from 'sonner';
import { ParcelButton } from '@/components/parcels/parcel-button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';

type RuleKind =
    | 'weight_tier'
    | 'value_surcharge'
    | 'zone_multiplier'
    | 'customs_provision'
    | 'out_of_gauge';

type TariffRule = {
    scope: string | null;
    from_grams: number | null;
    to_grams: number | null;
    amount_fcfa: number | null;
    basis_points: number | null;
    multiplier: number | null;
    notes: string | null;
};

type PendingDecision = { key: string; label: string; decision: string };

type TariffPolicy = {
    engine_enabled: boolean;
    out_of_gauge_mode: string;
    arbitration_note: string | null;
    rules: Record<RuleKind, TariffRule[]>;
    ready: boolean;
    pending: PendingDecision[];
    catalogue: {
        kinds: Record<RuleKind, string>;
        zones: string[];
        goods_categories: Record<string, string>;
        out_of_gauge_scopes: string[];
        out_of_gauge_modes: Record<string, string>;
    };
};

type Draft = {
    engineEnabled: boolean;
    outOfGaugeMode: string;
    arbitrationNote: string;
    rules: Record<RuleKind, TariffRule[]>;
};

const EMPTY_RULES: Record<RuleKind, TariffRule[]> = {
    weight_tier: [],
    value_surcharge: [],
    zone_multiplier: [],
    customs_provision: [],
    out_of_gauge: [],
};

const SECTIONS: Array<{
    kind: RuleKind;
    title: string;
    decision: string;
    help: string;
}> = [
    {
        kind: 'weight_tier',
        title: 'Tranches de poids — tarif national',
        decision: 'Grille §III',
        help: 'Bornes en grammes et montant en FCFA. Le prix de base est lu ici.',
    },
    {
        kind: 'value_surcharge',
        title: 'Majoration sur valeur déclarée',
        decision: 'Majoration §III',
        help: 'Pourcentage de la valeur déclarée, par tranche de poids.',
    },
    {
        kind: 'zone_multiplier',
        title: 'Multiplicateurs par bande de distance',
        decision: 'Arbitrage B',
        help: 'Le tableau du lead donne ×1,3 en Zone C ; l’exemple Abidjan donne ×2,0.',
    },
    {
        kind: 'customs_provision',
        title: 'Provision douane par nature de biens',
        decision: 'Arbitrage A',
        help: 'Pourcentage de la valeur déclarée. Le texte dit 15–50 %, le tableau 10 %, les exemples 50 % et 15 %.',
    },
    {
        kind: 'out_of_gauge',
        title: 'Colis hors gabarit — tarif à la pièce',
        decision: 'Arbitrage D',
        help: 'Uniquement si la douane est facturée en sus. Douane incluse = aucun tarif par bande.',
    },
];

function xsrfToken(): string {
    const match = document.cookie.match(/XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

function emptyRule(kind: RuleKind): TariffRule {
    return {
        scope: kind === 'weight_tier' || kind === 'value_surcharge' ? null : '',
        from_grams: null,
        to_grams: null,
        amount_fcfa: null,
        basis_points: null,
        multiplier: null,
        notes: null,
    };
}

function toDraft(policy: TariffPolicy): Draft {
    return {
        engineEnabled: policy.engine_enabled,
        outOfGaugeMode: policy.out_of_gauge_mode,
        arbitrationNote: policy.arbitration_note ?? '',
        rules: {
            ...EMPTY_RULES,
            ...policy.rules,
        },
    };
}

export function ParcelTariffPolicyPanel({ canManage }: { canManage: boolean }) {
    const [policy, setPolicy] = useState<TariffPolicy | null>(null);
    const [draft, setDraft] = useState<Draft | null>(null);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [formError, setFormError] = useState<string | null>(null);

    const load = useCallback(async () => {
        setLoading(true);
        setError(null);

        try {
            const response = await fetch('/parcels/data/tariff-policy', {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            });

            if (!response.ok) {
                setError('La politique tarifaire n’a pas pu être chargée.');

                return;
            }

            const body = (await response.json()) as {
                data: { values: TariffPolicy };
            };
            setPolicy(body.data.values);
            setDraft(toDraft(body.data.values));
        } catch {
            setError(
                'Le réseau est instable. La politique tarifaire n’a pas été chargée.',
            );
        } finally {
            setLoading(false);
        }
    }, []);

    useEffect(() => {
        // eslint-disable-next-line react-hooks/set-state-in-effect
        void load();
    }, [load]);

    const updateRule = (
        kind: RuleKind,
        index: number,
        patch: Partial<TariffRule>,
    ) => {
        setDraft((current) => {
            if (current === null) {
                return current;
            }

            const rules = current.rules[kind].map((rule, cursor) =>
                cursor === index ? { ...rule, ...patch } : rule,
            );

            return { ...current, rules: { ...current.rules, [kind]: rules } };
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

    const save = async () => {
        if (draft === null) {
            return;
        }

        setSaving(true);
        setFormError(null);

        const payload = {
            engine_enabled: draft.engineEnabled,
            out_of_gauge_mode: draft.outOfGaugeMode,
            arbitration_note:
                draft.arbitrationNote.trim() === ''
                    ? null
                    : draft.arbitrationNote.trim(),
            rules: (Object.keys(draft.rules) as RuleKind[]).flatMap((kind) =>
                draft.rules[kind].map((rule) => ({
                    kind,
                    scope: rule.scope === '' ? null : rule.scope,
                    from_grams: rule.from_grams,
                    to_grams: rule.to_grams,
                    amount_fcfa: rule.amount_fcfa,
                    basis_points: rule.basis_points,
                    multiplier: rule.multiplier,
                    notes: rule.notes,
                })),
            ),
        };

        try {
            const response = await fetch('/parcels/data/tariff-policy', {
                method: 'PUT',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': xsrfToken(),
                },
                body: JSON.stringify(payload),
            });
            const body = (await response.json().catch(() => null)) as {
                message?: string;
                errors?: Record<string, string[]>;
                data?: { values: TariffPolicy };
            } | null;

            if (!response.ok) {
                setFormError(
                    body?.errors?.engine_enabled?.[0] ??
                        body?.message ??
                        'La politique tarifaire n’a pas été enregistrée.',
                );

                return;
            }

            if (body?.data?.values) {
                setPolicy(body.data.values);
                setDraft(toDraft(body.data.values));
            }

            toast.success('Politique tarifaire enregistrée.');
        } catch {
            setFormError(
                'Le réseau est instable. La politique tarifaire n’a pas été enregistrée.',
            );
        } finally {
            setSaving(false);
        }
    };

    if (loading) {
        return (
            <div className="flex items-center gap-2 text-sm text-muted-foreground">
                <Loader2 className="size-4 animate-spin" /> Chargement de la
                politique tarifaire…
            </div>
        );
    }

    if (error !== null || policy === null || draft === null) {
        return (
            <div className="rounded-lg border border-amber-500/30 bg-amber-500/5 p-4 text-sm">
                {error ?? 'Politique tarifaire indisponible.'}
            </div>
        );
    }

    return (
        <div className="space-y-4">
            <div className="rounded-lg border p-4">
                <div className="flex items-start gap-3">
                    {policy.ready ? (
                        <CheckCircle2 className="mt-0.5 size-4 text-emerald-600" />
                    ) : (
                        <AlertTriangle className="mt-0.5 size-4 text-amber-600" />
                    )}
                    <div className="space-y-2">
                        <p className="text-sm font-medium">
                            {policy.ready
                                ? 'Politique complète : le moteur peut calculer.'
                                : 'Politique incomplète : aucun montant n’est calculé.'}
                        </p>
                        {policy.pending.length > 0 ? (
                            <ul className="list-disc space-y-1 pl-4 text-xs text-muted-foreground">
                                {policy.pending.map((item) => (
                                    <li key={item.key}>
                                        <span className="font-medium text-foreground">
                                            {item.label}
                                        </span>{' '}
                                        — {item.decision}
                                    </li>
                                ))}
                            </ul>
                        ) : null}
                    </div>
                </div>
            </div>

            <div className="grid gap-4 md:grid-cols-2">
                <label className="flex items-start gap-2 text-sm">
                    <input
                        type="checkbox"
                        checked={draft.engineEnabled}
                        disabled={!canManage}
                        onChange={(event) =>
                            setDraft({
                                ...draft,
                                engineEnabled: event.target.checked,
                            })
                        }
                        className="mt-0.5"
                    />
                    <span>
                        Autoriser le moteur tarifaire
                        <span className="block text-xs text-muted-foreground">
                            Refusé tant qu’une décision reste en attente.
                        </span>
                    </span>
                </label>

                <div className="space-y-1">
                    <span className="text-sm">Colis hors gabarit</span>
                    <Select
                        value={draft.outOfGaugeMode}
                        disabled={!canManage}
                        onValueChange={(value) =>
                            setDraft({ ...draft, outOfGaugeMode: value })
                        }
                    >
                        <SelectTrigger>
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {Object.entries(
                                policy.catalogue.out_of_gauge_modes,
                            ).map(([value, label]) => (
                                <SelectItem key={value} value={value}>
                                    {label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>
            </div>

            <div className="space-y-1">
                <span className="text-sm">Note d’arbitrage</span>
                <textarea
                    value={draft.arbitrationNote}
                    disabled={!canManage}
                    onChange={(event) =>
                        setDraft({
                            ...draft,
                            arbitrationNote: event.target.value,
                        })
                    }
                    rows={2}
                    placeholder="Référence de la décision du lead, date, commentaire…"
                    className="w-full rounded-md border bg-background px-3 py-2 text-sm"
                />
            </div>

            {SECTIONS.map((section) => (
                <Card key={section.kind}>
                    <CardHeader className="flex flex-row items-start justify-between gap-3 space-y-0">
                        <div>
                            <CardTitle className="text-sm">
                                {section.title}
                            </CardTitle>
                            <p className="text-xs text-muted-foreground">
                                {section.decision} · {section.help}
                            </p>
                        </div>
                        <ParcelButton
                            variant="ghost"
                            size="sm"
                            disabled={!canManage}
                            onClick={() => addRule(section.kind)}
                        >
                            <Plus className="size-3.5" /> Ajouter
                        </ParcelButton>
                    </CardHeader>
                    <CardContent className="space-y-2">
                        {draft.rules[section.kind].length === 0 ? (
                            <p className="rounded-md border border-dashed p-3 text-xs text-muted-foreground">
                                À arbitrer — aucune valeur enregistrée. Rien
                                n’est supposé à zéro.
                            </p>
                        ) : null}

                        {draft.rules[section.kind].map((rule, index) => (
                            <div
                                key={`${section.kind}-${index}`}
                                className="grid gap-2 rounded-md border p-2 md:grid-cols-[1fr_1fr_1fr_1fr_auto]"
                            >
                                {section.kind === 'weight_tier' ||
                                section.kind === 'value_surcharge' ? (
                                    <>
                                        <Input
                                            type="number"
                                            min={1}
                                            placeholder="De (g)"
                                            value={rule.from_grams ?? ''}
                                            disabled={!canManage}
                                            onChange={(event) =>
                                                updateRule(
                                                    section.kind,
                                                    index,
                                                    {
                                                        from_grams:
                                                            event.target
                                                                .value === ''
                                                                ? null
                                                                : Number(
                                                                      event
                                                                          .target
                                                                          .value,
                                                                  ),
                                                    },
                                                )
                                            }
                                        />
                                        <Input
                                            type="number"
                                            min={1}
                                            placeholder="À (g)"
                                            value={rule.to_grams ?? ''}
                                            disabled={!canManage}
                                            onChange={(event) =>
                                                updateRule(
                                                    section.kind,
                                                    index,
                                                    {
                                                        to_grams:
                                                            event.target
                                                                .value === ''
                                                                ? null
                                                                : Number(
                                                                      event
                                                                          .target
                                                                          .value,
                                                                  ),
                                                    },
                                                )
                                            }
                                        />
                                    </>
                                ) : (
                                    <>
                                        <Select
                                            value={rule.scope ?? ''}
                                            disabled={!canManage}
                                            onValueChange={(value) =>
                                                updateRule(
                                                    section.kind,
                                                    index,
                                                    { scope: value },
                                                )
                                            }
                                        >
                                            <SelectTrigger>
                                                <SelectValue placeholder="Portée" />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {(section.kind ===
                                                'zone_multiplier'
                                                    ? policy.catalogue.zones
                                                    : section.kind ===
                                                        'customs_provision'
                                                      ? Object.keys(
                                                            policy.catalogue
                                                                .goods_categories,
                                                        )
                                                      : policy.catalogue
                                                            .out_of_gauge_scopes
                                                ).map((scope) => (
                                                    <SelectItem
                                                        key={scope}
                                                        value={scope}
                                                    >
                                                        {policy.catalogue
                                                            .goods_categories[
                                                            scope
                                                        ] ?? scope}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                        <span />
                                    </>
                                )}

                                {section.kind === 'zone_multiplier' ? (
                                    <Input
                                        type="number"
                                        step="0.01"
                                        min={1}
                                        placeholder="Multiplicateur"
                                        value={rule.multiplier ?? ''}
                                        disabled={!canManage}
                                        onChange={(event) =>
                                            updateRule(section.kind, index, {
                                                multiplier:
                                                    event.target.value === ''
                                                        ? null
                                                        : Number(
                                                              event.target
                                                                  .value,
                                                          ),
                                            })
                                        }
                                    />
                                ) : section.kind === 'customs_provision' ||
                                  section.kind === 'value_surcharge' ? (
                                    <Input
                                        type="number"
                                        step="0.1"
                                        min={0}
                                        placeholder="Taux (%)"
                                        value={
                                            rule.basis_points === null
                                                ? ''
                                                : rule.basis_points / 100
                                        }
                                        disabled={!canManage}
                                        onChange={(event) =>
                                            updateRule(section.kind, index, {
                                                basis_points:
                                                    event.target.value === ''
                                                        ? null
                                                        : Math.round(
                                                              Number(
                                                                  event.target
                                                                      .value,
                                                              ) * 100,
                                                          ),
                                            })
                                        }
                                    />
                                ) : (
                                    <Input
                                        type="number"
                                        step="1"
                                        min={0}
                                        placeholder="Montant (FCFA)"
                                        value={rule.amount_fcfa ?? ''}
                                        disabled={!canManage}
                                        onChange={(event) =>
                                            updateRule(section.kind, index, {
                                                amount_fcfa:
                                                    event.target.value === ''
                                                        ? null
                                                        : Number(
                                                              event.target
                                                                  .value,
                                                          ),
                                            })
                                        }
                                    />
                                )}

                                <Input
                                    placeholder="Note"
                                    value={rule.notes ?? ''}
                                    disabled={!canManage}
                                    onChange={(event) =>
                                        updateRule(section.kind, index, {
                                            notes: event.target.value || null,
                                        })
                                    }
                                />

                                <ParcelButton
                                    variant="ghost"
                                    size="sm"
                                    disabled={!canManage}
                                    onClick={() =>
                                        removeRule(section.kind, index)
                                    }
                                >
                                    <Trash2 className="size-3.5" />
                                </ParcelButton>
                            </div>
                        ))}
                    </CardContent>
                </Card>
            ))}

            {formError !== null ? (
                <p className="rounded-md border border-red-500/30 bg-red-500/5 p-3 text-sm text-red-700">
                    {formError}
                </p>
            ) : null}

            {canManage ? (
                <div className="flex justify-end">
                    <ParcelButton onClick={() => void save()} disabled={saving}>
                        {saving ? (
                            <Loader2 className="size-3.5 animate-spin" />
                        ) : null}
                        Enregistrer la politique tarifaire
                    </ParcelButton>
                </div>
            ) : (
                <p className="text-sm text-muted-foreground">
                    Lecture seule : il faut les droits de configuration et de
                    publication des tarifs.
                </p>
            )}
        </div>
    );
}
