# Socle tarifaire Colis — champs métier (sans calcul de montant)

Ce document décrit ce qui est livré par le socle et ce qui reste volontairement
non implémenté tant que la Direction n'a pas tranché la grille.

## Ce qui est stocké

| Champ (colis) | Type | Sens |
| --- | --- | --- |
| `declared_value` | entier FCFA ≥ 0, nullable | Valeur déclarée des biens. Base de l'indemnisation en cas de perte ou d'avarie. |
| `goods_category` | `staple_food`, `personal_goods`, `electronics_valuables` | Nature déclarée des biens. Alimentera la provision douane des liaisons transfrontalières. |
| `pricing_zone` | `A`, `B`, `C` ou null | Bande de distance déduite du couple de pays du corridor. Null = envoi national (ou hors gabarit). |
| `is_out_of_gauge` | booléen | Envoi hors gabarit, facturé à la pièce. |
| `out_of_gauge_item` | chaîne (80) | Désignation de l'objet hors gabarit, obligatoire quand `is_out_of_gauge` est vrai. |

## Dérivation de la zone

`ParcelZoneResolver` applique uniquement les couples de pays du §IV de la grille :

- A : Bénin ↔ Togo, Togo ↔ Ghana
- B : Bénin ↔ Ghana
- C : Bénin ↔ Côte d'Ivoire, Togo ↔ Côte d'Ivoire, Ghana ↔ Côte d'Ivoire
- Même pays : aucune zone (pas de multiplicateur)
- Couple absent de la table : aucune zone, en attendant la complétion du catalogue

Aucun multiplicateur n'est appliqué : la table ne contient que des noms de bandes.

## Ce qui n'est pas implémenté

- Aucun montant n'est calculé à partir de ces champs. `ParcelPricing` continue de
  produire le tarif actuel (base + palier au poids, TVA sur groupe A/B).
- Pas de multiplicateur de zone, pas de majoration de valeur déclarée, pas de
  provision douane, pas de grille hors gabarit à la pièce.
- Le remplacement du moteur actuel est une branche distincte, à ouvrir quand les
  arbitrages sont écrits.

## Arbitrages encore ouverts (bloquants)

| # | Sujet | Écart constaté dans le document |
| --- | --- | --- |
| A | Provision douane | Texte « 15 % à 50 % » vs tableau 10 % pour les trois catégories vs exemples 50 % (électronique) et 15 % (denrée) |
| B | Zone C | Tableau ×1,3 vs exemple Abidjan ×2,0 |
| C | Moto ≤ 125 cc en zone C | Catalogue 60 000 F vs exemple 18 000 F |
| D | Hors gabarit | Provision douane en sus du transport, ou incluse dans le prix à la pièce ? |

Tant que A à D ne sont pas tranchés par écrit, aucun encaissement ne doit
dépendre de ces montants.

## Contrat API

`POST /api/v1/parcels` accepte `declared_value`, `goods_category`,
`is_out_of_gauge` et `out_of_gauge_item`. La réponse (`ParcelResource`) expose
`declared_value`, `goods_category`, `pricing_zone` et un bloc
`out_of_gauge { is_out_of_gauge, item }`.

Les messages de validation restent en français (« Le champ « Valeur déclarée »
doit être un entier. »), le code, les classes et les identifiants restent en
anglais.
