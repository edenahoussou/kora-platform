#!/usr/bin/env bash
#
# Parcours de vente convoyeur KORA (MEZ-197) — script de vérification et de capture.
#
# Enchaîne les appels réels du parcours terrain (session terminal, devis, hold,
# passagers, encaissement espèces et Mobile Money) puis le parcours direction
# (créances, reversement, vérification MoMo), et écrit chaque réponse JSON dans
# un dossier de captures. Les réponses produites servent de source aux exemples
# de la documentation (docs/mintlify/guides/onboard-sale-curl.mdx).
#
# Prérequis :
#   - une instance KORA OPS avec la vente convoyeur activée dans les paramètres ;
#   - un départ en embarquement, avec au moins 3 sièges libres ;
#   - curl et jq.
#
# Variables obligatoires :
#   BASE_URL          ex. http://127.0.0.1:8000
#   CONDUCTOR_TOKEN   jeton d'un convoyeur affecté au départ
#   MANAGER_TOKEN     jeton d'un rôle direction (créances)
#   DEPARTURE_UUID    UUID du départ
#   SEAT_UUID_1/2/3   UUID de trois sièges libres du bus
#   CONDUCTOR_UUID    UUID du convoyeur (pour le reversement)
#
# Variables facultatives :
#   TERMINAL_SERIAL   terminal du convoyeur (défaut P501-DEMO-01)
#   AGENCY_TOKEN      jeton d'un agent d'agence (vente depuis le guichet mobile)
#   AGENCY_TERMINAL   terminal rattaché à cette agence
#   AGENCY_UUID       UUID de l'agence de cet agent (reversement de caisse)
#   SEAT_UUID_4       quatrième siège libre, pour la vente agence
#   OUT               dossier de captures (défaut curl-capture)
#
set -euo pipefail

BASE_URL="${BASE_URL:?BASE_URL requis}"
CONDUCTOR_TOKEN="${CONDUCTOR_TOKEN:?CONDUCTOR_TOKEN requis}"
MANAGER_TOKEN="${MANAGER_TOKEN:?MANAGER_TOKEN requis}"
DEPARTURE_UUID="${DEPARTURE_UUID:?DEPARTURE_UUID requis}"
SEAT_UUID_1="${SEAT_UUID_1:?SEAT_UUID_1 requis}"
SEAT_UUID_2="${SEAT_UUID_2:?SEAT_UUID_2 requis}"
SEAT_UUID_3="${SEAT_UUID_3:?SEAT_UUID_3 requis}"
CONDUCTOR_UUID="${CONDUCTOR_UUID:?CONDUCTOR_UUID requis}"
TERMINAL_SERIAL="${TERMINAL_SERIAL:-P501-DEMO-01}"
OUT="${OUT:-curl-capture}"

mkdir -p "$OUT"

FAILURES=0

# api <nom> <méthode> <chemin> <jeton> [corps] [en-tête terminal|-] [code attendu]
# Code attendu : "2xx" par défaut, ou un code exact pour les refus volontaires.
api() {
  local name="$1" method="$2" path="$3" token="$4" body="${5:-}" terminal="${6-$TERMINAL_SERIAL}" expected="${7:-2xx}"
  local args=(-s -o "$OUT/$name.json" -w '%{http_code}' -X "$method" "$BASE_URL$path"
    -H "Authorization: Bearer $token" -H 'Accept: application/json')
  [[ "$terminal" != "-" ]] && args+=(-H "X-Terminal-Serial: $terminal")
  [[ -n "$body" ]] && args+=(-H 'Content-Type: application/json' -d "$body")

  local code
  code="$(curl "${args[@]}")"
  if [[ "$expected" == "2xx" ]]; then
    case "$code" in 2*) ;; *) FAILURES=$((FAILURES + 1));; esac
    printf '%-26s HTTP %s\n' "$name" "$code" >&2
  else
    [[ "$code" == "$expected" ]] || FAILURES=$((FAILURES + 1))
    printf '%-26s HTTP %s (attendu %s)\n' "$name" "$code" "$expected" >&2
  fi
  echo "$code"
}

# 0. Session terminal du convoyeur.
api 00-handshake POST /api/v1/ops-mobile/terminal/handshake "$CONDUCTOR_TOKEN" \
  "{\"serial_number\":\"$TERMINAL_SERIAL\",\"app_version\":\"1.0.0\",\"hardware_model\":\"Tecno Spark 10\"}" >/dev/null

