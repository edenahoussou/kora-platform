# KORA OPS Web — Créer un départ ponctuel

**Plan de maquette interactive · soumis à validation**

L’agent ou le responsable d’exploitation ajoute un départ exceptionnel qui ne figure pas dans la programmation. Il peut assurer un direct, reprendre une portion de ligne ou définir une desserte inhabituelle. À 7 h 30, par exemple, il peut décider d’assurer à 9 h uniquement la portion Bohicon → Parakou d’un service qui part habituellement de Cotonou.

Le point d’entrée est **Programmation → Départ ponctuel**. Les trois étapes restent identiques pour tous les trajets. L’agent décrit où le bus prend et dépose des voyageurs. Une ligne connue peut accélérer la saisie. Un trajet absent du catalogue suit le même parcours. La maquette utilise les arrêts actifs référencés dans Programmation. Les affectations, les tarifs et les résultats de publication sont simulés dans le navigateur.

## 1. Trajet et horaire

La page **Créer un départ ponctuel** s’ouvre directement sur les champs **Point de départ** et **Point d’arrivée**. Deux points distincts définissent un direct. Aucun choix préalable de catégorie, de modèle ou de ligne. Présenter ensuite la date et l’heure.

| Intention de l’agent | Interaction |
| --- | --- |
| Assurer un direct | Choisir les deux points. Le résumé affiche **Bohicon → Parakou · Direct**. L’agent peut immédiatement continuer. |
| Desservir quelques arrêts | Utiliser **Ajouter un arrêt** pour chacun des points intermédiaires voulus. Afficher le trajet dans l’ordre de passage, permettre de déplacer ou de retirer un arrêt. |
| Reprendre une portion de ligne | Après le choix des deux points, proposer **Reprendre les arrêts de la ligne** si une desserte connue les relie dans ce sens. Importer uniquement les arrêts compris entre eux, puis laisser l’agent les ajuster. Si plusieurs lignes conviennent, présenter leurs dessertes dans ce raccourci facultatif. |
| Créer un trajet inhabituel | Si aucune ligne ne correspond, conserver les points saisis et laisser **Continuer** disponible. La liste déroulante permet de rechercher et sélectionner un point d’arrêt de Programmation par son nom ou le code d’une ligne qui le dessert. La recherche accepte les termes sans accents. |

Depuis un planning filtré sur une ligne, présenter son trajet en suggestion modifiable. La recherche reste ouverte aux autres points. Reprendre la journée consultée, avec aujourd’hui par défaut. L’agent choisit le fuseau du point de départ dans la liste du corridor KORA, à côté de l’heure. La liste propose le Bénin, le Togo, le Ghana et la Côte d’Ivoire. Le fuseau de Programmation est proposé par défaut s’il figure dans la liste. Si une estimation d’arrivée est disponible pour la **desserte choisie**, l’afficher avec sa date. Sinon, proposer de renseigner une arrivée estimée pour vérifier la disponibilité du bus. Le brouillon reste accessible entre-temps.

Si un autre départ emprunte le même trajet au même horaire, le signaler à côté de l’heure. Un deuxième bus peut assurer le renfort. Réévaluer les disponibilités après modification du trajet ou du créneau. Pour une heure passée, proposer une correction avant publication.

**Actions** — **Continuer** ouvre l’affectation. **Enregistrer le brouillon** devient disponible dès que les deux points, la date et l’heure sont renseignés et valides.

## 2. Bus et équipage

Rappeler le créneau à couvrir, départ et arrivée estimée compris. Afficher en premier les bus disponibles. Chaque option présente le code du bus et sa **capacité vendable**. Placer ensuite la section dépliable **Indisponibles**, avec le motif pour chaque véhicule. Exemple fictif : **« K-08 · déjà affecté de 8 h à 14 h »**.

Si tous les bus sont indisponibles, laisser le trajet saisi à l’écran et proposer **Modifier l’horaire** et **Enregistrer le brouillon**. Appliquer le même principe à un bus sans place vendable. Si un changement de créneau rend le bus choisi indisponible, le signaler près du choix et demander une nouvelle affectation avant publication.

Présenter **Équipage (facultatif)** après le bus. La maquette permet de renseigner le chauffeur et le convoyeur. Si une affectation manque, afficher **« Équipage à compléter »**. L’agent peut continuer avec un bus disponible disposant de places vendables. Une affectation en conflit peut être corrigée ou retirée.

