# Politique tarifaire Colis — structure paramétrable

Le socle de #366 collecte les faits (valeur déclarée, nature des biens, bande de distance, hors gabarit). Ce document décrit la couche suivante : les **règles de calcul**, volontairement laissées vides et éditables, pour qu'aucun montant ne soit codé en dur et qu'aucune décision non arbitrée ne devienne un zéro silencieux.

## Principe : pas de règle = décision en attente

Une décision non arbitrée n'a **pas de ligne** dans `parcel_tariff_rules`. Elle n'est pas stockée à `0`, à `10 %` ou à `1,3` : elle est absente, et la politique la remonte dans `pending` avec l'arbitrage dont elle dépend. Le moteur (`ParcelTariffPolicy::assertOperational()`) refuse de calculer tant qu'il reste une ligne manquante ou que l'interrupteur est fermé.

Conséquence pratique : l'écran d'administration est utilisable **avant** l'arbitrage. On y voit la liste des décisions manquantes et on remplit au fur et à mesure.

## Un seul endroit pour tous les chiffres

Table `parcel_tariff_rules`, une ligne par figure arbitrée :

| Colonne | Rôle |
|---|---|
| `kind` | `weight_tier`, `value_surcharge`, `zone_multiplier`, `customs_provision`, `out_of_gauge` |
| `scope` | bande `A`/`B`/`C`, nature de biens, ou `national` |
| `from_grams` / `to_grams` | bornes de la tranche, pour les kinds qui en ont |
| `amount_fcfa` | montant en FCFA (tranche, hors gabarit) |
| `basis_points` | taux en points de base (1 % = 100), pour les majorations et la douane |
| `multiplier` | multiplicateur de bande, ≥ 1 |
| `active` | permet de retirer une règle sans la perdre |
| `notes` | référence de la décision du lead |

`ParcelTariffSettings` ne garde que des scalaires, que la librairie de settings sait caster : `engineEnabled`, `outOfGaugeMode` (`undecided` / `included` / `additional`), `arbitrationNote`.

## Ce qui est paramétrable depuis l'administration

Onglet **Tarification** de `/administration/parcels` (droits `parcels.configure` + `parcels.tariffs`) :

- interrupteur du moteur — refusé tant qu'une décision manque ;
- mode hors gabarit ;
- note d'arbitrage libre ;
- tranches de poids du tarif national (de / à en grammes, montant FCFA) ;
- majoration sur valeur déclarée (de / à, taux en %) ;
- multiplicateurs par bande A, B, C ;
- provision douane par nature de biens (denrées, effets personnels, électronique/valeur) ;
- tarif hors gabarit à la pièce par bande, `national` inclus.

Rien de tout cela n'est codé en dur : un changement de grille est une saisie, pas un déploiement.

## Les quatre arbitrages en attente

| # | Sujet | Ce que dit le document | Proposition de départ (à valider) |
|---|---|---|---|
| A | Provision douane | texte « 15–50 % », tableau 10 %, exemples 50 % et 15 % | trois taux par nature : denrées 15 %, effets personnels 25 %, électronique/valeur 40 % ; ou 0 % tant que le corridor reste national |
| B | Zone C | §IV ×1,3 ; exemple Abidjan ×2,0 | garder ×1,3 (le tableau est la source de structure), traiter l'exemple comme une erreur de doc |
| C | Moto ≤ 125 cc Zone C | catalogue 60 000 F ; exemple 18 000 F | garder 60 000 F, l'exemple est incohérent avec le catalogue |
| D | Hors gabarit | douane en sus ou incluse | « en sus du transport » à l'international, tarif à la pièce par bande |

Ces propositions ne sont **pas** pré-remplies en base : elles sont écrites ici et sur l'issue #360 pour être validées, puis saisies par un administrateur.

## Points d'entrée HTTP

- `GET /parcels/data/tariff-policy` — politique courante, `pending`, catalogue des portées attendues.
- `PUT /parcels/data/tariff-policy` — remplace l'ensemble des règles (transaction), refuse d'activer le moteur si `pending` n'est pas vide.

Un `PUT` remplace : c'est volontaire, pour éviter qu'une ancienne ligne survive à un changement de grille.

## Ce que cette PR ne fait pas

Aucune formule d'encaissement. `ParcelPricing::calculate()` reste inchangé et continue d'utiliser les grilles publiées par corridor. Le moteur tarifaire qui lira cette politique sera une PR distincte, après validation des quatre arbitrages.