# 0bis. Guichet d'agence sur le terminal de son agence (facultatif).
if [[ -n "${AGENCY_TOKEN:-}" && -n "${AGENCY_TERMINAL:-}" ]]; then
  api 00b-handshake-agence POST /api/v1/ops-mobile/terminal/handshake "$AGENCY_TOKEN" \
    "{\"serial_number\":\"$AGENCY_TERMINAL\",\"app_version\":\"1.0.0\"}" >/dev/null
  # L'agence vend depuis son terminal, comme le convoyeur : 200 attendu.
  api 00c-context-agence GET "/api/v1/ops/departures/$DEPARTURE_UUID/sale/context" "$AGENCY_TOKEN" "" "$AGENCY_TERMINAL" >/dev/null
fi

# 1-2. Contexte et segments vendables.
api 01-context  GET "/api/v1/ops/departures/$DEPARTURE_UUID/sale/context"  "$CONDUCTOR_TOKEN" >/dev/null
api 02-segments GET "/api/v1/ops/departures/$DEPARTURE_UUID/sale/segments" "$CONDUCTOR_TOKEN" >/dev/null

ORIGIN="$(jq -r '.data.stops[0].uuid'  "$OUT/01-context.json")"
DEST="$(jq   -r '.data.stops[-1].uuid' "$OUT/01-context.json")"

# 3. Devis pour deux passagers.
api 03-quote POST "/api/v1/ops/departures/$DEPARTURE_UUID/sale/quote" "$CONDUCTOR_TOKEN" \
  "{\"origin_stop_uuid\":\"$ORIGIN\",\"destination_stop_uuid\":\"$DEST\",\"passenger_count\":2}" >/dev/null
QUOTE="$(jq -r '.data.itinerary_quote_uuid' "$OUT/03-quote.json")"

# 4. Hold de deux sièges, puis rejeu idempotent de la même clé.
HOLD_BODY="{\"itinerary_quote_uuid\":\"$QUOTE\",\"idempotency_key\":\"hold-demo-0001\",
  \"payer\":{\"type\":\"personal\",\"phone\":\"+22997001122\",\"name\":\"Awa Bio\"},
  \"passengers\":[{\"passenger_index\":0,\"seat_uuid\":\"$SEAT_UUID_1\"},
                 {\"passenger_index\":1,\"seat_uuid\":\"$SEAT_UUID_2\"}]}"
api 04-hold        POST "/api/v1/ops/departures/$DEPARTURE_UUID/sale/hold" "$CONDUCTOR_TOKEN" "$HOLD_BODY" >/dev/null
api 04b-hold-replay POST "/api/v1/ops/departures/$DEPARTURE_UUID/sale/hold" "$CONDUCTOR_TOKEN" "$HOLD_BODY" >/dev/null

RES="$(jq -r '.data.uuid' "$OUT/04-hold.json")"
TOTAL="$(jq -r '.data.total_amount' "$OUT/04-hold.json")"

# 5. Identité des voyageurs.
api 05-passengers POST "/api/v1/ops/departures/$DEPARTURE_UUID/sale/$RES/passengers" "$CONDUCTOR_TOKEN" \
  '{"passengers":[{"passenger_index":0,"first_name":"Awa","last_name":"Bio","phone":"+22997001122"},
                   {"passenger_index":1,"first_name":"Koffi","last_name":"Bio","phone":"+22997003344"}]}' >/dev/null

# 6. Montant erroné : refus attendu (422), la réservation reste intacte.
api 06-payment-mismatch POST "/api/v1/ops/departures/$DEPARTURE_UUID/sale/payment" "$CONDUCTOR_TOKEN" \
  "{\"reservation_uuid\":\"$RES\",\"method\":\"cash\",\"amount\":$((TOTAL - 100)),
    \"cash_received_amount\":$TOTAL,\"payer_name\":\"Awa Bio\",\"idempotency_key\":\"pay-demo-0002\"}" "$TERMINAL_SERIAL" 422 >/dev/null

# 7. Encaissement espèces.
api 07-payment-cash POST "/api/v1/ops/departures/$DEPARTURE_UUID/sale/payment" "$CONDUCTOR_TOKEN" \
  "{\"reservation_uuid\":\"$RES\",\"method\":\"cash\",\"amount\":$TOTAL,
    \"cash_received_amount\":$((TOTAL + 1000)),\"payer_name\":\"Awa Bio\",
    \"idempotency_key\":\"pay-demo-0001\"}" >/dev/null

