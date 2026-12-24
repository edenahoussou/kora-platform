# Destinations de remboursement et régularisation d’annulation rétroactive

CONTEXT.md imposait un remboursement exclusivement Wallet, alors que le flux livré en décembre 2026 exécute aussi la caisse de l’agence de vente, le fournisseur externe et le crédit du compte organisationnel. La règle suit désormais le code : la destination dépend du moyen de paiement d’origine et de la permission de l’acteur, le Wallet restant la destination par défaut des paiements personnels, avec preuve et journalisation. Une annulation constatée après le départ devient une régularisation d’annulation rétroactive : elle reconnaît la déduction d’annulation et un remboursement hors plateforme, sans nouveau mouvement de trésorerie, pour ne jamais payer deux fois un remboursement déjà exécuté au guichet.

## Conséquences

- `payment_refunds` porte une destination dédiée à la régularisation, sans écriture de caisse ni crédit Wallet.
- La déduction d’annulation impacte la période de saisie ; la date réelle de l’annulation reste en métadonnée.
- L’avoir fiscal est tenté automatiquement, avec repli « avoir requis » pour la DAF.
- Un même paiement ne peut jamais porter deux fois le même remboursement, y compris hors plateforme.
