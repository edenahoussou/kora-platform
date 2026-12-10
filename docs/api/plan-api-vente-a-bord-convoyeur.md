# Plan API — Vente de billets à bord (app Convoyeur)

> Ticket : **[App Convoyeur] Vendre et enregistrer des billets à bord pendant un trajet**.
> Source : lecture du code existant — `apps/kora-ops-mobile`, `apps/kora-app-passenger`,
> et `apps/kora-ops-web` (`routes/api.php`, modules `Booking`, `Payments`, `Departures`).
> Périmètre de ce document : le contrat serveur dont l'app Convoyeur a besoin, et
> l'inventaire écran par écran.
> **Le front est livré seul.** Les endpoints marqués « à créer » ne sont pas écrits dans
> cette branche ; ils sont spécifiés ici pour être livrés côté `kora-ops-web`.

---

## 1. Ce que la lecture du code établit

Trois faits décident de toute la suite.

**L'app Convoyeur et l'app Passager ne partagent pas d'interface.** Elles partagent
`packages/flutter-networking`, et rien d'autre : le convoyeur n'a pas
`flutter-design-system` dans son `pubspec.yaml`, il a son propre thème (`lib/app/theme/`)
et ses propres widgets (`lib/core/widgets/`). « Réutiliser les écrans du parcours
d'achat » ne peut donc pas vouloir dire importer ces écrans — ils ne compileraient pas.
Voir § 4.

**Le convoyeur s'authentifie avec le même Sanctum que le voyageur.** `/api/v1/auth/login`
est commun ; les routes terrain ajoutent `ops.session` par-dessus. Un convoyeur connecté
peut donc appeler les endpoints d'achat du voyageur dès aujourd'hui — c'est ce qui rend
la réutilisation du backend possible, et c'est aussi ce qui la rend dangereuse sans les
garde-fous du § 3.2.

**Le départ affecté porte déjà presque tout.** `GET /api/v1/ops/departures/{uuid}`
(`OpsDepartureResource`) renvoie le `status`, les **arrêts ordonnés** (`uuid`, `name`,
`city`, `country`, `order`), le **plan de sièges** (`grid`, `code`, `status`, `sellable`)
et l'**équipage** dont le `conductor`. Le convoyeur n'a donc rien à rechercher :
l'écran de vente part du départ déjà sélectionné (`SelectedDepartCubit`).

---

## 2. Parcours utilisateur

```
[Manifeste du départ géré]
    └─ « Vendre un billet »
        → [Segment]      montée + descente parmi les arrêts restant à desservir
        → [Siège]        plan du bus, disponibilité calculée sur CE segment
        → [Voyageur]     formulaire passager : identité, téléphone à indicatif,
                         champs frontière si ligne internationale
        → [Tarif]        prix figé par le serveur, affiché avant encaissement
        → [Encaissement] modes lus du serveur, jamais codés en dur
        → [Billet]       référence serveur + impression thermique P501
```

Le parcours n'affiche jamais « payé » ni « billet émis » avant que le serveur l'ait
confirmé. L'écran d'encaissement reste en attente explicite tant que le paiement n'est
pas `confirmed`.

---

## 3. Le contrat serveur

### 3.1 Où se fait la réutilisation : dans le serveur, pas dans l'URL

Le terminal **n'appelle pas** les URL du parcours voyageur. Il appelle un namespace qui
lui est propre, `ops/departures/{departure}/onboard-sale/*`, et c'est le serveur qui
délègue en interne aux actions déjà écrites.

La raison est le § 3.2. Les garde-fous — convoyeur affecté, départ en cours, segment
encore valide — ont besoin du contexte du départ et de la session terrain. Si le terminal
tapait `POST /bus/itinerary-holds`, il n'y aurait que deux façons de les appliquer :
durcir le chemin voyageur, donc **toucher à l'app passager livrée et en production**, ou
ne pas les appliquer du tout. Un namespace dédié évite ce choix : le chemin voyageur ne
bouge pas, et la vente à bord porte ses propres règles.

Ce qui est réutilisé, et qui n'a donc pas à être réécrit côté serveur :

