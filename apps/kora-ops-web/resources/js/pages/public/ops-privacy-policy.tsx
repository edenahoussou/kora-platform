import { Head } from '@inertiajs/react';
import {
    DataTable,
    LegalRow,
    PrivacyPolicyDocument,
    Section,
} from '@/components/privacy-policy-document';

type Props = {
    supportEmail: string;
    company: {
        name: string;
        director: string;
        rccm: string | null;
        nim: string | null;
        address: string;
        phone: string;
    };
};

const toc = [
    ['responsable', '1. Responsable du traitement'],
    ['champ', '2. Champ d’application'],
    ['donnees', '3. Données collectées'],
    ['finalites', '4. Finalités du traitement'],
    ['localisation', '4 bis. Géolocalisation en service'],
    ['destinataires', '5. Destinataires et sous-traitants'],
    ['transferts', '6. Transferts hors du Bénin'],
    ['conservation', '7. Durées de conservation'],
    ['securite', '8. Sécurité'],
    ['droits', '9. Vos droits'],
    ['mineurs', '10. Mineurs'],
    ['cookies', '11. Cookies et traceurs'],
    ['modifications', '12. Modifications'],
    ['reclamation', '13. Réclamation'],
    ['contact', '14. Contact'],
] as const;

const documentDate = '2026-12-13';
const documentDateLabel = '13 décembre 2026';

const collectedData = [
    [
        'Compte professionnel',
        'Identité et coordonnées de compte, rôle, affectations, informations de session et identifiants de terminal.',
        'Gérer les accès et sécuriser le compte.',
    ],
    [
        'Embarquement et manifeste',
        'Données de billet et de manifeste, résultat et heure des contrôles, descentes et opérations liées au trajet.',
        'Vérifier les billets et gérer l’embarquement, y compris hors ligne.',
    ],
    [
        'Géolocalisation',
        'Latitude, longitude, horodatage, précision et source ; vitesse et direction lorsqu’elles sont disponibles.',
        'Suivre le trajet. Le détail et les conditions de collecte figurent au chapitre 4 bis.',
    ],
    [
        'Carnet de bord et incidents',
        'Kilométrage, opérations et dépenses déclarées ; date, type et contenu des signalements ; position ponctuelle lorsqu’elle est disponible.',
        'Tracer les opérations de la tournée et traiter les incidents.',
    ],
    [
        'Notifications et assistance',
        'Jeton de notification, version de l’application, informations sur le terminal et la synchronisation, échanges avec le support.',
        'Fournir les alertes, diagnostiquer les erreurs et répondre aux demandes.',
    ],
];

const processors = [
    [
        'Équipes KORA habilitées',
        'Exploitation, suivi de flotte et assistance selon les droits agence ou réseau.',
    ],
    [
        'Hébergeur de la plateforme KORA',
        'Hébergement en France et fonctionnement de la plateforme KORA OPS.',
    ],
    [
        'Google Firebase Cloud Messaging',
        'Acheminement des notifications push à partir des jetons de notification.',
    ],
];

const retention = [
    [
        'Relevés GPS locaux déjà synchronisés',
        'Les relevés de plus de deux jours sont supprimés lors du nettoyage de la file locale.',
    ],
    [
        'Relevés GPS locaux non synchronisés',
        'Conservés temporairement dans une file en attendant la transmission.',
    ],
    [
        'Positions GPS transmises au serveur',
        'Conservées pendant au moins un an à compter de leur collecte, puis supprimées lorsque leur conservation n’est plus nécessaire ou requise par la loi.',
    ],
    [
        'Autres données d’exploitation et sauvegardes',
        'Conservées selon les besoins de l’exploitation et les obligations légales applicables.',
    ],
];