**Actions** — **Retour**, **Enregistrer le brouillon**, **Vérifier le départ**.

## 3. Vérification

Présenter une phrase que l’agent peut relire à voix haute : **« Bohicon → Parakou, aujourd’hui à 9 h, avec le bus K-17. »** Indiquer **Direct** ou énumérer dans l’ordre les arrêts effectivement desservis. Faire suivre la date complète, l’arrivée estimée, la capacité vendable et l’équipage. Chaque rubrique a une action **Modifier** qui ramène au bon champ en conservant les autres valeurs. Au retour, actualiser le récapitulatif et les contrôles qui dépendent du changement.

Placer la conséquence commerciale immédiatement au-dessus de l’action finale.

| Situation simulée | Message et actions |
| --- | --- |
| Tarif applicable et vente encore ouverte | Afficher l’heure limite de vente et **« Ce départ sera ouvert à la vente dès sa publication. »** Action principale **Publier le départ**. |
| Heure limite atteinte, départ encore à venir | Afficher **« La vente est fermée depuis 8 h 45. Vous pouvez encore publier ce départ pour l’exploitation. »** Proposer **Modifier l’heure** et **Publier hors vente**. |
| Trajet exceptionnel sans tarif connu | Proposer **Renseigner un tarif ponctuel** et **Publier hors vente**. Pour un direct, le champ **Prix du billet (FCFA)** rappelle les deux points concernés. Avec des arrêts intermédiaires, indiquer pour quel couple de points le prix est valable. Dès la saisie d’un tarif valide, actualiser l’aperçu de vente pour la desserte tarifée en tenant compte de l’heure limite. |
| Bus indisponible ou sans place vendable | Expliquer le blocage et proposer **Choisir un autre bus**. L’enregistrement en brouillon reste possible. |

À cette étape, **Enregistrer le brouillon** reste une action distincte. Un double clic sur la publication produit une seule entrée. Si l’agent publie un brouillon repris, la même entrée change d’état.

## 4. Retrouver le résultat dans le planning

Après enregistrement ou publication, ouvrir le planning **à la date du départ**, rendre son créneau visible et mettre en évidence le départ créé avec son origine et sa destination réelles. Si les filtres précédents masquent le résultat, ajuster les seuls filtres nécessaires et l’indiquer. L’agent doit pouvoir identifier son renfort même lorsque deux bus partent à la même minute.

| Résultat | Ce que l’agent retrouve au créneau choisi |
| --- | --- |
| Brouillon | **Brouillon · hors vente**, trajet, heure, code du bus ou **Bus à affecter**, action **Reprendre**. Proposer de rouvrir la première étape incomplète. |
| Départ publié dans la fenêtre de vente | Trajet, heure, code du bus et **Publié · vente ouverte**. Afficher **Équipage à compléter** si nécessaire. |
| Départ publié hors vente | Afficher **Publié · vente fermée** après la limite horaire. Si le tarif manque, afficher **Publié · tarif à définir** avec **Compléter le tarif**. Après enregistrement, actualiser la même entrée et son état de vente selon l’heure limite. |

Si l’agent quitte avec des modifications, proposer **Continuer la saisie** et **Quitter sans enregistrer**. Ajouter **Enregistrer le brouillon** lorsque les deux points, la date et l’heure sont valides. Lors de la reprise d’un brouillon, quitter sans enregistrer restaure sa dernière version enregistrée.

## 5. Direction visuelle et fonctionnement de la démo

- **Sur ordinateur**, placer le formulaire à gauche et un récapitulatif compact à droite. Garder le trajet, la date et l’heure au même endroit d’une étape à l’autre. À la vérification, utiliser un seul récapitulatif détaillé pour éviter une double lecture.
- **Sur mobile**, passer à une colonne. Afficher **Étape 2 sur 3 · Bus et équipage**, puis un résumé compact du trajet. Les boutons restent accessibles au clavier et au toucher, avec le focus ramené au titre d’étape ou au champ en erreur.
- Reprendre les surfaces claires et sombres, les titres bleu marine en thème clair, la typographie Geist et l’accent or de KORA OPS. Réserver l’accent à l’action principale. Donner un libellé textuel à chaque état. Une mise en évidence brève du départ dans le planning respecte la préférence de réduction des animations. [Système visuel KORA OPS](design-system.md)
- Identifier le contexte par **Données de démonstration**. Conserver localement les brouillons et départs simulés après actualisation et réouverture du navigateur. **Réinitialiser la démo** restaure le jeu initial après confirmation. Les actions de création, de reprise, de publication et de réinitialisation s’appliquent exclusivement aux données fictives.

