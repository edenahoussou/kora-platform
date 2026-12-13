# ADR 0029 — Grille tarifaire réseau et prix confirmé des colis

**Statut** — Décision d’architecture retenue. Mise en service soumise à la validation du barème et du traitement fiscal.

## Contexte

L’[ADR 0028](0028-colis-interurbain-et-paiements-partages.md) établit le parcours Colis interurbain, la pesée avant paiement et la charge liée aux paiements et aux factures. Le calcul en place utilise des grilles par corridor et type de dépôt. La V2 du document tarifaire client introduit un barème au poids, une majoration sur la valeur déclarée et une provision douane transfrontalière. Le [socle tarifaire](../parcels-tariff-foundation.md) collecte déjà ces données et la [politique tarifaire](../parcels-tariff-policy.md) prépare leur paramétrage.

## Décision

### Une grille réseau administrable et versionnée

Le module Colis possède une grille commerciale commune aux agences et aux KORA POINT. Le lieu de dépôt et le lieu de destination définissent le trajet. Le lieu de dépôt détermine l’agence et le pays d’encaissement. La desserte découle des lieux actifs, des arrêts effectivement desservis et des départs programmés. Les tarifs par corridor et leur administration sont retirés lors de la bascule du devis et de la facturation.

L’espace **Administration → Colis → Tarification** dans KORA OPS permet d’éditer les brouillons, de comparer leurs résultats à ceux d’une version publiée et de programmer une date d’effet. Les versions publiées sont immuables. Une correction passe par une nouvelle version. La validation de la couverture et de la cohérence de la grille précède toute publication opérationnelle.

Un seul moteur serveur calcule le prix pour la simulation, le devis et la confirmation au guichet. La simulation peut utiliser un brouillon et reste sans effet sur les dossiers, les charges et les paiements. Les montants, tranches, coefficients, taux et seuils de délégation sont des paramètres métier versionnés. La zone est déduite des codes pays ISO des deux arrêts selon la correspondance fixe A, B et C. Le moteur fixe les unités, l’ordre des opérations et l’arrondi au franc par composante, avec arrondi du demi-franc au franc supérieur. Cette structure permet de modifier le barème sans déployer de code et de reproduire un prix historique.

### Une majoration de référence et des écarts tracés

Pour un colis standard, le calcul distingue le transport selon le poids mesuré, la majoration de valeur et, à l’international, la provision douane. Le coefficient de zone s’applique au transport. La majoration et la provision prennent chacune pour assiette la valeur déclarée entière, selon leurs règles respectives.

Les montants de la grille et les composantes calculées sont TTC, forfait retour compris. Le total à payer est leur somme. Pour les composantes relevant du même taux de TVA, le moteur calcule le HT en divisant le TTC par `1 + taux / 100` et l’arrondit au franc. La TVA incluse est la différence entre le TTC et le HT.

Le système propose le taux de majoration de la tranche. L’agent peut le réduire jusqu’au plancher configuré, avec un motif enregistré. Une baisse sous ce plancher ou une hausse au-dessus du taux de référence exige un accord du Responsable d’Agence. Le plafond réseau de la tranche s’impose aussi au responsable. Au-delà du seuil de forte valeur, tout taux exige un accord. Le responsable peut approuver sa propre demande, avec mention de l’auto-validation dans l’historique. Une tranche sans majoration donne un taux de 0 %.

L’accord porte sur le dossier, les données de calcul, le taux demandé et la version tarifaire. Un changement de ces éléments invalide l’accord. Le taux retenu ne modifie pas la valeur déclarée.

### Le paiement règle une charge confirmée après pesée

Le devis au préenregistrement est indicatif. Après pesée, inspection et accord éventuel, le serveur confirme le prix et fige une charge avec sa version, ses données de calcul, ses composantes et sa ventilation fiscale. Le guichet encaisse cette charge par sa référence. Un dossier en attente d’accord ne peut pas être encaissé.

