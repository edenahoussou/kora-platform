# ADR 0030 — Itinéraires Colis avec correspondances

- **Statut :** Accepté
- **Date :** 2026-12-09
- **Décisions remplacées :** restriction au départ direct et absence de transfert de l’ADR 0028

## Contexte

Un lieu de dépôt Colis et une destination peuvent être desservis par des départs différents qui partagent un même point d’arrêt physique. La disponibilité d’un colis ne doit donc pas dépendre d’une ligne unique ou de la présence d’un lieu de dépôt Colis à chaque correspondance. L’itinéraire doit néanmoins être daté, contrôlable et visible pendant l’exploitation.

## Décisions

1. **Le service Colis calcule ses propres itinéraires programmés.** Il compose les départs actifs à partir des horaires publiés et des identifiants de points d’arrêt physiques partagés. Il ne réutilise pas le moteur d’itinéraires passagers, qui dépend des sièges et des tarifs voyageurs.
2. **Une correspondance est un arrêt physique commun, pas un lieu de dépôt Colis.** Le colis peut être déchargé puis rechargé par les équipes autorisées au même point. Les arrêts de ligne restent la source du parcours et de leurs heures.
3. **La recherche est bornée par des paramètres runtime éditables** : nombre maximal de tronçons (défaut 3), marge minimale de correspondance (défaut 45 minutes), attente maximale (défaut 12 heures) et horizon des départs (paramètre existant, défaut 30 jours). Une heure manquante ou non ordonnée ne peut pas former une correspondance.
4. **La suggestion favorise un itinéraire réservable sur tous ses tronçons**, puis l’arrivée la plus tôt, puis le moins de correspondances. La recherche retourne aussi les itinéraires dont une capacité est inconnue ou insuffisante, avec cet état par tronçon ; ce statut ne bloque pas l’enregistrement ni le paiement du colis.
5. **Chaque colis conserve une proposition versionnée** (`parcel_itineraries` et `parcel_itinerary_legs`) distincte des affectations réelles (`parcel_assignments`). L’itinéraire proposé à la vente n’est pas une réservation de soute. Après pesée et paiement, un utilisateur habilité confirme un itinéraire en réservant tous ses tronçons dans une transaction unique. Aucun tronçon partiel n’est réservé. Une capacité absente ou saturée laisse le colis payé en attente d’affectation.
6. **Un changement d’itinéraire avant chargement est une nouvelle révision auditée.** Après le premier chargement, une perturbation n’est jamais corrigée silencieusement : elle crée une décision opérationnelle à traiter et conserve l’historique existant.
7. **Les scans suivent la garde réelle à chaque tronçon.** Le scan est autorisé par l’équipe du départ et doit correspondre au point physique prévu pour le chargement ou le déchargement. Un déchargement intermédiaire établit la garde au point physique ; il ne marque pas le colis arrivé. Seul le dernier tronçon peut produire l’arrivée à destination.
8. **Le suivi public n’expose l’itinéraire planifié qu’après confirmation opérationnelle.** Il expose les étapes et horaires utiles au client, jamais les capacités, réservations, données d’incident internes ou détails de gestion.
9. **La tarification reste calculée sur l’origine et la destination commerciales.** Les correspondances n’ajoutent pas de frais automatiques et ne modifient pas les règles de grille tarifaire.

## Modèle

- `parcel_itineraries` porte le numéro de révision, son statut et les utilisateurs qui l’ont proposée ou confirmée.
- `parcel_itinerary_legs` conserve l’ordre, le départ, les arrêts physiques desservis sous leur arrêt de ligne, les horaires planifiés et l’instantané de capacité observé lors de la proposition.
- `parcel_assignments` représente les réservations effectives, rattachées à une étape de l’itinéraire et bornées aux arrêts de chargement et de déchargement.
- `parcels.custody_physical_stop_id` et `parcel_events.physical_stop_id` permettent de représenter la garde à une correspondance qui n’a aucun hub Colis.

## Conséquences

- Les résultats peuvent changer lorsque les départs ou leurs horaires changent ; chaque affectation est revalidée côté serveur au moment de sa confirmation.
- Le verrouillage des départs et la création de toutes les affectations sont atomiques afin d’éviter une capacité réservée sur une partie seulement de l’itinéraire.
- Les équipes Bus restent responsables des départs, lignes, arrêts et horaires. Le module Colis les lit et ajoute les informations de transport, de capacité et de garde propres aux colis.
- Les colis déjà chargés nécessitent une intervention d’exploitation pour tout changement de parcours ; aucun nouveau départ n’est choisi automatiquement.

## Vérification attendue

Les tests couvrent au minimum les départs directs et avec correspondance, le partage d’un point physique entre lignes sans hub Colis, l’ordre temporel et les marges, la priorité des capacités réservables, la validation atomique de tous les tronçons, les scans aux correspondances, et la distinction entre parcours confirmé et scans réalisés.