export default function OpsPrivacyPolicy({ supportEmail, company }: Props) {
    const contactLink = (
        <a
            href={`mailto:${supportEmail}`}
            className="font-semibold text-digital underline decoration-digital/30 underline-offset-4 hover:decoration-digital"
        >
            {supportEmail}
        </a>
    );
    const date = <time dateTime={documentDate}>{documentDateLabel}</time>;

    return (
        <>
            <Head title="Politique de confidentialité de KORA OPS" />

            <PrivacyPolicyDocument sections={toc}>
                <header className="border-b border-slate-200 pb-8 dark:border-white/10">
                    <h1 className="text-3xl font-extrabold tracking-[-0.03em] sm:text-4xl">
                        Politique de confidentialité
                    </h1>
                    <dl className="mt-5 grid gap-1 text-sm text-slate-600 dark:text-slate-300">
                        <LegalRow label="Éditeur" value={company.name} />
                        <LegalRow
                            label="Application concernée"
                            value="KORA OPS (com.koraexpress.opsmobile)"
                        />
                        <LegalRow
                            label="Version"
                            value="0.3 · Projet pour validation"
                        />
                        <LegalRow label="Première rédaction" value={date} />
                        <LegalRow label="Dernière mise à jour" value={date} />
                        <LegalRow
                            label="Rédaction du projet"
                            value="Dot, pour l’équipe projet KORA OPS"
                        />
                        <LegalRow
                            label="Entrée en vigueur"
                            value="À fixer lors de la publication"
                        />
                    </dl>
                </header>

                <Section id="responsable" title="1. Responsable du traitement">
                    <p>
                        Le responsable du traitement des données personnelles
                        est <strong>{company.name}</strong>, société représentée
                        par <strong>{company.director}</strong>.
                    </p>
                    <dl className="mt-4 grid gap-1.5 text-sm">
                        <LegalRow
                            label="Siège social"
                            value={company.address}
                        />
                        {company.rccm && (
                            <LegalRow label="RCCM" value={company.rccm} />
                        )}
                        {company.nim && (
                            <LegalRow label="NIM" value={company.nim} />
                        )}
                        <LegalRow label="Téléphone" value={company.phone} />
                        <LegalRow
                            label="Contact données personnelles"
                            value={contactLink}
                        />
                    </dl>
                </Section>

                <Section id="champ" title="2. Champ d’application">
                    <p>
                        Cette politique concerne KORA OPS, l’application
                        professionnelle réservée aux chauffeurs, convoyeurs et
                        autres agents habilités. L’application n’est pas ouverte
                        au public. Les comptes sont provisionnés par KORA.
                        L’application KORA Passager a sa propre politique.
                    </p>
                </Section>

                <Section id="donnees" title="3. Données collectées">
                    <DataTable
                        head={['Catégorie', 'Données', 'Finalité']}
                        rows={collectedData}
                    />
                </Section>

                <Section id="finalites" title="4. Finalités du traitement">
                    <ul>
                        <li>
                            authentifier les agents et leur donner accès aux
                            tournées affectées ;
                        </li>
                        <li>
                            lire les QR codes, vérifier les billets et tracer
                            l’embarquement et les descentes ;
                        </li>
                        <li>
                            suivre les véhicules et estimer la distance
                            parcourue dans les rapports d’exploitation ;
                        </li>
                        <li>
                            gérer le carnet de bord, les incidents, les
                            notifications et l’assistance.
                        </li>
                    </ul>
                </Section>

                <Section
                    id="localisation"
                    title="4 bis. Géolocalisation en service"
                >
                    <p>
                        Lorsque le suivi d’un trajet affecté est actif et que
                        vous avez accordé les autorisations Android, KORA OPS
                        relève la position précise ou approximative du terminal.
                        Le suivi peut continuer en arrière-plan ou lorsque
                        l’écran est verrouillé. Une notification Android indique
                        que le suivi est actif. Il cesse à la clôture de la
                        session, notamment lorsque l’arrivée est confirmée.
                    </p>
                    <p>
                        Les relevés sont associés au départ et à la session de
                        suivi. Si le réseau est indisponible, ils peuvent être
                        mis en file sur le terminal et transmis à KORA lors du
                        retour de la connexion.
                    </p>
                    <p>
                        Lors d’un signalement d’incident, une position
                        ponctuelle peut être jointe si Android l’autorise et
                        qu’elle est disponible. L’incident peut être signalé
                        sans position. Le retrait des autorisations dans Android
                        peut interrompre le suivi, sans supprimer les relevés
                        déjà transmis.
                    </p>
                </Section>

                <Section
                    id="destinataires"
                    title="5. Destinataires et sous-traitants"
                >
                    <DataTable
                        head={['Destinataire', 'Rôle']}
                        rows={processors}
                    />
                    <p>
                        Le suivi de flotte est visible uniquement par les agents
                        disposant des droits correspondants. Les relevés GPS
                        décrits ici servent aux opérations, pas au ciblage
                        publicitaire.
                    </p>
                </Section>

                <Section id="transferts" title="6. Transferts hors du Bénin">
                    <p>
                        Certains prestataires listés à l’article 5 peuvent
                        traiter les données sur des serveurs situés hors du
                        Bénin. Ces transferts sont limités aux données
                        strictement nécessaires à la fourniture du service
                        concerné et s’opèrent sous des garanties contractuelles
                        appropriées.
                    </p>
                </Section>

                <Section id="conservation" title="7. Durées de conservation">
                    <DataTable
                        head={['Données', 'Durée ou règle de conservation']}
                        rows={retention}
                    />
                    <p>
                        Toute demande d’effacement s’examine selon les données
                        encore nécessaires et les obligations applicables. La
                        purge des copies locales ne supprime pas les relevés
                        déjà reçus côté serveur.
                    </p>
                </Section>

                <Section id="securite" title="8. Sécurité">
                    <p>
                        L’accès nécessite un compte autorisé. Le serveur
                        contrôle l’affectation du départ avant d’accepter les
                        relevés de suivi. L’accès au suivi de flotte est
                        restreint par rôle et périmètre. En cas de perte d’un
                        terminal professionnel, avertissez votre responsable ou
                        le support KORA.
                    </p>
                </Section>

                <Section id="droits" title="9. Vos droits">
                    <p>
                        Pour demander l’accès, la rectification ou l’effacement
                        de données, ou poser une question sur leur usage,
                        écrivez à {contactLink} en précisant que la demande
                        concerne KORA OPS.
                    </p>
                </Section>

                <Section id="mineurs" title="10. Mineurs">
                    <p>
                        L’application est destinée au personnel habilité, pas à
                        l’inscription des voyageurs. Les informations de billet
                        ou de manifeste qui concernent un voyageur mineur
                        peuvent être consultées dans le cadre du contrôle
                        d’embarquement.
                    </p>
                </Section>

                <Section id="cookies" title="11. Cookies et traceurs">
                    <p>
                        L’application utilise des identifiants techniques pour
                        la session, le terminal et les notifications. La
                        présente page est publiée sur le site KORA ; ces
                        identifiants techniques de l’application sont distincts
                        des cookies du navigateur.
                    </p>
                </Section>

                <Section id="modifications" title="12. Modifications">
                    <p>
                        La version et la date de dernière mise à jour figurent
                        en haut de cette page. La politique est revue lorsque
                        les usages de KORA OPS évoluent.
                    </p>
                </Section>

                <Section id="reclamation" title="13. Réclamation">
                    <p>
                        Vous pouvez adresser une réclamation à l’
                        <a
                            className="font-semibold text-digital underline decoration-digital/30 underline-offset-4 hover:decoration-digital"
                            href="https://apdp.bj/"
                        >
                            Autorité de protection des données personnelles du
                            Bénin (APDP)
                        </a>
                        .
                    </p>
                </Section>

                <Section id="contact" title="14. Contact" last>
                    <p>
                        Pour les questions relatives aux données personnelles :{' '}
                        {contactLink} · {company.phone} · {company.address}.
                    </p>
                </Section>
            </PrivacyPolicyDocument>
        </>
    );
}
