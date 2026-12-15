# Caisse et encaissement au guichet — contrat API proposé pour KORA OPS Mobile

Statut : **proposé**. Ces routes n'existent pas encore dans `apps/kora-ops-web`.
L'app convoyeur les appelle déjà en dev et en staging. Tant que
`GET /api/v1/ops/cash/session` répond 404, elle garde le paiement Mobile Money
existant (passerelle, sur le téléphone du payeur). Elle passe seule à la caisse
dès que la route répond, sans nouvelle version de l'app.
`--dart-define=GUICHET_CAISSE=false` coupe la caisse. Avec
`VENTE_GUICHET_DEMO=true`, l'app utilise des dépôts de démonstration en mémoire.
La caisse et la démo restent coupées en production.

## Pourquoi

Le convoyeur vend au guichet comme un agent d'agence. Le guichet web exige une
caisse ouverte du jour et encaisse au comptoir, en espèces ou en Mobile Money
reçu sur un compte de l'agence. Chaque encaissement entre dans la session de
caisse. Aujourd'hui, l'app vend par l'API passager (`bus/*`, `bookings/*`,
`payments/*`). Ces ventes ne passent par aucune caisse et n'acceptent pas les
espèces.

Le contrat ci-dessous reprend les règles et les champs de la caisse web
(`CashSessionController`, `StoreCashSessionRequest`, `CloseCashSessionRequest`)
et de l'encaissement guichet (`StoreCounterSalePaymentRequest`). Il les expose
sous l'auth mobile : `auth:sanctum`, `ops.session` et `X-Terminal-Serial`.

## 1. Lire sa caisse

`GET /api/v1/ops/cash/session`

```json
{
  "data": {
    "session": {
      "uuid": "…",
      "status": "open",
      "business_date": "2026-12-13",
      "opened_at": "2026-12-13T07:30:00Z",
      "submitted_at": null,
      "cash_register": { "uuid": "…", "code": "GUI-01", "label": "Guichet 1" },
      "ledgers": [
        { "uuid": "…", "kind": "cash", "opening_balance": 5000,
          "inflows": 2600, "outflows": 0, "actual_balance": null, "account": null },
        { "uuid": "…", "kind": "mobile_money", "opening_balance": 0,
          "inflows": 5200, "outflows": 0, "actual_balance": null,
          "account": { "uuid": "…", "network": "mtn_momo", "label": "MTN agence",
                       "account_identifier": "01 97 •• •• 12" } }
      ]
    },
    "accounts": [ { "uuid": "…", "network": "mtn_momo", "label": "MTN agence",
                    "account_identifier": "01 97 •• •• 12" } ],
    "registers": [ { "uuid": "…", "code": "GUI-01", "label": "Guichet 1" } ],
    "can_open": true
  }
}
```

Règles de lecture :
- `session` vaut la session ouverte de l'agent, sinon la dernière en attente de validation (`pending_approval`), sinon `null`.
- `status` vaut `open`, `pending_approval` ou `closed`.
- `accounts` contient les comptes Mobile Money actifs de l'agence de l'agent. Le web les renvoie déjà sous la clé `mobileMoneyAccounts`.
- `registers` contient les caisses `counter` actives que l'agent peut ouvrir. Le web les renvoie déjà sous la clé `cashRegisters`.
- `can_open` est la règle `Gate::allows('create', CashSession::class)`.

## 2. Ouvrir

`POST /api/v1/ops/cash/sessions`, en `multipart/form-data`. Les champs sont ceux de `StoreCashSessionRequest`.

| Champ | Règle |
|---|---|
| `cash_register_uuid` | uuid, facultatif |
| `ledgers[i][kind]` | `cash` ou `mobile_money` |
| `ledgers[i][account_uuid]` | uuid du compte Mobile Money ; absent pour les espèces |
| `ledgers[i][opening_balance]` | entier ≥ 0 |
| `ledgers[i][opening_comment]` | facultatif, 2000 caractères au plus |
| `ledgers[i][evidence]` | photo jpg/png/webp, 5 Mo au plus |
| `ledgers[i][evidence_captured_at]` | ISO-8601, contrôlé par `RecentCameraCapture` |

L'app envoie toujours un compte espèces plus un compte par élément de `accounts`. Les photos sont prises à l'instant, avec l'appareil photo uniquement.

Réponse `201` : `{ "data": { "session": { … } } }`, au même format qu'en 1.
Une erreur `422` porte un `message` lisible, que l'app affiche tel quel.

## 3. Fermer

`POST /api/v1/ops/cash/sessions/{session}/close`, en `multipart/form-data`. Les champs sont ceux de `CloseCashSessionRequest`.