| Brique serveur existante | Rôle dans la vente à bord |
|---|---|
| `OpsDepartureResource` (`GET /ops/departures/{uuid}`) | Départ, arrêts ordonnés, plan de sièges, équipage — déjà appelé par l'app |
| `BusDepartureController::seats` | Disponibilité des sièges **sur le segment** |
| `CalculateItineraryQuoteAction` | Prix figé du segment |
| `CreateItineraryHoldAction` | Retenir le siège — **clé d'idempotence déjà obligatoire** |
| `ResolvePayerContextAction` | Rattacher le billet au voyageur par son téléphone |
| `PaymentManager::catalog()` | Catalogue des modes d'encaissement |
| `InitiatePaymentAction`, `VerifyPaymentAction` | Encaissement et confirmation |
| `TicketController` / émission | Billets émis |

Deux points méritent d'être soulignés.

`CreateItineraryHoldAction` **exige déjà** une clé d'idempotence :
`CreateItineraryHoldAction` lève une `ValidationException` quand elle manque, et retrouve
la réservation existante quand la clé a déjà servi. Le critère « une nouvelle tentative ne
duplique ni le billet ni la vente » est donc tenu par le serveur au niveau du hold. Il
reste à l'étendre à la confirmation d'encaissement (§ 3.4).

`GET /payments/methods` renvoie un catalogue descriptif — `code`, `label`, `enabled`,
`requires`, `interaction`, `verification`, `polling_interval_seconds`. **L'app Convoyeur
lit ce catalogue et construit son écran d'encaissement à partir de lui.** Le mode retenu
pour la vente à bord est une décision backend : le jour où le serveur publie `cash`, ou
restreint le catalogue au canal `onboard`, l'app le prend sans changement de code.

### 3.2 À créer — les garde-fous

Le périmètre dit « conserver les contrôles serveur d'affectation du convoyeur, de validité
du segment et de disponibilité ». Ces contrôles **n'existent pas** sur le chemin voyageur :

- `ItineraryQuoteRequest::authorize()` et `ItineraryHoldRequest::authorize()` se contentent
  de `$this->user() !== null` ;
- `CalculateItineraryQuoteAction` n'a aucune garde de statut de départ ;
- `CreateSeatHoldAction` et `ApplyItinerarySeatHoldAction` ne vérifient que `$seat->sellable`
  et `SeatStatus::Active` ;
- le filtre `status = scheduled` n'existe que dans `ItinerarySearchService` — donc dans la
  **recherche**, que le convoyeur n'utilise pas.

Un convoyeur non affecté, un départ déjà arrivé ou un segment déjà desservi passeraient
aujourd'hui sans obstacle. Il faut donc, sur le chemin de la vente à bord :

1. **Affectation** — l'utilisateur est le `conductor` du départ (`departures.conductor_id`,
   posé par `AssignDepartureCrewAction`), ou porte une permission d'exception.
2. **Départ en cours** — `status` ∈ { `boarding`, `departed` }. Un départ `arrived` ou
   `cancelled` refuse la vente.
3. **Segment encore valide** — l'arrêt de montée n'est pas déjà desservi.
4. **Session terrain** — `ops.session`, comme les autres routes convoyeur.

### 3.3 À créer — les segments vendables

Le front ne peut pas deviner où en est le bus. `OpsDepartureResource` donne les arrêts,
pas la progression.

```http
GET /api/v1/ops/departures/{departure}/onboard-sale/segments
```

```json
{
  "data": {
    "sellable": true,
    "reason": null,
    "currentStopUuid": "uuid-bohicon",
    "stops": [
      { "uuid": "uuid-cotonou",  "name": "Cotonou",  "order": 1, "boardable": false, "served": true  },
      { "uuid": "uuid-bohicon",  "name": "Bohicon",  "order": 2, "boardable": true,  "served": false },
      { "uuid": "uuid-dassa",    "name": "Dassa",    "order": 3, "boardable": true,  "served": false },
      { "uuid": "uuid-parakou",  "name": "Parakou",  "order": 4, "boardable": false, "served": false }
    ]
  }
}
```

`sellable: false` porte un `reason` lisible (`departure_arrived`, `not_assigned`,
`sale_closed`) que l'app affiche tel quel plutôt qu'un message générique. Le dernier arrêt
n'est jamais `boardable` : on n'y monte pas.

