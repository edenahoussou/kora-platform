import { Head } from '@inertiajs/react';
import type { ReactNode } from 'react';

type Props = {
    supportEmail: string;
    company: {
        name: string;
        director: string;
        rccm: string | null;
        address: string;
    };
};

const sections = [
    ['responsable', '1. Responsable et périmètre'],
    ['localisation', '2. Géolocalisation'],
    ['donnees', '3. Autres données et finalités'],
    ['acces', '4. Destinataires et prestataires'],
    ['conservation', '5. Conservation et effacement'],
    ['securite', '6. Sécurité'],
    ['droits', '7. Droits et réclamations'],
    ['mises-a-jour', '8. Modifications de la politique'],
] as const;

const documentDate = '2026-12-13';
const documentDateLabel = '13 décembre 2026';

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
                    <dl className="mt-5 grid gap-x-8 gap-y-3 text-sm sm:grid-cols-2">
                        <Metadata label="Version">
                            0.2 · Projet pour validation
                        </Metadata>
                        <Metadata label="Éditeur">{company.name}</Metadata>
                        <Metadata label="Première rédaction">
                            <time dateTime={documentDate}>
                                {documentDateLabel}
                            </time>
                        </Metadata>
                        <Metadata label="Dernière mise à jour">
                            <time dateTime={documentDate}>
                                {documentDateLabel}
                            </time>
                        </Metadata>
                        <Metadata label="Rédaction">
                            Dot, pour l’équipe projet KORA OPS
                        </Metadata>
                        <Metadata label="Entrée en vigueur">
                            À fixer par {company.name} lors de la publication
                        </Metadata>
                    </dl>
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

                <Section id="responsable" title="1. Responsable et périmètre">
                    <p>
                        Le responsable du traitement est{' '}
                        <strong>{company.name}</strong>, représentée par{' '}
                        {company.director}. KORA OPS est réservée aux
                        chauffeurs, convoyeurs et autres agents habilités pour
                        gérer leurs tournées, contrôler l’embarquement et suivre
                        les trajets affectés. Les comptes sont provisionnés par
                        KORA. L’application KORA Passager a sa propre politique.
                    </p>
                    <dl className="grid gap-2 text-sm">
                        <Metadata label="Adresse">{company.address}</Metadata>
                        {company.rccm && (
                            <Metadata label="RCCM">{company.rccm}</Metadata>
                        )}
                        <Metadata label="Contact confidentialité">
                            <a
                                className="underline underline-offset-2"
                                href={`mailto:${supportEmail}`}
                            >
                                {supportEmail}
                            </a>
                        </Metadata>
                    </dl>
                </Section>

                <Section id="localisation" title="2. Géolocalisation">
                    <p>
                        Lorsque le suivi d’un trajet affecté est actif et que
                        vous avez accordé les autorisations Android, KORA OPS
                        accède à la position précise ou approximative du
                        terminal pour permettre aux équipes habilitées de suivre
                        le véhicule et la progression du trajet. Les points
                        disponibles servent aussi à estimer la distance
                        réellement parcourue pour les rapports d’exploitation.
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
                    <p>
                        Lorsque vous signalez un incident, l’application peut
                        aussi ajouter une position ponctuelle au signalement si
                        Android l’autorise et qu’une position est disponible. Le
                        signalement reste possible sans position.
                    </p>
                </Section>

                <Section id="donnees" title="3. Autres données et finalités">
                    <dl className="grid gap-4">
                        <Metadata label="Identité professionnelle et accès">
                            Identité, coordonnées associées au compte, rôle,
                            affectations, informations de session et
                            identifiants du terminal pour authentifier les
                            agents, gérer leurs accès et sécuriser le service.
                        </Metadata>
                        <Metadata label="Manifeste et embarquement">
                            Informations de billet et de manifeste mises à
                            disposition des agents du départ concerné, résultat
                            et heure des contrôles, descentes et changements
                            opérationnels. La caméra sert à lire les QR codes ;
                            les données décodées servent à vérifier le billet et
                            à tracer l’embarquement. Des données du manifeste
                            peuvent être accessibles hors connexion pendant la
                            tournée.
                        </Metadata>
                        <Metadata label="Carnet de bord, incidents et assistance">
                            Relevés de kilométrage, opérations et dépenses
                            déclarées dans le carnet de bord ; type, contenu,
                            date et trajet d’un signalement ; contenu des
                            échanges avec le support lorsque cette fonction est
                            utilisée. Ces données servent au suivi opérationnel
                            et au traitement des incidents ou demandes.
                        </Metadata>
                        <Metadata label="Notifications et fonctionnement">
                            Jeton de notification, informations de version et de
                            terminal, état de synchronisation et données
                            techniques nécessaires aux alertes, à la
                            compatibilité et au diagnostic.
                        </Metadata>
                    </dl>
                </Section>

                <Section id="acces" title="4. Destinataires et prestataires">
                    <p>
                        Les agents KORA habilités accèdent aux données
                        nécessaires à leurs fonctions. Dans KORA OPS Web, le
                        suivi de flotte est réservé aux personnes ayant les
                        droits correspondants, selon leur périmètre agence ou
                        réseau. La géolocalisation décrite ici est utilisée pour
                        l’exploitation des trajets, pas pour le ciblage
                        publicitaire.
                    </p>
                    <p>
                        Les prestataires d’hébergement interviennent pour le
                        fonctionnement de la plateforme. Google Firebase Cloud
                        Messaging intervient pour l’acheminement des
                        notifications. Leurs accès dépendent du service fourni.
                    </p>
                </Section>

                <Section
                    id="conservation"
                    title="5. Conservation et effacement"
                >
                    <p>
                        Sur le terminal, les relevés GPS déjà synchronisés et
                        vieux de plus de deux jours sont supprimés lors du
                        nettoyage de la file locale. Les relevés en attente de
                        transmission, ainsi que les relevés déjà reçus par le
                        serveur, sont distincts de ces copies locales
                        synchronisées.
                    </p>
                    <p>
                        Les données de compte servent à gérer les habilitations.
                        Les traces d’exploitation, d’embarquement et d’incident
                        servent à la gestion et à la traçabilité des trajets.
                        Une demande d’effacement est examinée en tenant compte
                        des données encore nécessaires et des obligations
                        applicables.
                    </p>
                    <p>
                        <strong>À confirmer avant publication :</strong> durées
                        ou critères de conservation par catégorie côté serveur,
                        y compris les historiques GPS et les sauvegardes, et
                        modalités effectives de suppression ou d’anonymisation.
                    </p>
                </Section>

                <Section id="securite" title="6. Sécurité">
                    <p>
                        L’accès à KORA OPS requiert un compte autorisé. Les
                        droits limitent l’accès aux informations selon le rôle
                        et le périmètre de l’agent. Le serveur vérifie
                        l’affectation du départ avant d’accepter les relevés de
                        suivi. Si vous perdez un terminal professionnel,
                        avertissez votre responsable ou le support KORA.
                    </p>
                </Section>

                <Section id="droits" title="7. Droits et réclamations">
                    <p>
                        Pour exercer un droit d’accès, de rectification ou
                        d’effacement, ou poser une question sur un traitement,
                        écrivez à{' '}
                        <a
                            className="underline underline-offset-2"
                            href={`mailto:${supportEmail}`}
                        >
                            {supportEmail}
                        </a>{' '}
                        en précisant que votre demande concerne KORA OPS. Vous
                        pouvez aussi retirer les permissions de localisation
                        dans les réglages Android. Ce retrait n’efface pas les
                        relevés déjà transmis.
                    </p>
                    <p>
                        Vous pouvez adresser une réclamation à l’{' '}
                        <a
                            className="underline underline-offset-2"
                            href="https://apdp.bj/"
                        >
                            Autorité de protection des données personnelles du
                            Bénin (APDP)
                        </a>
                        .
                    </p>
                </Section>

                <Section
                    id="mises-a-jour"
                    title="8. Modifications de la politique"
                >
                    <p>
                        La version et la date de dernière mise à jour figurent
                        en haut de cette page. Si l’utilisation des données
                        évolue, la présente politique doit être mise à jour pour
                        décrire les pratiques de KORA OPS.
                    </p>
                </Section>
            </article>
        </>
    );
}

function Metadata({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div>
            <dt className="font-semibold">{label}</dt>
            <dd className="text-slate-700 dark:text-slate-300">{children}</dd>
        </div>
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