| Champ | Règle |
|---|---|
| `ledgers[i][uuid]` | uuid du compte de la session |
| `ledgers[i][actual_balance]` | entier ≥ 0, le montant compté |
| `ledgers[i][closing_comment]` | facultatif |
| `ledgers[i][evidence]` / `ledgers[i][evidence_captured_at]` | comme à l'ouverture |

La session passe en `pending_approval`. L'agence valide l'écart avec le circuit web existant (`approve-variance`).
Réponse `200` : `{ "data": { "session": { … } } }`.

## 4. Encaisser une vente au comptoir

`POST /api/v1/ops/counter-sales/{reservation}/payments`, en JSON. Les champs sont ceux de `StoreCounterSalePaymentRequest`. La réservation est celle créée par le parcours de vente actuel (`bus/itinerary-holds` puis `bookings/{uuid}/passengers`).

Espèces :

```json
{ "method": "cash", "amount": 8000, "idempotency_key": "uuid",
  "cash_received_amount": 10000, "payer_name": "Ada K" }
```

Mobile Money reçu sur un compte de l'agence :

```json
{ "method": "mobile_money", "amount": 8000, "idempotency_key": "uuid",
  "agency_payment_account_uuid": "…", "mobile_money_network": "mtn_momo",
  "payer_phone": "+229 0190000000", "provider_reference": "MP2412…",
  "verified_manually": true }
```

Réponse `200` :

```json
{ "data": { "uuid": "…", "status": "confirmed" } }
```

L'app ne tient un paiement pour payé que si `status` vaut `confirmed`. Elle lit ensuite les billets sur `bookings/{uuid}/tickets`, comme aujourd'hui.

Règles attendues côté serveur (celles de `RecordCounterSalePaymentAction`) :
- pas de caisse ouverte du jour pour l'agent : `422`, avec un message du type « Ouvrez votre caisse avant d'encaisser » ;
- le montant entre dans le compte de la session : le compte espèces, ou le compte Mobile Money de `agency_payment_account_uuid` ;
- la même `idempotency_key` rejouée renvoie le même paiement et n'enregistre aucun second encaissement. L'app rejoue la même clé après une coupure réseau, et n'en change qu'après un refus `422` ;
- le canal de la réservation doit être accepté pour le convoyeur. Aujourd'hui seuls `Counter` et `CompanyPortal` le sont, alors que les ventes de l'app passent par le canal de l'app passager ;
- permission : le rôle `conductor` n'a pas encore `counter-sales.create`.

## 5. Lister ses ventes (« Mes ventes »)

En attendant cette route, l'app tient un journal local des ventes faites sur le téléphone, un par agent. Elle relit le statut de chaque vente encore ouverte sur `GET /api/v1/bookings/{uuid}` (`data.status`) et ses billets sur `GET /api/v1/bookings/{uuid}/tickets` : ces deux routes existent déjà. Ce journal ne voit pas les ventes faites depuis un autre téléphone, et il se perd si les données de l'app sont effacées.

Route proposée pour le remplacer : `GET /api/v1/ops/counter-sales?date=2026-12-14`, limitée aux ventes de l'agent connecté.

```json
{ "data": [ {
    "reservation_uuid": "…", "reference": "KG-1A25C9",
    "status": "ticketed", "total_amount": 6000, "currency": "XOF",
    "line_label": "Cotonou → Malanville",
    "departs_at": "2026-12-14T06:30:00+01:00",
    "seat_codes": ["3A"], "traveller_names": ["Test Caisse"],
    "sold_at": "2026-12-14T08:20:00+01:00",
    "payment": { "method": "cash", "account_label": null,
                 "paid_at": "2026-12-14T08:20:30+01:00" },
    "return": null
} ] }
```

`status` reprend `ReservationStatus`. L'app le ramène à : en attente (`held`, `confirmed`), payée (`paid`, `ticketed`), embarqué (`boarded`), annulée (`cancelled`), expirée (`expired`, `unavailable`).

## Côté app

- Configuration : `AppConfig.guichetCaisse`.
- Caisse : `lib/features/caisse/` (écran « Ma caisse », tuile d'accueil, `CaisseCubit` partagé).
- Encaissement : `GuichetSaleRepository.payAtCounter` et `GuichetComptoirSection` à l'étape Paiement.
- Sans l'option, le guichet garde le paiement Mobile Money validé sur le téléphone du payeur.
- « Mes ventes » : `lib/features/mes_ventes/` (carte d'accueil, liste, détail d'une vente avec ses billets). Le journal local est noté par `GuichetSaleCubit` à la réservation, puis au paiement.