Les paiements, factures, reçus et remboursements utilisent les montants mémorisés sur la charge. Une correction avant paiement supplante la charge précédente. Une confirmation tardive sur une charge supplantée suit le rapprochement défini dans l’ADR 0028. Le forfait de retour relève d’une charge séparée et figure dans la grille versionnée. Sans forfait publié, l’encaissement du retour est bloqué. L’autorisation du solde Wallet en espèces est un réglage global Colis, soumis aux moyens disponibles dans le pays de vente.

Les nouveaux envois et charges enregistrent directement les lieux et la version en vigueur. Les anciens corridors et tarifs sont retirés. Les trajets sont déterminés à partir des lieux actifs et des départs qui les desservent. Pour un envoi avec provision douanière, le devis présente les composantes commerciales. La charge ne peut pas être créée tant que la ventilation fiscale de la provision reste à valider.

## Alternatives écartées

- **Conserver une grille par corridor ou type de dépôt comme base du nouveau calcul.** Cette approche multiplie les versions à aligner entre agences et partenaires et rend plus difficile l’explication des écarts pour un même envoi.
- **Modifier en place la politique active ou calculer les simulations dans le navigateur.** Une version publiée doit rester reproductible. Le moteur partagé évite une divergence entre les résultats de simulation et de facturation.
- **Encaisser l’estimation affichée au guichet.** La pesée, l’inspection ou un accord peuvent changer le prix. La charge confirmée est la référence commune à la caisse et aux documents.

## Conséquences et limites de livraison

- **Premier lot — colis standard.** Préremplir le brouillon avec les montants candidats de la V2. L’ouverture à l’encaissement exige la validation des tranches, taux, planchers, plafonds, forfait de retour et règles fiscales par composante. Finance valide aussi la présentation du reçu et le traitement de la provision. Le simulateur reste utilisable avant ces validations.
- **Second lot — hors gabarit.** Ajouter la tarification par article et zone ainsi que les contrôles d’admission, de justificatifs et de capacité. Une ligne de prix au catalogue permet une simulation. L’ouverture à la vente dépend également des conditions réelles de transport.
- **Bagages accompagnés, parcours Bus.** La franchise initiale est de 25 kg et le supplément initial de 150 FCFA par kilo excédentaire entamé. L’exploitation peut modifier les deux valeurs de la politique commune dans les réglages Colis. Le parcours Bus lit cette politique lors de la vente et gère le contrôle des bagages. Les conditions en vigueur à la vente sont conservées sur le billet. En cas de dépassement constaté, l’agent d’embarquement mesure le poids total, cabine et soute réunies, et rattache la pesée au billet. Le guichet Bus encaisse le supplément avant validation de l’embarquement avec l’excédent.
- **Départs disponibles pour Colis.** Le module Bus gère les véhicules, l’itinéraire, les horaires aux arrêts, les places, les bagages passagers et la clôture de l’embarquement. Colis utilise ces données pour vérifier quels départs desservent le lieu de dépôt puis le lieu de destination. Pour chaque départ compatible, il présente l’heure au lieu de dépôt, l’heure d’arrivée prévue au lieu de destination et le poids encore disponible entre ces deux lieux.
- **Capacité et affectation.** Pour chaque départ, l’exploitation Colis renseigne le poids du bus à vide, le poids maximal autorisé retenu pour le départ et le plafond Colis, en grammes. Le formulaire propose 8 000 000 g comme valeur initiale éditable. L’estimation tient compte des passagers dont le billet est payé, de leurs franchises, de l’équipage et de la marge de charge. Une validation de billet est comprise dans les passagers attendus. Le calcul retient le tronçon le plus chargé et déduit le poids des colis affectés au départ. Quand l’estimation baisse, le plafond choisi reste visible et la disponibilité se borne au plus petit des deux. Un changement de véhicule exige une nouvelle configuration du départ.