# 8. Récapitulatif des ventes du départ.
api 08-sales GET "/api/v1/ops/departures/$DEPARTURE_UUID/sales" "$CONDUCTOR_TOKEN" >/dev/null

# 9-11. Deuxième vente, Mobile Money déclaré.
api 09-quote-momo POST "/api/v1/ops/departures/$DEPARTURE_UUID/sale/quote" "$CONDUCTOR_TOKEN" \
  "{\"origin_stop_uuid\":\"$ORIGIN\",\"destination_stop_uuid\":\"$DEST\",\"passenger_count\":1}" >/dev/null
QUOTE2="$(jq -r '.data.itinerary_quote_uuid' "$OUT/09-quote-momo.json")"
api 10-hold-momo POST "/api/v1/ops/departures/$DEPARTURE_UUID/sale/hold" "$CONDUCTOR_TOKEN" \
  "{\"itinerary_quote_uuid\":\"$QUOTE2\",\"idempotency_key\":\"hold-demo-0002\",
    \"payer\":{\"type\":\"personal\",\"phone\":\"+22997005566\",\"name\":\"Rachid Ola\"},
    \"passengers\":[{\"passenger_index\":0,\"seat_uuid\":\"$SEAT_UUID_3\"}]}" >/dev/null
RES2="$(jq -r '.data.uuid' "$OUT/10-hold-momo.json")"
TOTAL2="$(jq -r '.data.total_amount' "$OUT/10-hold-momo.json")"
api 11-passengers-momo POST "/api/v1/ops/departures/$DEPARTURE_UUID/sale/$RES2/passengers" "$CONDUCTOR_TOKEN" \
  '{"passengers":[{"passenger_index":0,"first_name":"Rachid","last_name":"Ola","phone":"+22997005566"}]}' >/dev/null
api 12-payment-momo POST "/api/v1/ops/departures/$DEPARTURE_UUID/sale/payment" "$CONDUCTOR_TOKEN" \
  "{\"reservation_uuid\":\"$RES2\",\"method\":\"mobile_money\",\"amount\":$TOTAL2,
    \"mobile_money_network\":\"mtn_momo\",\"provider_reference\":\"MP261213.1015.A12345\",
    \"payer_phone\":\"+22997005566\",\"payer_name\":\"Rachid Ola\",\"idempotency_key\":\"pay-demo-0003\"}" >/dev/null
RECEIVABLE="$(jq -r '.data.receivable.uuid' "$OUT/12-payment-momo.json")"

# 12-14. Direction : créances, reversement des espèces, vérification MoMo.
api 13-receivables GET  /api/v1/ops/onboard-receivables "$MANAGER_TOKEN" "" - >/dev/null
api 14-remit       POST /api/v1/ops/onboard-receivables/remit "$MANAGER_TOKEN" \
  "{\"conductor_uuid\":\"$CONDUCTOR_UUID\",\"amount\":$TOTAL,\"reference\":\"BORD-DEMO-0001\"}" - >/dev/null
api 15-verify-momo POST "/api/v1/ops/onboard-receivables/$RECEIVABLE/verify-momo" "$MANAGER_TOKEN" \
  '{"decision":"verified","note":"Dépôt retrouvé sur le relevé MTN."}' - >/dev/null

