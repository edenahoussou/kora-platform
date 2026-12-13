import { Head, Link } from '@inertiajs/react';
import { PackagePlus } from 'lucide-react';
import { ParcelListPanel } from '@/components/parcels/parcel-list-panel';
import { operations, parcels } from '@/routes';
import { guichet } from '@/routes/sale/parcels';
import type { BreadcrumbItem } from '@/types';

type Props = {
    canIntake: boolean;
    canOpenCounter: boolean;
};

export default function ParcelsPage({ canIntake, canOpenCounter }: Props) {
    return (
        <>
            <Head title="Colis envoyés" />

            <div className="cash-page">
                <div className="kora-page-head mb-6 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                    <div>
                        <div className="kora-breadcrumb mb-2 flex items-center gap-1.5 text-[0.6875rem] text-muted-foreground">
                            <span>KORA OPS</span>
                            <span>/</span>
                            <span>Exploitation</span>
                            <span>/</span>
                            <span className="font-bold text-foreground">
                                Colis envoyés
                            </span>
                        </div>
                        <h1 className="text-[clamp(1.8rem,3vw,2.65rem)] font-extrabold tracking-[-0.055em] text-foreground">
                            Colis envoyés
                        </h1>
                    </div>

                    {canOpenCounter && (
                        <Link href={guichet.url()} className="btn btn-primary">
                            <PackagePlus className="size-4" />
                            Enregistrer un colis
                        </Link>
                    )}
                </div>

                <ParcelListPanel canIntake={canIntake} />
            </div>
        </>
    );
}

ParcelsPage.layout = {
    breadcrumbs: [
        { title: 'Exploitation', href: operations.url() },
        { title: 'Colis envoyés', href: parcels.url() },
    ] satisfies BreadcrumbItem[],
};
