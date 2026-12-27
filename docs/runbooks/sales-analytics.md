# MEZ-183 — Conversion Bus et Colis

## Mise en service

La collecte est désactivée par défaut. Déployer la migration de sales_metrics avant de l'activer. Utiliser un projet PostHog distinct par environnement et vérifier manuellement que la clé appartient au bon projet. Le contrôle local compare les noms déclarés, il ne peut pas vérifier le propriétaire de la clé.

Dans le gestionnaire de secrets, définir POSTHOG_PROJECT_KEY, POSTHOG_REGION (eu ou us), POSTHOG_PROJECT_ENV identique à APP_ENV (staging ou production) et enfin POSTHOG_ENABLED=true. Actualiser la configuration Laravel. Ne jamais mettre la clé dans Vite. Revenir à false et recharger la configuration pour arrêter collecte et envoi.

Le planificateur exécute `php artisan analytics:send` chaque minute. Un lot contient au plus 100 lignes. Une réponse ambiguë conserve le lot. Un nouvel essai réutilise les UUID avec un délai croissant plafonné à une heure. Surveiller le volume en attente et l'âge de la plus ancienne ligne. Les lignes du projet actif expirent après 30 jours, y compris les échecs. Après rotation, traiter séparément les lignes de l'ancienne empreinte sans les transférer vers un autre projet.

## Contrat proposé à Kévine

Le navigateur appelle POST /sales-metrics sous session web vérifiée avec CSRF. Le contexte chiffré est lié au compte, au projet et à la surface pour deux heures. La route est limitée à 60 appels par minute. Le mobile doit convenir du transport avec le backend avant intégration. La route web ne reçoit aucun événement de vente confirmée.

| Événement | Producteur et déclenchement | Propriétés spécifiques |
|---|---|---|
| search_performed | OPS, KORA POINT, Entreprise après réponse Bus | results de 0 à 1000 |
| search_performed | Guichet Colis après devis disponible | results vaut 1. Séparer ces devis des recherches Bus |
| sale_error | Web en cas de recherche invalide ou de devis indisponible | reason validation ou unavailable |
| payment_method_offered | Web à l'affichage du choix | method par option affichée |
| payment_method_selected | Web au clic, ou à la confirmation du crédit entreprise | method |
| payment_attempted | Laravel à la création d'un paiement | method, provider si reconnu |
| payment_failed | Laravel sur échec ou annulation | reason failed ou cancelled |
| payment_confirmed | Laravel après confirmation horodatée sans anomalie, règlement aller affecté pour Colis | method, provider si reconnu |
| bus_booking_paid | Laravel une fois par réservation réglée | channel, method |
| bus_ticket_issued | Laravel par billet émis avec paiement confirmé éligible | parcours de la réservation |
| parcel_preregistered | Laravel au pré-enregistrement client | channel |
| parcel_weighed | Laravel à la première pesée acceptée | channel |
| parcel_paid | Laravel une fois par colis aller réglé | method |

Chaque événement porte product (bus ou parcel) et environment. Les méthodes admises sont cash, mobile_money, wallet et company_credit. Les prestataires admis sont mtn_momo, kkiapay, fedapay, wallet et cash. Un champ inconnu est omis. Ne transmettre ni saisie libre, ni URL, ni coordonnées, ni référence commerciale, ni identifiant interne.

Le navigateur génère un UUID de parcours à chaque recherche aboutie. Laravel le pseudonymise par compte, projet et produit dans web_journey. Pour rapprocher sélection et paiement, joindre à payment_attempted sur web_journey puis aux confirmations sur distinct_id métier et méthode. Le distinct_id métier est dérivé côté serveur par réservation ou colis. Ne pas compter les personnes à partir de ces clés. Les confirmations asynchrones peuvent ne pas avoir de contexte web. Ne jamais déduire une sélection d'une valeur par défaut.

## Recette et tableaux à construire

