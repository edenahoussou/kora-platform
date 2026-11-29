# KORA Platform

[![CI](https://github.com/edenahoussou/kora-platform/actions/workflows/ci.yml/badge.svg)](https://github.com/edenahoussou/kora-platform/actions/workflows/ci.yml)
![PHP 8.4](https://img.shields.io/badge/PHP-8.4-777BB4?logo=php&logoColor=white)
![Laravel 13](https://img.shields.io/badge/Laravel-13-FF2D20?logo=laravel&logoColor=white)
![React 19](https://img.shields.io/badge/React-19-61DAFB?logo=react&logoColor=black)
![TypeScript 5](https://img.shields.io/badge/TypeScript-5-3178C6?logo=typescript&logoColor=white)
![Inertia 3](https://img.shields.io/badge/Inertia-3-9553E9?logo=inertia&logoColor=white)
![Tailwind CSS 4](https://img.shields.io/badge/Tailwind-4-06B6D4?logo=tailwindcss&logoColor=white)
![Vite 8](https://img.shields.io/badge/Vite-8-646CFF?logo=vite&logoColor=white)
![Flutter](https://img.shields.io/badge/Flutter-3.12-02569B?logo=flutter&logoColor=white)
![PostgreSQL 16](https://img.shields.io/badge/PostgreSQL-16-4169E1?logo=postgresql&logoColor=white)
![Redis 7](https://img.shields.io/badge/Redis-7-DC382D?logo=redis&logoColor=white)
![Tests](https://img.shields.io/badge/tests-Pest%20%C2%B7%20PHPStan%20%C2%B7%20Pint-4C1D95)

Monorepo de la plateforme KORA. Le MVP KORA BUS est livre et en exploitation. Le Wallet, la fidelite et le reseau KORA POINT sont egalement sortis en production ; le chantier en cours est KORA Colis interurbain.

## Etat du projet

| Phase | Contenu | Statut |
| --- | --- | --- |
| 1 - KORA BUS (MVP) | Recherche, reservation, vente guichet, inventaire par segment, tarification dynamique, paiement, billet signe Ed25519, fiscalisation MECeF, caisse, embarquement P501 hors ligne, GPS bus, liberation et revente de sieges | Livre et en exploitation |
| 2 - Wallet & fidelite | Compte voyageur, Wallet cash, points, holds, recharges Mobile Money, remboursements exclusivement en Wallet, parrainage, versions de regles de fidelite | Livre et en exploitation ; durcissement des cas limites en cours (ADR 0024 a 0026) |
| 2 - KORA POINT | Reseau de distribution partenaire, espace partenaire web, visites terrain, PLV, commissions et reversements | Livre et en exploitation (ADR 0021 a 0023) |
| 3 - KORA Colis | Envois interurbains hub a hub sur depart Bus direct, pesee, tarification, paiements partages, etiquette QR et code de retrait | En cours de livraison : socle et parcours d'envoi merges sur `main` (ADR 0028) |

Hors perimetre actuel : KORA Ride, KORA Driver, collecte et livraison a domicile (phase VTC), comptabilite SYSCOHADA complete, RH, paie et flotte avancee. Toute extension de perimetre passe par un ADR ou un ticket de changement formel, puis met ce tableau a jour.

Les livraisons sont tracees par les tags `v1.0.x`. Chaque fusion sur `main` part automatiquement en staging ; la production se deploie sur tag.

## Structure

- `apps/kora-ops-web`: Laravel 13, React, TypeScript et Inertia pour KORA OPS Web et l'API REST.
- `apps/kora-app-passenger`: application Flutter client Bus et Wallet dans KORA App.
- `apps/kora-ops-mobile`: application Flutter Android/P501 pour chauffeur et convoyeur.
- `packages`: contrats et packages partages.
- `docs`: contexte, ADR, API, delivery et runbooks.
- `infra/docker`: services locaux PostgreSQL et Redis.

## Modules metier

Le backend est un monolithe modulaire DDD. Les modules de la plateforme vivent dans `apps/kora-ops-web/app/Modules` :

- Socle Bus : `BusNetwork`, `Departures`, `SeatInventory`, `DynamicPricing`, `Booking`, `Payments`, `Ticketing`, `Fiscalization`, `Boarding`, `Cash`, `FleetLite`, `Sync`, `Tracking`.
- Colis : `Parcels`.
- Compte et distribution : `IdentityAccess`, `Passengers`, `Wallet`, `KoraPoints`, `CompanyAccounts`, `AppDistribution`.
- Exploitation et pilotage : `AssistedBooking`, `Support`, `Notifications`, `Audit`, `Settings`, `Monitoring`, `Expenses`, `Finance`, `Profitability`, `Dashboard`.

## Demarrage local

```bash
cd /var/www/html/kora-platform
docker compose up -d kora-ops-web
cd apps/kora-ops-web
cp .env.example .env
php artisan key:generate
php artisan migrate
npm run build
composer test
```

## Documentation

- `CONTEXT.md`: glossaire metier et perimetre de reference.
- `docs/adr`: decisions d'architecture et de perimetre.
- `docs/api`: contrats API et specification OpenAPI.
- `docs/runbooks`: deploiement, CI/CD, developpement local, releases mobiles.
- `docs/delivery`: guides de recette et decisions de sprint.

## Signature des billets (Ed25519)

Les QR codes des billets sont signes avec **Ed25519** (libsodium, asymetrique). Le serveur signe avec la cle privee (`KORA_TICKET_SIGNING_PRIVATE_KEY`), le P501 verifie hors ligne avec la cle publique (`KORA_TICKET_SIGNING_PUBLIC_KEY`). La cle publique peut etre distribuee ouvertement sans risque.

- Exporter la cle publique pour le P501 : `php artisan tickets:public-key`
- Generer une nouvelle paire de cles : voir `AGENTS.md` > Ticket QR Signing.
- Implementation : `apps/kora-ops-web/app/Modules/Ticketing/Actions/BuildTicketQrPayloadAction.php`
