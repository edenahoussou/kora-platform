# KORA OPS — Vente convoyeur : recouvrement et caisse agence

> Plan mis à jour. Remplace les versions précédentes.
> Décision UX actée : **une seule page — l'écran Caisse** — présente tout ce qui concerne l'agence (ventes, créances convoyeurs, reversements, Mobile Money, journal). Aucun écran « Supervision » séparé, aucun onglet dédié, aucune page de plus dans le menu.

## 1. Objectif

Compléter la PR [#397](https://github.com/edenahoussou/kora-platform/pull/397) pour garantir la traçabilité complète depuis la vente d'un billet jusqu'à la réception effective des fonds par l'agence.

Le chef d'agence ouvre **Caisse** et y voit tout : ses sessions, les ventes de son agence (guichet Web, guichet P501, convoyeurs), les créances des convoyeurs, les demandes de reversement à traiter, les dépôts Mobile Money à rapprocher, et le journal unifié de son agence.

### 1.1. Principe d'architecture

- **Le profil du vendeur détermine le circuit financier.** Agent/chef d'agence → guichet (session de caisse obligatoire, crédit immédiat). Convoyeur → circuit dédié (créance personnelle, reversement, double confirmation).
- **Le support détermine l'origine technique.** `web` ou `p501`, indépendamment du canal commercial.
- **Une seule surface de consultation agence : l'écran Caisse.** Le périmètre (personnel / agence / réseau) est déjà géré par `CashJournalQuery::journalScopedSessions` et les permissions `cash.view-agency` / `cash.view-network`.

### 1.2. Matrice de fonctionnement

| Fonctionnalité | Agent | Chef d'agence | Convoyeur | Direction / DAF |
|---|---|:---:|:---:|:---:|
| Vente guichet Web / P501 | ✅ | ✅ | — | — |
| Vente convoyeur | — | — | ✅ | — |
| Session de caisse obligatoire | ✅ | ✅ | ❌ | — |
| Voir les ventes de son agence dans Caisse | — | ✅ | — | ✅ (réseau) |
| Suivre les créances convoyeurs | — | ✅ | Personnelles | ✅ (réseau) |
| Déclarer / réceptionner un reversement | — | ✅ | — | — |
| Confirmer un reversement (côté convoyeur) | — | — | ✅ | — |
| Contester un reversement | — | ✅ | ✅ | — |
| Rapprocher le MoMo convoyeur | — | ✅ | — | ✅ (réseau) |
| Exporter le journal | Selon droits | ✅ | — | ✅ |

### 1.3. Périmètre

Backend Laravel, API REST (KORA OPS Mobile / P501), KORA OPS Web (écran Caisse + billetterie), migrations, permissions, audit, tests, documentation OpenAPI/Mintlify. Les interfaces Flutter sont un lot séparé ; les endpoints restent disponibles et documentés.

---

## 2. Existant à conserver (déjà implémenté sur la branche)

| Brique | État |
|---|---|
| Canal `onboard` = « Vente convoyeur », `counter` pour agents Web **et** P501 | Fait |
| `sale_support` (web/p501/passenger_app/unknown) + `sale_terminal_id` sur réservation et paiement | Fait |
| `seller_snapshot` (nom, rôle, agence, terminal) sur `payments` | Fait |
| `OnboardSaleGuard::channel()` : circuit selon le profil, cumul de rôles → guichet prioritaire, vendeur sans agence refusé | Fait |
| Encaissement guichet mutualisé Web/P501 via `RecordCounterSalePaymentAction` + `/api/v1/ops/cash` | Fait |
| Créances convoyeurs uniquement (`holder_type = user`, migration de garde) | Fait |
| Double confirmation ordonnée (convoyeur puis agence), rejet motivé, allocations FIFO | Fait |
| `onboard_remittance_in` + FK unique `cash_movements.onboard_remittance_id`, transaction atomique, idempotence | Fait |
| Permission `onboard-receivables.receive-cash` (chef d'agence uniquement) | Fait |
| Billetterie : colonnes Canal/Support/Vendeur/Agence, filtres, HTML/PDF | Fait |
| API mobile : ventes, créances, remises, confirmation convoyeur, MoMo | Fait |

**À supprimer** : la page `/cash/supervision`, son entrée de menu et le contrôleur dédié — leur contenu utile est rapatrié dans l'écran Caisse (voir §5 et §6).

---

## 3. Lot 1 — Journal de caisse unifié avec événements convoyeurs

Le journal `/cash` (`CashJournalQuery::operations`) est une union SQL : mouvements de caisse + événements de cycle de vie. Ajouter des **lignes de suivi convoyeur** (`kind = 'suivi'`) pour les utilisateurs autorisés (`onboard-receivables.view` ou `view-network`).

### 3.1. Événements à faire remonter

| Événement | Auteur affiché | Montant | Effet caisse |
|---|---|---|---:|
| Vente convoyeur espèces | Nom du convoyeur (snapshot) | +montant | Aucun (créance) |
| Vente convoyeur Mobile Money | Nom du convoyeur | +montant | Aucun (à rapprocher) |
| Reversement déclaré | Chef d'agence déclarant | montant | Aucun |
| Reversement confirmé convoyeur | Convoyeur | montant | Aucun |
| Reversement réceptionné | Chef d'agence | +montant | **Crédit caisse** (mouvement `onboard_remittance_in`, déjà présent) |
| Reversement rejeté | Auteur du rejet | montant | Aucun |
| MoMo vérifié / rejeté | Responsable | montant | Aucun |

Une vente convoyeur apparaît **dès l'encaissement** comme événement de suivi, avec le **nom du convoyeur** en auteur — c'est la visibilité demandée (« toutes les ventes de mon agence avec le nom de chaque convoyeur »).

### 3.2. Filtres et nature

Étendre `CashJournalQuery::NATURES` avec `suivi` et l'option « Suivi convoyeurs » dans le filtre Nature du journal :

- `all` → mouvements + cycle de vie + suivi convoyeur
- `movements` → mouvements financiers uniquement
- `lifecycle` → ouvertures/clôtures uniquement
- `suivi` → événements convoyeurs uniquement

Ajouter le canal `onboard` (libellé « Convoyeur ») aux options du filtre Canal pour ces lignes. La recherche plein texte (`q`) couvre déjà `agent_name`, `reference`, `event`.

### 3.3. Permissions et périmètre

- Les lignes convoyeur ne sont ajoutées à l'union que si l'utilisateur peut `onboard-receivables.view` (agence) ou `view-network` (réseau).
- Périmètre = `agency_id` des créances/remises, cohérent avec `journalScopedSessions` : le chef d'agence voit son agence, le DAF le réseau.
- L'export CSV du journal (`cash.export`) inclut ces lignes via la même requête.

### 3.4. Libellés

Types d'événements (français, terminologie « reversement ») :

- `onboard_sale_cash` → « Vente convoyeur espèces »
- `onboard_sale_momo` → « Vente convoyeur Mobile Money »
- `onboard_remittance_declared` → « Reversement déclaré »
- `onboard_remittance_attested` → « Reversement confirmé convoyeur »
- `onboard_remittance_in` → « Réception espèces convoyeur » (mouvement existant)
- `onboard_remittance_rejected` → « Reversement rejeté »
- `onboard_momo_verified` / `onboard_momo_rejected` → « MoMo vérifié » / « MoMo rejeté »

Statuts réutilisés : `pending` (dû / à vérifier), `posted` (soldé / réceptionné), `rejected`.

---

## 4. Lot 2 — Suivi des demandes de reversement dans Caisse

### 4.1. Panneau « Reversements »

Dans la page Caisse, pour les utilisateurs `onboard-receivables.view`, afficher une section/listing des reversements concernant son agence, au-dessus ou à côté du journal :

| Convoyeur | Montant | Déclaré le | Statut | Action |
|---|---|---:|---|---|
| Jean Agossou | 10 000 | 14/12 15:10 | En attente du convoyeur | Contester |
| Marc Dossou | 5 000 | 14/12 14:02 | À réceptionner | Réceptionner |
| Anne Sossa | 7 000 | 13/12 18:40 | Rejeté | Consulter |

Statuts dérivés des confirmations : `declared` → « En attente du convoyeur », convoyeur confirmé → « À réceptionner », confirmé + mouvement → « Réceptionné », `rejected` → « Rejeté ».

### 4.2. Actions

Réutiliser les routes web existantes `cash/recovery/*` (`remit`, `confirm`, `reject`, `verify`) et les dialogs déjà écrits (déclaration avec montant disponible recalculé serveur, confirmation avec session affichée, rejet avec motif obligatoire, vérification MoMo).

- « Déclarer un reversement » accessible depuis le panneau (sélecteur convoyeur + montant + référence).
- « Réceptionner les espèces » n'apparaît que si le responsable a une session ouverte ; sinon renvoi vers l'ouverture de caisse.
- « Vérifier / Rejeter » sur les lignes MoMo en attente.

### 4.3. Fiche convoyeur

Depuis le panneau ou une ligne du journal, ouvrir une fiche (drawer/dialog) avec :

1. **Synthèse** — ventes, espèces encaissées, reversements, encours, disponible à déclarer.
2. **Ventes et billets** — départs, voyageurs, références, montants.
3. **Reversements** — déclarations, confirmations, rejets, mouvements.
4. **Mobile Money** — dépôts déclarés, vérifications, anomalies.

Totaux sur l'ensemble des données ; pagination uniquement sur les listes détaillées. Endpoint de synthèse à ajouter (`GET /cash/conductors/{uuid}/summary` ou équivalent Inertia).

---

## 5. Lot 3 — Suppression de la page Supervision

- Supprimer `resources/js/pages/cash-supervision.tsx`, `CashSupervisionController`, la route `cash/supervision` et l'entrée « Supervision financière » de `use-ops-navigation.ts`.
- Conserver `CashSupervision` (service de rapport) **uniquement si** sa logique de synthèse est réutilisée pour la fiche convoyeur (§4.3) ; sinon la supprimer aussi.
- Le bouton « Journal et convoyeurs » de `cash.tsx` et `permissions.canSupervise` sont retirés : tout est dans la page.
- La vue réseau (DAF/direction) est assurée par le **même écran Caisse** : `journalScopedSessions` retourne déjà toutes les sessions pour `cash.view-network`, et les lignes convoyeur du §3 suivent le même périmètre.

---

## 6. Lot 4 — Corrections du travail non commité

Avant commit :

1. `CashSupervision` : « Entrées » ne doit compter que les paiements `method = Cash` (le MoMo guichet a `cash_session_id` mais ne rentre pas en espèces).
2. Supprimer la migration vide `2026_12_14_144358_distinguish_manual_deposit_references_from_provider_checkouts.php`.
3. Filtre `support` : ajouter `passenger_app` aux valeurs acceptées.
4. `VerifyOnboardMomoAction` : exiger `onboard-receivables.manage` (aligner sur le FormRequest web).
5. Terminologie : « reversement » partout (déjà appliqué aux libellés visibles).

---

## 7. Lot 5 — Points d'attention backend inchangés

- Concurrence réception/clôture : la session est verrouillée (`lockForUpdate`) dans `creditCash` ; `CloseCashSessionAction`/`ForceCloseCashSessionAction` doivent rester compatibles — tests PostgreSQL à prévoir.
- Le mouvement `onboard_remittance_in` est exclu des calculs de CA (type dédié, hors `counter_sale_*`).
- Les remises déclarées ne bloquent pas la clôture (aucun mouvement tant que non confirmées).
- `openCashSession` exige une session du jour de l'agent — une remise confirmée après minuit sans nouvelle session est refusée (comportement voulu : nouvelle session valide requise).

---

## 8. Plan de tests

### 8.1. Fonctionnels

- Journal Caisse d'un chef d'agence : une vente convoyeur espèces et une vente convoyeur MoMo apparaissent avec le nom du convoyeur, sans crédit de caisse.
- Ventes guichet Web/P501 de l'agence visibles dans le même journal (mouvements existants).
- Filtre Nature = « Suivi convoyeurs » : seules les lignes convoyeur.
- Panneau reversements : déclaration → « En attente du convoyeur » → « À réceptionner » → « Réceptionné » après double confirmation.
- Réception sans session : refus, aucun mouvement.
- Rejet avec motif : montant libéré, ligne « Rejeté » visible.
- MoMo : vérification soldant la créance sans mouvement de caisse ; rejet visible comme anomalie.
- Agent d'agence : aucune ligne convoyeur ni panneau reversements (permissions).
- DAF : périmètre réseau dans le même écran.
- Convoyeur muté d'agence : ses anciennes créances restent visibles chez l'agence d'origine.

### 8.2. PostgreSQL (concurrence)

- Deux réceptions simultanées → un seul `cash_movement` (unicité FK).
- Réception vs clôture simultanées.
- Deux remises partielles sur une même créance.
- Confirmation et rejet simultanés.
- Deux ventes même référence opérateur MoMo.
- Deux décisions MoMo concurrentes.

### 8.3. Gates

`composer test`, `composer test:pgsql`, Pint, PHPStan, `npm run lint:check`, `npm run types:check`, `npm run build`, OpenAPI + Mintlify à jour.

---

## 9. Documentation

- `CONTEXT.md` : ajouter canal commercial, support de vente, vendeur effectif, guichet sur terminal, créance convoyeur, **reversement d'espèces**, réception en caisse, rapprochement Mobile Money.
- `docs/adr/` : ADR « séparation canal commercial / support technique / responsabilité financière » + double confirmation et agence historique.
- Mintlify `onboard-sales` : ordre obligatoire des confirmations, endpoints caisse commun, statuts de reversement.
- OpenAPI : régénérer après stabilisation des contrats.

---

## 10. Ordre d'exécution

| Phase | Travail | Sortie |
|---|---|---|
| 1 | Correctifs Lot 4 (§6) + commit du travail supervision existant | Base propre |
| 2 | Journal unifié : jambes `suivi` convoyeur + filtre Nature + canal | Ventes convoyeurs visibles dans Caisse |
| 3 | Panneau reversements + actions + fiche convoyeur | Recouvrement opérationnel dans Caisse |
| 4 | Suppression page Supervision + nav + routes | Une seule page Caisse |
| 5 | Tests fonctionnels + concurrence pgsql | Critères §8 |
| 6 | CONTEXT.md, ADR, OpenAPI, Mintlify | Doc à jour |
| 7 | Recette navigateur multi-profils + gates complètes | PR #397 prête |

**Résultat attendu : le chef d'agence ouvre Caisse et y voit tout ce qui concerne son agence — ventes, créances, reversements à traiter, MoMo à rapprocher — avec le nom de chaque convoyeur, sans écran supplémentaire.**
