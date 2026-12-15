# Caisse et vente au guichet — routes utilisées par KORA OPS Mobile

Statut : **branché**. Le contrat proposé ici a été remplacé par les routes
livrées avec `feat/onboard-sale-payment` (PR #397). L'app les appelle telles
quelles. Ce document dit lesquelles, et ce que l'app en fait.

Deux interrupteurs côté serveur, dans les paramètres d'exploitation :

- `terminalCounterEnabled` : vente guichet du terminal pour les comptes
  d'agence (canal `counter`).
- `onboardSalesEnabled` : vente du convoyeur (canal `onboard`).

Coupé, le serveur refuse la vente avec un message que l'app affiche tel quel.
Côté app, `--dart-define=GUICHET_CAISSE=false` coupe la caisse, et
`VENTE_GUICHET_DEMO=true` remplace le serveur par des dépôts de démonstration
en mémoire. Ni l'une ni l'autre n'existe en production.

## Qui vend quoi

Le serveur choisit le canal à partir du compte connecté (`OnboardSaleGuard`) :

| Compte | Canal | Encaissement |
|---|---|---|
| `agency_agent`, `agency_manager` avec `terminal-counter.create` et `counter-sales.create` | `counter` | Dans la caisse ouverte du jour de l'agent. Mobile Money sur un compte de l'agence, vérifié à la main. |
| `conductor` avec `onboard-sales.create` | `onboard` | Déclaré. Les espèces deviennent une somme due à l'agence ; le Mobile Money (réseau, référence, téléphone du payeur) est rapproché par l'agence. |

L'app suit la même règle : le profil métier (`OpsProfile`) donne la caisse à
l'agence et le paiement déclaré au convoyeur.

## Caisse de l'agence — `ops/cash/*`

Réservé aux comptes d'agence (`OpsCashController`). Les clés de réponse sont
en `camelCase`, comme la caisse du guichet web.

| Route | Usage dans l'app |
|---|---|
| `GET ops/cash/context` | Caisses ouvrables (`registers`), comptes Mobile Money (`accounts`), `enabled`, `canOpen`. |
| `GET ops/cash/session` | Session du jour ou session encore ouverte, `null` sinon. |
| `POST ops/cash/sessions/open` | Ouverture en `multipart/form-data` : `cash_register_uuid` (obligatoire), `ledgers[i][kind\|account_uuid\|opening_balance\|opening_comment\|evidence\|evidence_captured_at]`. |
| `POST ops/cash/sessions/{uuid}/close` | Fermeture : `ledgers[i][uuid\|actual_balance\|closing_comment\|evidence\|evidence_captured_at]`. La session passe en attente de validation. |

Chaque photo est prise à l'instant par l'appareil photo ; le serveur refuse une
photo trop ancienne (`RecentCameraCapture`). Non utilisées pour l'instant :
`ops/cash/operations` (journal) et `ops/cash/movements` (mouvements).

## Vente — `ops/departures/{départ}/sale/*`

La recherche des départs, le plan de salle et la lecture des billets restent
sur l'API passager (`bus/itineraries`, `bus/departures/{uuid}/seats`,
`bookings/{uuid}/tickets`). Le reste passe par la vente terminal :

1. `POST sale/quote` : `origin_stop_uuid`, `destination_stop_uuid`,
   `passenger_count`. Rend `itinerary_quote_uuid` et `total_amount`.
2. `POST sale/hold` : `itinerary_quote_uuid`, `idempotency_key`,
   `payer{type: personal, phone, name}`, `passengers[{passenger_index, seat_uuid}]`.
   Rend la réservation (`ReservationResource`).
3. `POST sale/{réservation}/passengers` : identité des voyageurs, même corps
   que `bookings/{uuid}/passengers`.
4. `POST sale/payment` : `reservation_uuid`, `method` (`cash` ou
   `mobile_money`), `amount`, `idempotency_key`, puis :
   - espèces : `cash_received_amount`, `payer_name` ;
   - Mobile Money : `mobile_money_network`, `provider_reference`,
     `payer_phone`, et pour l'agence seulement
     `agency_payment_account_uuid` et `verified_manually: true`.

   Rend `payment`, `tickets` (émis dans la foulée) et, pour le convoyeur,
   `receivable`. Un 503 veut dire « émission incomplète » : rejouer avec la
   même clé.

**Un trajet par réservation.** Le serveur refuse un devis à plusieurs trajets
sur ces routes. Un aller-retour est donc réservé en deux fois (clé `k`, puis
`k-retour`) et encaissé en deux paiements (clé `p`, puis `p-1`). En espèces,
l'aller reçoit son prix exact et le retour le reste de la somme remise, ce qui
porte la monnaie. L'agent voit une seule vente et un seul total.

## Caisse du convoyeur — `ops/conductor-cash`

| Route | Usage dans l'app |
|---|---|
| `GET ops/conductor-cash` | « Ma caisse » du convoyeur : encaissé, dû à l'agence, remises en attente, détail par départ, historique des remises. |
| `POST ops/conductor-cash/remittances/{uuid}/confirm` | Le convoyeur atteste avoir remis le montant déclaré par l'agence (`amount`). |
| `POST ops/conductor-cash/remittances/{uuid}/reject` | Il conteste la remise (`reason`, obligatoire). |

Une remise ne se solde qu'une fois confirmée par le convoyeur **et** par
l'agence.

## Limites connues

- Une vente aller-retour non encaissée ne survit pas à un redémarrage de
  l'app : ses deux réservations ne sont connues qu'en mémoire. Le serveur
  libère les places à l'expiration de la tenue.
- Après un redémarrage, « Mes ventes » ne relit que les billets de l'aller
  d'une vente aller-retour.