## 6. Recette proposée

Utiliser une horloge de démonstration fixée à **7 h 30** pour que le même scénario soit testable à toute heure. Les véhicules, les affectations et les heures limites ci-dessous sont des exemples de maquette.

| Mise en situation | Résultat observable |
| --- | --- |
| Depuis le planning filtré sur Cotonou → Parakou, créer Bohicon → Parakou à 9 h. | La date est reprise. Le départ commence bien à Bohicon. En reprenant les arrêts de la ligne, l’agent récupère uniquement ceux de cette portion. |
| Choisir deux points également desservis par une ligne, puis continuer immédiatement. | Le trajet reste direct. Aucun arrêt intermédiaire à décocher. |
| Créer un trajet entre deux points sans ligne commune et ajouter un arrêt facultatif. | Le parcours reste accessible. Le récapitulatif et le planning reprennent la desserte choisie. Le statut de vente correspond au tarif et à l’heure limite simulés. |
| Renseigner un prix ponctuel pour un direct dont la vente est encore ouverte. | Avant publication, le résumé indique le prix en FCFA et les deux points couverts. Le départ apparaît ensuite en vente. |
| Publier ce direct hors vente puis renseigner le prix depuis le planning. | La même entrée passe de **Publié · tarif à définir** à **Publié · vente ouverte** si le délai le permet. Après la limite, la vente reste fermée. |
| Chercher le bus K-08 déjà affecté au départ de 8 h. | La section des indisponibles explique son créneau. L’agent choisit K-17 avec sa capacité affichée ou enregistre son brouillon. |
| Enregistrer sans bus, actualiser puis reprendre depuis le planning. | Le brouillon est identifiable à 9 h, hors vente. Après affectation et publication, il reste une seule entrée pour ce renfort. |
| Ajouter un renfort à l’heure exacte d’un départ existant. | Un avertissement identifie le départ existant. Les deux départs peuvent coexister avec des bus disponibles distincts. |
| Publier avec un bus admissible et un équipage incomplet. | La confirmation indique l’effet sur la vente. Le planning s’ouvre à la bonne date avec le renfort visible et le rappel d’équipage. |
| À 7 h 30, choisir un départ futur dont la vente a fermé à 7 h 25. | L’agent peut corriger l’heure ou publier hors vente. Le planning indique **Publié · vente fermée**. |
| Quitter avant puis après avoir atteint le minimum enregistrable. | Les choix de sortie correspondent aux données saisies. **Continuer la saisie** préserve les valeurs. |
| Refaire le parcours sur mobile puis réinitialiser la démo. | Les trois étapes et les corrections sont utilisables sur une colonne. La réinitialisation restaure les départs fictifs de départ. |

**Critère de validation UX.** À partir du cas de 9 h, demander à un agent de préparer le renfort, de l’interrompre faute de bus, puis de le reprendre et de le publier. Sans guidage oral, peut-il retrouver son brouillon, expliquer l’indisponibilité de K-08 et dire si son départ sera vendable avant de confirmer ?

**Passage à la phase backend.** La création unitaire actuelle exige une ligne et un bus. Pour réaliser cette maquette en production, il faudra représenter les points réellement desservis par chaque départ et les utiliser pour le planning, les affectations, la vente et l’embarquement. Un arrêt omis ne doit pas être proposé à la vente sur ce départ. Cette phase devra aussi prendre en charge le tarif propre à un départ et son ajout après publication. La possibilité d’enregistrer et de reprendre un brouillon ponctuel sans bus est une évolution métier à traiter après validation visuelle. La disponibilité réelle des ressources et l’heure limite de vente devront alors être revérifiées au moment de publier. [Contrat de création](../apps/kora-ops-web/app/Modules/Departures/Http/Requests/StoreDepartureRequest.php) · [Calcul de la limite de vente](../apps/kora-ops-web/app/Modules/Departures/Actions/ResolveDepartureSellabilityAction.php)