### 3.3 bis — Le namespace complet

Tout est sous `/api/v1/ops/departures/{departure}/onboard-sale`, gardé par
`auth:sanctum` + `ops.session` + les règles du § 3.2. C'est le contrat que l'app Convoyeur
appelle dans cette branche.

| Méthode | Chemin | Rôle |
|---|---|---|
| `GET` | `/segments` | Arrêts encore vendables, et si la vente est ouverte |
| `GET` | `/seats?origin_stop_uuid=&destination_stop_uuid=` | Sièges vendables sur le segment |
| `POST` | `/quotes` | Prix figé du segment |
| `POST` | `/holds` | Retenir le siège au nom du voyageur (clé d'idempotence obligatoire) |
| `GET` | `/payment-methods` | Modes d'encaissement acceptés pour cette vente |
| `POST` | `/settle` | Demander l'encaissement |
| `GET` | `/settlements/{payment}` | Où en est l'encaissement |
| `GET` | `/reservations/{reservation}/tickets` | Billets émis |

Corps de `POST /holds` — `passengers[]`, un objet par siège, **mêmes clés que l'app
passager** (`POST bookings/{uuid}/passengers`) :

| Clé | Quand | Remarque |
|---|---|---|
| `seat_code` | toujours | Siège occupé par ce voyageur |
| `full_name` | toujours | Conservé pour compatibilité |
| `first_name`, `last_name` | toujours | Séparés pour le manifeste frontière |
| `phone` | toujours | Indicatif pays compris |
| `email` | si saisi | Envoi du billet |
| `document_type` | si saisi | `national_id`, `biometric_card`, `passport`, `consular_card` |
| `document_number` | si saisi | Pièce facultative côté app : le serveur reste juge |
| `nationality` | ligne internationale | Code ISO (`BJ`, `TG`…) |
| `birth_date` | ligne internationale | `Y-m-d`, sans heure |
| `yellow_fever_vaccinated` | toujours | Booléen déclaratif ; « non » est une réponse |

Le serveur décide quels champs sont obligatoires selon le trajet ; l'app les présente et
n'envoie un champ du manifeste que s'il est renseigné.

Le canal `Onboard` et l'identité du convoyeur sont posés **par le serveur**, à partir de
la session et du départ. Le client ne les envoie jamais : un terminal ne doit pas pouvoir
déclarer lui-même au nom de qui la recette est comptée.

### 3.4 À créer — l'encaissement et la recette

Deux manques, de nature différente.

**Le canal.** `ReservationChannel` connaît `Online`, `Counter`, `Mobile`, `Ops`,
`CompanyPortal` — pas la vente à bord. `ItineraryController` code en dur
`ReservationChannel::Mobile` (lignes 294 et 367). Le critère « attribution identifiable à
la vente à bord et au convoyeur » impose une valeur `Onboard`, posée par le serveur à
partir du contexte, **jamais** envoyée par le client.

**L'encaissement.** `InitiatePaymentRequest` n'accepte que `mobile_money`, `card`,
`wallet`. Le liquide n'existe que sur la vente guichet, qui est **web/Inertia
uniquement** — il n'y a aucune route `sale` sur `/api/v1`.

À noter : `PaymentMethod` comporte **déjà** `Cash`. Le modèle de données sait encaisser du
liquide ; c'est la validation de l'API qui l'interdit. Le coût est celui d'une règle et
d'une caisse, pas d'un schéma.

Si le client retient les espèces, il faut en plus une caisse convoyeur. La caisse guichet
(`resolveOpenCashSession()`, `CounterSaleController`) est indexée sur
`agent_id` + `agency_id` + `business_date` : elle suppose une agence, qu'un bus en route
n'a pas. C'est le chantier le plus lourd du ticket, et le seul qui conditionne « suivre
les recettes en temps réel ».

```http
POST /api/v1/ops/departures/{departure}/onboard-sale/settle
```

```json
{
  "reservation_uuid": "uuid",
  "method": "cash",
  "amount_received": 5000,
  "idempotency_key": "uuid-v4-genere-par-le-terminal"
}
```

La réponse ne vaut confirmation que si elle porte `status: "confirmed"` et la référence du
billet. **Même clé, même réponse** : rejouer après une coupure ne doit ni émettre un second
billet ni compter la recette deux fois.

### 3.5 Effet de bord à traiter

`GET /tickets/mine` filtre sur `created_by_user_id` **ou** `payer_user_id`
(`TicketController`, lignes 107–127). Un billet vendu à bord par le convoyeur
atterrirait dans ses propres « Mes billets » s'il ouvrait l'app passager. À exclure par le
canal `Onboard`.

### 3.6 Fragilité relevée au passage

`ItineraryHoldRequest` déclare `payer.type`, `payer.user_uuid` et
`payer.company_account_uuid`, **mais pas `payer.phone`** — or `payer()` renvoie
`$this->input('payer', ...)` brut, et `ResolvePayerContextAction` crée un compte voyageur
à partir de ce téléphone non validé. La vente à bord reposera entièrement sur ce champ :
il doit être validé avant.

---

## 4. Inventaire des écrans

### 4.1 Ce qui se réutilise réellement

Les écrans d'achat du voyageur (`seats_page.dart` 605 lignes, `passenger_form_page.dart`
1098, `summary_page.dart` 916) vivent dans un autre projet Flutter et dépendent d'un design
system que l'app Convoyeur n'a pas. Ce qui se transpose est **la logique**, pas les pixels :