# 16-19. Vente par l'agence : la créance est portée par l'agence, pas par
#         l'agent, et l'agence reverse sa caisse des ventes convoyeur.
if [[ -n "${AGENCY_TOKEN:-}" && -n "${AGENCY_TERMINAL:-}" && -n "${AGENCY_UUID:-}" && -n "${SEAT_UUID_4:-}" ]]; then
  api 16-quote-agence POST "/api/v1/ops/departures/$DEPARTURE_UUID/sale/quote" "$AGENCY_TOKEN" \
    "{\"origin_stop_uuid\":\"$ORIGIN\",\"destination_stop_uuid\":\"$DEST\",\"passenger_count\":1}" "$AGENCY_TERMINAL" >/dev/null
  QUOTE3="$(jq -r '.data.itinerary_quote_uuid' "$OUT/16-quote-agence.json")"

  api 17-hold-agence POST "/api/v1/ops/departures/$DEPARTURE_UUID/sale/hold" "$AGENCY_TOKEN" \
    "{\"itinerary_quote_uuid\":\"$QUOTE3\",\"idempotency_key\":\"hold-demo-agence-1\",
      \"payer\":{\"type\":\"personal\",\"phone\":\"+22997007788\",\"name\":\"Awa Guichet\"},
      \"passengers\":[{\"passenger_index\":0,\"seat_uuid\":\"$SEAT_UUID_4\"}]}" "$AGENCY_TERMINAL" >/dev/null
  RES3="$(jq -r '.data.uuid' "$OUT/17-hold-agence.json")"
  TOTAL3="$(jq -r '.data.total_amount' "$OUT/17-hold-agence.json")"

  api 18-passengers-agence POST "/api/v1/ops/departures/$DEPARTURE_UUID/sale/$RES3/passengers" "$AGENCY_TOKEN" \
    '{"passengers":[{"passenger_index":0,"first_name":"Awa","last_name":"Guichet","phone":"+22997007788"}]}' "$AGENCY_TERMINAL" >/dev/null

  api 19-payment-agence POST "/api/v1/ops/departures/$DEPARTURE_UUID/sale/payment" "$AGENCY_TOKEN" \
    "{\"reservation_uuid\":\"$RES3\",\"method\":\"cash\",\"amount\":$TOTAL3,
      \"cash_received_amount\":$TOTAL3,\"payer_name\":\"Awa Guichet\",
      \"idempotency_key\":\"pay-demo-agence-1\"}" "$AGENCY_TERMINAL" >/dev/null

  api 20-receivables-agence GET "/api/v1/ops/onboard-receivables?holder_type=agency" "$MANAGER_TOKEN" "" - >/dev/null

  api 21-remit-agence POST /api/v1/ops/onboard-receivables/remit "$MANAGER_TOKEN" \
    "{\"agency_uuid\":\"$AGENCY_UUID\",\"amount\":$TOTAL3,\"reference\":\"REM-AG-DEMO-01\"}" - >/dev/null

  # Une remise d'agence est une caisse interne : la confirmation de
  # réception suffit à la solder.
  REMIT_AGENCE="$(jq -r '.data.remittance_uuid' "$OUT/21-remit-agence.json")"
  api 22-confirm-remit-agence POST "/api/v1/ops/onboard-receivables/remittances/$REMIT_AGENCE/confirm" \
    "$MANAGER_TOKEN" '{"amount":'"$TOTAL3"'}' - >/dev/null
fi

# 23-28. Trésorerie du convoyeur et double confirmation de sa remise.
#        L'appel 14 a déclaré une remise nominative : elle est restée
#        `declared`, donc la dette du convoyeur n'a pas bougé.
api 23-conductor-cash GET /api/v1/ops/conductor-cash "$CONDUCTOR_TOKEN" "" "$TERMINAL_SERIAL" >/dev/null
REMIT_NOMINATIVE="$(jq -r '.data.remittance_uuid' "$OUT/14-remit.json")"
api 24-confirm-by-agency POST "/api/v1/ops/onboard-receivables/remittances/$REMIT_NOMINATIVE/confirm" \
  "$MANAGER_TOKEN" '{"amount":'"$TOTAL"',"note":"Compté au guichet."}' - >/dev/null

# Un montant qui ne correspond pas est refusé : la confirmation n'est pas
# un lieu de négociation, il faut rejeter. À tester AVANT la signature
# finale, sinon la remise est déjà soldée et la confirmation est un rejeu.
api 25-confirm-wrong-amount POST "/api/v1/ops/onboard-receivables/remittances/$REMIT_NOMINATIVE/confirm" \
  "$MANAGER_TOKEN" '{"amount":1}' - 422 >/dev/null

# Signature du convoyeur : c'est elle qui éteint la dette.
api 26-confirm-by-conductor POST "/api/v1/ops/conductor-cash/remittances/$REMIT_NOMINATIVE/confirm" \
  "$CONDUCTOR_TOKEN" '{"amount":'"$TOTAL"',"note":"Remis en main propre."}' "$TERMINAL_SERIAL" >/dev/null

api 27-remittances GET "/api/v1/ops/onboard-receivables/remittances?holder_type=user" "$MANAGER_TOKEN" "" - >/dev/null

# Rejeu de la confirmation : idempotent, jamais une erreur.
api 28-confirm-replay POST "/api/v1/ops/conductor-cash/remittances/$REMIT_NOMINATIVE/confirm" \
  "$CONDUCTOR_TOKEN" '{}' "$TERMINAL_SERIAL" >/dev/null

echo
if [[ "$FAILURES" -gt 0 ]]; then
  echo "$FAILURES appel(s) n'ont pas répondu 2xx — voir $OUT/"
  exit 1
fi
echo "Parcours complet vert. Captures dans $OUT/"
