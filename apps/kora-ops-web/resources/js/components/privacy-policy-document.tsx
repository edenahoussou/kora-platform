import type { ReactNode } from 'react';

export function PrivacyPolicyDocument({
    sections,
    children,
}: {
    sections: ReadonlyArray<readonly [string, string]>;
    children: ReactNode;
}) {
    return (
        <div className="grid gap-10 lg:grid-cols-[13rem_minmax(0,1fr)] lg:items-start">
            <aside className="hidden lg:sticky lg:top-8 lg:block">
                <p className="mb-3 text-xs font-bold tracking-[0.14em] text-slate-500 uppercase">
                    Sommaire
                </p>
                <nav aria-label="Sommaire" className="grid gap-0.5">
                    {sections.map(([id, label]) => (
                        <a
                            key={id}
                            href={`#${id}`}
                            className="rounded-lg px-3 py-1.5 text-sm text-slate-600 transition hover:bg-white hover:text-slate-900 dark:text-slate-400 dark:hover:bg-white/5 dark:hover:text-white"
                        >
                            {label}
                        </a>
                    ))}
                </nav>
            </aside>

            <article className="min-w-0 rounded-2xl border border-slate-200 bg-white px-6 py-8 sm:px-10 sm:py-12 dark:border-white/10 dark:bg-slate-900">
                {children}
            </article>
        </div>
    );
}

export function Section({
    id,
    title,
    last = false,
    children,
}: {
    id: string;
    title: string;
    last?: boolean;
    children: ReactNode;
}) {
    return (
        <section
            id={id}
            className={`scroll-mt-8 py-7 ${last ? '' : 'border-b border-slate-100 dark:border-white/5'}`}
        >
            <h2 className="text-lg font-bold tracking-[-0.02em] text-slate-900 dark:text-white">
                {title}
            </h2>
            <div className="mt-3.5 space-y-3 text-sm leading-7 text-slate-600 dark:text-slate-300 [&_ul]:list-disc [&_ul]:space-y-1.5 [&_ul]:pl-5">
                {children}
            </div>
        </section>
    );
}

export function LegalRow({
    label,
    value,
}: {
    label: string;
    value: ReactNode;
}) {
    return (
        <div className="flex flex-wrap gap-x-2">
            <dt className="font-semibold text-slate-900 dark:text-white">
                {label} :
            </dt>
            <dd>{value}</dd>
        </div>
    );
}

export function DataTable({
    head,
    rows,
}: {
    head: string[];
    rows: string[][];
}) {
    return (
        <div className="mt-4 overflow-x-auto rounded-xl border border-slate-200 dark:border-white/10">
            <table className="w-full min-w-[34rem] text-left text-sm">
                <thead>
                    <tr className="border-b border-slate-200 bg-slate-50 dark:border-white/10 dark:bg-white/[0.03]">
                        {head.map((h) => (
                            <th
                                key={h}
                                className="px-4 py-2.5 font-semibold text-slate-900 dark:text-white"
                            >
                                {h}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody className="divide-y divide-slate-100 dark:divide-white/5">
                    {rows.map((row) => (
                        <tr key={row[0]}>
                            {row.map((cell, i) => (
                                <td
                                    key={i}
                                    className={`px-4 py-3 align-top leading-6 ${i === 0 ? 'font-semibold text-slate-900 dark:text-white' : 'text-slate-600 dark:text-slate-300'}`}
                                >
                                    {cell}
                                </td>
                            ))}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