| Repris de l'app Passager | Comment |
|---|---|
| La séquence devis → hold → voyageur → paiement → billet | Identique, mêmes endpoints |
| Les DTO et le parsing des réponses | Transposés dans `features/vente_bord/data/models/` |
| La gestion de l'expiration du hold | Même logique de décompte |
| Les règles d'identité voyageur (champs frontière sur ligne internationale) | Même formulaire, mêmes clés envoyées |

Ce qui ne se transpose pas, et pourquoi : recherche d'itinéraire et choix de date (le
départ est connu), compte entreprise et Wallet (sans objet à bord), code promo et remise
groupe (hors périmètre), aller-retour (une vente à bord est un aller simple).

### 4.2 Écrans existants de l'app Convoyeur à adapter

| Écran | Adaptation |
|---|---|
| `manifeste_page.dart` | Point d'entrée : action « Vendre un billet » sur le départ géré |
| `printing/` | Impression thermique du billet vendu — adapter la charge d'impression |

### 4.3 Écrans créés — `lib/features/vente_bord/presentation/`

**Une page, six étapes** — et non six routes empilées. Une vente en cours tient un siège
retenu et, passé l'encaissement, de l'argent reçu : un retour arrière machinal ne doit pas
pouvoir la faire disparaître. L'état vit dans un seul écran, dont la sortie est explicite
et confirmée dès que le serveur a quelque chose en main.

| Fichier | Rôle |
|---|---|
| `pages/vente_bord_page.dart` | Hôte du parcours, sortie confirmée, refus serveur affiché tel quel |
| `widgets/vente_segment_view.dart` | Montée et descente parmi les arrêts restant à desservir |
| `widgets/vente_siege_view.dart` | Places vendables **sur ce segment** |
| `widgets/vente_voyageur_view.dart` | Identité du voyageur, réduite au nécessaire |
| `widgets/vente_tarif_view.dart` | Prix figé par le serveur, avant encaissement |
| `widgets/vente_encaissement_view.dart` | Modes lus du serveur, attente de confirmation |
| `widgets/vente_billet_view.dart` | Référence serveur, impression thermique, vente suivante |

La grille des places est propre à la vente, et non `SeatMap` du cœur de l'app : celle-ci
porte la sémantique de la descente anticipée (« libéré à partir de Bohicon »). La question
ici est autre — ce siège est-il vendable entre ces deux arrêts ? Réutiliser l'autre grille
aurait donné une légende fausse au convoyeur.

L'impression, elle, réutilise l'existant tel quel : `PrintTicket` et `TicketPayload`.

---

## 5. Hors périmètre de ce lot

La vente hors ligne. Le périmètre l'écarte explicitement — et c'est cohérent : une vente
exige un prix figé, un siège retenu et une confirmation d'encaissement, trois choses que le
terminal ne peut pas décider seul sans risquer de vendre deux fois le même siège. L'app
refuse la vente hors connexion plutôt que de la mettre en file.
