import { Head } from '@inertiajs/react';
import type { ReactNode } from 'react';

type Props = {
    supportEmail: string;
    company: {
        name: string;
        address: string;
    };
};

const sections = [
    ['localisation', 'Localisation pendant un trajet'],
    ['donnees', 'Autres données utilisées'],
    ['acces', 'Accès et partage des données'],
    ['conservation', 'Conservation et sécurité'],
    ['droits', 'Vos droits et contact'],
] as const;

export default function OpsPrivacyPolicy({ supportEmail, company }: Props) {
    return (
        <>
            <Head title="Politique de confidentialité de KORA OPS" />

            <article className="mx-auto max-w-3xl rounded-2xl border border-slate-200 bg-white px-6 py-8 sm:px-10 sm:py-12 dark:border-white/10 dark:bg-slate-900">
                <header className="border-b border-slate-200 pb-8 dark:border-white/10">
                    <p className="text-sm font-semibold text-slate-600 dark:text-slate-300">
                        Application professionnelle · com.koraexpress.opsmobile
                    </p>
                    <h1 className="mt-3 text-3xl font-extrabold tracking-tight sm:text-4xl">
                        Politique de confidentialité de KORA OPS
                    </h1>
                    <p className="mt-4 text-slate-700 dark:text-slate-300">
                        {company.name} est responsable du traitement des données
                        de KORA OPS, l’application utilisée par les chauffeurs
                        et convoyeurs autorisés pour l’embarquement et le suivi
                        des trajets qui leur sont affectés. Cette politique ne
                        concerne pas l’application KORA Passager.
                    </p>
                </header>

                <nav
                    aria-label="Sommaire"
                    className="border-b border-slate-200 py-5 dark:border-white/10"
                >
                    <ul className="flex flex-wrap gap-x-4 gap-y-2 text-sm">
                        {sections.map(([id, label]) => (
                            <li key={id}>
                                <a
                                    className="underline underline-offset-2"
                                    href={`#${id}`}
                                >
                                    {label}
                                </a>
                            </li>
                        ))}
                    </ul>
                </nav>

                <Section
                    id="localisation"
                    title="Localisation pendant un trajet"
                >
                    <p>
                        Lorsque le suivi d’un trajet affecté est actif et que
                        vous avez accordé les autorisations Android, KORA OPS
                        accède à la position précise ou approximative du
                        terminal pour permettre aux équipes habilitées de suivre
                        le véhicule et la progression du trajet.
                    </p>
                    <p>
                        Pendant cette session, la collecte peut continuer
                        lorsque l’application passe en arrière-plan, lorsque
                        l’écran est verrouillé ou lorsque vous quittez l’écran
                        de l’application. Une notification Android indique que
                        le suivi est actif. Le suivi prend fin à la clôture de
                        la session de trajet, notamment lors de la confirmation
                        de l’arrivée. Vous pouvez retirer les autorisations dans
                        les réglages Android ; le suivi peut alors être
                        interrompu ou indisponible.
                    </p>
                    <p>
                        Les relevés transmis peuvent inclure la latitude, la
                        longitude, l’heure, la précision, la source de la
                        position et, si disponibles, la vitesse et la direction.
                        Ils sont rattachés au départ et à la session de suivi.
                        En cas de coupure réseau, les relevés peuvent être
                        conservés temporairement sur l’appareil, puis envoyés au
                        serveur KORA au retour de la connexion.
                    </p>
                </Section>

                <Section id="donnees" title="Autres données utilisées">
                    <ul className="list-disc space-y-2 pl-5">
                        <li>
                            Identité professionnelle, rôle, affectations,
                            informations de session et identifiants du terminal
                            pour contrôler l’accès et sécuriser le compte.
                        </li>
                        <li>
                            Données de billet et de manifeste nécessaires au
                            contrôle, résultat et heure de l’embarquement. La
                            caméra sert à lire le QR code du billet, lorsqu’elle
                            est utilisée pour le scan.
                        </li>
                        <li>
                            Jeton de notification et données techniques de
                            fonctionnement pour envoyer les alertes et
                            diagnostiquer les erreurs.
                        </li>
                    </ul>
                </Section>

                <Section id="acces" title="Accès et partage des données">
                    <p>
                        Les agents KORA habilités peuvent accéder aux données
                        nécessaires à leurs fonctions. Le suivi de flotte dans
                        KORA OPS Web est réservé aux utilisateurs disposant des
                        droits correspondants, selon leur périmètre agence ou
                        réseau.
                    </p>
                    <p>
                        Les prestataires techniques interviennent pour les
                        services dont ils ont la charge, notamment l’hébergement
                        de la plateforme et Google Firebase pour l’envoi des
                        notifications. Le suivi de position sert à
                        l’exploitation des trajets, pas à la publicité.
                    </p>
                </Section>

                <Section id="conservation" title="Conservation et sécurité">
                    <p>
                        Sur l’appareil, les relevés déjà synchronisés et vieux
                        de plus de deux jours sont supprimés lors du nettoyage
                        de la file de synchronisation. Les relevés côté serveur
                        sont distincts de cette file locale. Leur conservation
                        est liée aux besoins du suivi opérationnel, à la
                        traçabilité des trajets et, le cas échéant, aux
                        obligations applicables. Vous pouvez contacter KORA pour
                        connaître la durée qui s’applique à vos données.
                    </p>
                    <p>
                        L’accès aux données professionnelles est protégé par
                        l’authentification et par les droits attribués aux
                        utilisateurs.
                    </p>
                </Section>

                <Section id="droits" title="Vos droits et contact">
                    <p>
                        Pour demander l’accès, la rectification ou l’effacement
                        de vos données, ou poser une question sur cet usage,
                        écrivez à{' '}
                        <a
                            className="underline underline-offset-2"
                            href={`mailto:${supportEmail}`}
                        >
                            {supportEmail}
                        </a>
                        . Certaines données peuvent être conservées lorsque les
                        obligations applicables l’exigent.
                    </p>
                    <p>
                        {company.name} · {company.address}
                    </p>
                </Section>
            </article>
        </>
    );
}

function Section({
    id,
    title,
    children,
}: {
    id: string;
    title: string;
    children: ReactNode;
}) {
    return (
        <section
            id={id}
            className="scroll-mt-5 border-b border-slate-200 py-7 last:border-0 last:pb-0 dark:border-white/10"
        >
            <h2 className="text-xl font-bold">{title}</h2>
            <div className="mt-3 space-y-3 leading-relaxed text-slate-700 dark:text-slate-300">
                {children}
            </div>
        </section>
    );
}
