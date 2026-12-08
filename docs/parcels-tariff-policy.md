# Politique tarifaire Colis

L’onglet **Tarification** de l’administration Colis permet de préparer une grille en brouillon, de simuler ses prix, puis de la publier avec une date d’effet. Le moteur de vente utilise la grille publiée en vigueur à la date du calcul.

- Le transport dépend de la tranche de poids en grammes. À l’international, un coefficient multiplie le tarif de transport selon les pays de départ et d’arrivée.
- La majoration et la provision douanière sont calculées sur la valeur déclarée, selon leurs barèmes respectifs. Les catégories de marchandises utilisées par la provision se gèrent dans l’onglet **Douane**.
- Un forfait retour peut être défini dans la grille. Il doit être renseigné pour encaisser des frais de retour.
- Le devis affiche les composantes du montant estimé. Après pesée et, si nécessaire, accord du responsable d’agence, la charge fige le montant et les règles utilisées.

Les versions sont stockées dans `parcel_tariff_versions`, leurs règles dans `parcel_tariff_rules` et les catégories dans `parcel_goods_categories`. Le dépôt et la destination sont des lieux de dépôt Colis associés aux arrêts. Les départs programmés déterminent les trajets disponibles.

L’encaissement exige une règle fiscale Colis active pour le pays d’encaissement. Lorsqu’une provision douanière s’applique, sa ventilation fiscale doit également être validée. Voir l’[ADR sur la grille tarifaire versionnée](adr/0029-grille-tarifaire-colis-versionnee.md).
