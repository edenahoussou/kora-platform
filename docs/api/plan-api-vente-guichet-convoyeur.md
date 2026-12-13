# Plan API — Vente guichet (app Convoyeur = agent au comptoir)

> Statut : **branchement provisoire sur l'API de l'app passager** (depuis
> le 2026-12-10). L'app convoyeur appelle `bus/cities`, `bus/itineraries`,
> `bus/departures/{uuid}/seats`, `bus/itinerary-quotes`,
> `bus/itinerary-holds` (payeur = premier voyageur),
> `bookings/{uuid}/passengers`, `payments/methods`, `payments/initiate` et
> `payments/{uuid}/verify` (`GuichetSaleRepositoryImpl`). Limites tant que
> le backend ne publie pas de routes guichet convoyeur : **pas d'espèces**
> (Mobile Money à valider sur le téléphone du payeur uniquement), canal
> `Mobile` posé par le serveur (vente non attribuée au guichet), tenue de
> place = délai de l'app passager. Le dépôt de démonstration reste
> derrière `--dart-define=VENTE_GUICHET_DEMO=true`. Voir aussi le lot à
> bord : `plan-api-vente-a-bord-convoyeur.md`.

## 1. Intention

Le convoyeur ne vend pas seulement à un voyageur qui monte en route : il
doit aussi **composer et vendre n'importe quel trajet**, comme un agent au
guichet KORA — recherche ville/ville/date, choix d'un départ, place(s),
voyageur(s), paiement, avec **réservation** (tenue sans encaissement
immédiat) **et vente** (encaissement).

Comme pour la vente à bord : **le serveur tranche tout**. Le terminal
compose la recherche, affiche ce qu'on lui répond, et n'invente ni départ,
ni prix, ni disponibilité.

## 2. Parcours

1. **Recherche** — ville de départ, ville d'arrivée, date, nombre de places.
2. **Départs** — la liste des départs qui desservent ce trajet ce jour-là.
3. **Place(s)** — plan de salle du départ choisi, une place par voyageur.
4. **Voyageur(s)** — identité (voir § formulaire international ci-dessous).
5. **Tarif** — figé par le serveur.
6. **Réserver** *ou* **Vendre** — tenue de place, ou encaissement confirmé.
7. **Billet / réservation** — émis par le serveur.

## 3. Le contrat serveur

### 3.1 Canal

Les réservations créées par ce parcours portent un canal **guichet /
counter** (distinct de `Mobile` qu'estampille `ItineraryController`, et de
la vente à bord). C'est ce qui permet au back-office de distinguer une
vente comptoir d'une vente en ligne ou à bord, et d'attribuer la recette au
convoyeur-agent.

### 3.2 Auth

Mêmes jetons que le reste de l'app convoyeur (`opsDioClient`) : l'agent est
un opérateur KORA authentifié, pas un voyageur. Les routes vivent sous le
namespace ops.

### 3.3 À créer — la recherche

```
GET  ops/guichet/cities
GET  ops/guichet/departures?from_city=<uuid>&to_city=<uuid>&date=<YYYY-MM-DD>&seats=<n>
```

- `cities` : les villes desservies (uuid, nom, région facultative).
- `departures` : les départs du trajet, avec pour chacun — uuid, ligne,
  gamme (classique/confort/vip), heure de départ et d'arrivée, prix,
  devise, places totales et **places encore vendables** sur le tronçon
  `from_city → to_city`, plus les **uuid d'arrêts** d'origine et de
  destination (dont la suite du parcours a besoin).
- Liste vide = résultat (aucun départ), pas une erreur.

### 3.4 Réutilisé tel quel — siège → billet

À partir du choix d'un départ, le parcours est **identique à la vente à
bord** et réutilise son namespace par départ
(`ops/departures/{uuid}/onboard-sale/*`, voir l'autre plan) : sièges
vendables sur le tronçon, devis, tenue de place (`hold` avec
**idempotency-key obligatoire**), encaissement (`settle` + polling du
statut) et billet. La seule différence fonctionnelle est la **réservation
sans encaissement** (ci-dessous).

### 3.5 À créer / confirmer — réserver sans encaisser

La tenue de place (`hold`) existe déjà pour la vente à bord et retient le
siège sous idempotency-key. Le guichet doit pouvoir **s'arrêter là** : une
réservation payable plus tard, avec sa référence et son échéance de tenue,
sans passer par `settle`. À préciser côté serveur : durée de tenue,
politique d'expiration, et reprise de l'encaissement sur une réservation
tenue.

### 3.6 Formulaire voyageur — international (hors Bénin)

Le formulaire reprend celui de l'app passager. Sur un trajet **hors
Bénin** (au moins un arrêt dans un autre pays), le serveur exige les champs
du manifeste frontière (p.ex. numéro de pièce / passeport). Le **numéro de
téléphone est saisi avec indicatif pays**. Le serveur reste juge des champs
obligatoires selon le trajet ; l'app les présente, il les valide.

## 4. Écrans — `lib/features/vente_guichet/presentation/`

Incrément 1 (livré) : `vente_guichet_page` (hôte), `guichet_recherche_view`
(recherche + nombre de places), `guichet_departs_view` (liste), 
`guichet_siege_view` (plan de bus multi-sièges), `guichet_city_picker`,
`guichet_progress`. Monde visuel **design-system** (mêmes composants que le
passager).

Incréments suivants : voyageur (formulaire international + indicatif),
tarif, encaissement (réserver / vendre), billet / réservation.

## 5. Hors périmètre

- Aucune route backend créée dans ce lot (règle AGENTS : backend non
  modifié ici). Ce document est le contrat à implémenter côté serveur.
- Le choix du mode de paiement reste une décision serveur.