1. En staging, tester sur chaque surface une recherche vide, une recherche suivie d'un abandon, un refus puis une réussite. Tester aussi le devis indisponible, la pesée, le paiement retour et une réservation avec plusieurs billets.
2. Simuler une coupure, rejouer la même requête et rapprocher les UUID reçus. Comparer les volumes à `php artisan analytics:reconcile YYYY-MM-DD` dans le fuseau applicatif. Examiner remboursements, réconciliations tardives et billets de simulation avant toute conclusion. Une interruption entre commit et insertion locale peut perdre une mesure.
3. Marketing et Produit suivent les volumes distincts et les ratios par étape, canal, produit et plateforme. Compter une fois chaque couple parcours et méthode. Pour chaque moyen, afficher sélection parmi les offres, tentative parmi les sélections et confirmation parmi les tentatives. Présenter séparément les parcours sans correspondance et les erreurs. Attendre 24 h pour Bus et 14 jours pour Colis avant de conclure à un abandon.
4. Direction suit réservations réglées, billets émis, pré-enregistrements et règlements aller, délais médians et conversion par canal. Agréger l'activité web par agence pseudonymisée et rôle. Pour les comptes multirôles, le premier rôle par ordre alphabétique n'indique pas forcément le rôle exercé. Exclure chiffre d'affaires et attribution publicitaire.
5. Après deux semaines de collecte validée, revoir avec Produit et Marketing les écarts de comptage, les principaux abandons et les fenêtres.

## Replays désactivés

Candidats à valider en staging pour OPS, KORA POINT et Entreprise uniquement sur recherche et résultats Bus. Exclure guichet Colis, identité, passagers, paiement, caisse, documents, notifications et assistance. Vérifier le masquage intégral des textes, champs, images et attributs sensibles, les changements de page Inertia et l'absence de corps réseau. Tester avec données synthétiques. Faire valider les personnes nommément habilitées Produit et Marketing et contrôler les refus d'accès. Après validation seulement, prévoir 10 % des sessions éligibles en production. Aucun enregistreur n'est activé par ce lot.

## Brouillons SQL pour PostHog

À vérifier sur des données synthétiques avant de partager un tableau. Régler la période et le projet dans chaque vue. La première requête compte des événements distincts, y compris les billets multiples d'une même réservation.

```sql
SELECT toDate(timestamp) AS day, properties.product AS product,
       properties.channel AS channel, event, uniqExact(uuid) AS volume
FROM events
WHERE timestamp >= now() - INTERVAL 30 DAY
  AND event IN ('bus_booking_paid','bus_ticket_issued','parcel_preregistered',
                'parcel_weighed','parcel_paid','payment_failed','sale_error')
GROUP BY day, product, channel, event
ORDER BY day DESC, product, channel, event
```

La deuxième mesure le passage de la proposition à la sélection. Elle conserve les parcours sans clic et ignore les cohortes encore ouvertes. Filtrer les moyens absents avant toute comparaison. Une seconde tentative avec le même moyen ne change pas le dénominateur.

```sql
WITH offers AS (
  SELECT properties.product AS product, properties.channel AS channel,
         properties.web_journey AS journey, properties.method AS method,
         minIf(timestamp, event = 'payment_method_offered') AS offered,
         maxIf(timestamp, event = 'payment_method_selected') AS selected
  FROM events
  WHERE timestamp >= now() - INTERVAL 30 DAY
    AND properties.web_journey IS NOT NULL AND properties.method IS NOT NULL
    AND event IN ('payment_method_offered','payment_method_selected')
  GROUP BY product, channel, journey, method
  HAVING countIf(event = 'payment_method_offered') > 0
)
SELECT product, channel, method, count() AS proposals,
       countIf(selected >= offered AND dateDiff('second', offered, selected)
               <= if(product = 'bus', 86400, 1209600)) AS selections,
       round(100.0 * selections / nullIf(proposals, 0), 1) AS selection_pct
FROM offers
WHERE dateDiff('second', offered, now()) >= if(product = 'bus', 86400, 1209600)
GROUP BY product, channel, method
```

Pour l'activité interne, utiliser les recherches par rôle et agence. Les devis recalculés sont des interactions et ne représentent pas des ventes.

```sql
SELECT properties.agency AS agency, properties.role AS role,
       properties.product AS product, count() AS searches,
       countIf(toInt64OrZero(toString(properties.results)) = 0) AS empty_results
FROM events
WHERE timestamp >= now() - INTERVAL 30 DAY
  AND event = 'search_performed' AND properties.agency IS NOT NULL
GROUP BY agency, role, product
```
