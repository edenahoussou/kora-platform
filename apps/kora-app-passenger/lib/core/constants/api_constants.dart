/// Constantes liées à l'API backend.
///
/// Les chemins d'authentification suivent `docs/mintlify/authentication.mdx`
/// et la spec OpenAPI du dépôt ; les autres restent des placeholders tant
/// que leur endpoint n'est pas documenté.
///
/// L'URL de base n'est PAS ici : elle dépend de l'environnement (dev /
/// staging / prod) et vit dans [AppEnv.apiBaseUrl] (voir
/// `core/env/app_env.dart`). Ce fichier ne contient que ce qui ne change
/// jamais selon l'environnement : timeouts et chemins d'endpoints.
class ApiConstants {
  /// L'identifiant de la fiche iOS, tel que le porte le projet Xcode.
  ///
  /// Sert à demander à Apple quelle version est **en ligne** : l'app
  /// installée ne peut pas le savoir d'elle-même, puisqu'elle est
  /// antérieure à la publication qu'on cherche à annoncer.
  static const String iosBundleId = 'com.koraexpress.passenger';

  /// Le contrôle de version, public et limité en débit.
  ///
  /// C'est la release **confirmée** côté KORA qui fait foi : elle dit en
  /// plus si la mise à jour est obligatoire, ce que la boutique ne sait
  /// pas dire.
  static const String appUpdateCheck = '$_v1/apps/passenger_mobile/update';

  /// La boutique interrogée. Une fiche publiée au Bénin seulement
  /// répondrait « introuvable » à une recherche sans pays.
  static const String storeCountry = 'bj';

  const ApiConstants._();

  /// Délai maximum (en millisecondes) pour établir la connexion.
  static const int connectTimeoutMs = 15000;

  /// Délai maximum (en millisecondes) pour recevoir une réponse.
  static const int receiveTimeoutMs = 15000;

  /// Délai maximum (en millisecondes) pour envoyer une requête (upload).
  static const int sendTimeoutMs = 15000;

  // --- Endpoints ---
  // Regroupés ici pour que chaque appel réseau utilise TOUJOURS une
  // constante plutôt qu'une chaîne de caractères écrite en dur.
  //
  // Exemple d'utilisation dans un data source :
  // dio.post(ApiConstants.login, data: {...});

  /// Préfixe commun à toute l'API : les URLs de base s'arrêtent au
  /// domaine (voir [AppEnv.apiBaseUrl]).
  static const String _v1 = '/api/v1';

  /// Les liaisons Colis ouvertes au dépôt.
  ///
  /// Publique et limitée à 30 appels par minute : elle répond avant
  /// toute session, ce qui permet d'annoncer le réseau à quelqu'un qui
  /// n'a pas encore de compte.
  static const String parcelCorridors = '$_v1/parcels/corridors';

  /// `POST parcels/quote` : le prix d'un corridor pour un poids donné.
  ///
  /// Publique elle aussi, et limitée à 30 appels par minute : le devis
  /// se demande quand le poids est posé, pas à chaque pression sur le
  /// curseur. **Le calcul fait autorité côté serveur** — l'app n'envoie
  /// jamais de montant.
  static const String parcelQuoteV1 = '$_v1/parcels/quote';

  /// `POST parcels` : le pré-enregistrement d'un envoi.
  ///
  /// Demande une session et le droit `parcels.customer`, et porte une
  /// clé d'idempotence : deux appels qui la partagent ne créent qu'un
  /// seul dossier. Limitée à 20 appels par minute.
  static const String parcels = '$_v1/parcels';

  /// `GET parcels/{uuid}` : l'état d'un envoi, tel que le guichet l'a
  /// laissé.
  ///
  /// C'est cette route qui rend la main après la pesée : elle porte le
  /// poids constaté sur la balance, l'issue du contrôle et le devis
  /// arrêté. L'app ne devine aucun de ces trois-là.
  static String parcel(String uuid) => '$_v1/parcels/$uuid';

  /// `GET parcels/{uuid}/payment-methods` : les moyens acceptés pour cet
  /// envoi.
  ///
  /// Le catalogue n'est pas celui du billet : il dépend du pays du hub
  /// de dépôt, et le Wallet n'y figure que si le corridor autorise
  /// l'encaissement au guichet.
  static String parcelPaymentMethods(String uuid) =>
      '$_v1/parcels/$uuid/payment-methods';

  /// `POST parcels/{uuid}/payments` : règle l'envoi.
  ///
  /// Porte une clé d'idempotence, comme le pré-enregistrement : un
  /// double appui ne doit jamais ouvrir deux encaissements.
  static String parcelPayments(String uuid) => '$_v1/parcels/$uuid/payments';

  /// `GET parcels/{uuid}/payments/{payment}` : l'état connu du paiement,
  /// sans rien demander au prestataire.
  static String parcelPayment(String parcelUuid, String paymentUuid) =>
      '$_v1/parcels/$parcelUuid/payments/$paymentUuid';

  /// `POST parcels/{uuid}/payments/{payment}/verify` : demande au
  /// serveur d'interroger le prestataire maintenant.
  static String parcelPaymentVerify(String parcelUuid, String paymentUuid) =>
      '$_v1/parcels/$parcelUuid/payments/$paymentUuid/verify';

  /// `GET parcels` : les envois du titulaire, les plus récents d'abord.
  static const String parcelsList = parcels;

  /// `GET parcels/tracking/{reference}` : le suivi public.
  ///
  /// **Route publique et volontairement pauvre** : ni nom, ni téléphone,
  /// ni contenu, ni code de retrait. Elle se partage sans exposer
  /// personne, et c'est tout son intérêt.
  static String parcelTrackingByReference(String reference) =>
      '$_v1/parcels/tracking/$reference';

  /// `GET parcels/{uuid}/documents` : reçu, étiquette et preuve de
  /// remise, quand ils existent.
  static String parcelDocuments(String uuid) => '$_v1/parcels/$uuid/documents';

  /// `GET parcels/{uuid}/receipt.pdf` : le reçu officiel en PDF, rendu
  /// par le serveur.
  ///
  /// Réservé à l'expéditeur, et seulement une fois l'envoi réglé : le
  /// serveur répond 422 `parcel_receipt_unavailable` tant qu'aucun
  /// paiement n'est soldé.
  static String parcelReceiptPdf(String uuid) =>
      '$_v1/parcels/$uuid/receipt.pdf';

  /// `GET parcels/{uuid}/label.pdf` : l'étiquette de dépôt en PDF.
  static String parcelLabelPdf(String uuid) => '$_v1/parcels/$uuid/label.pdf';

  /// `POST parcels/{uuid}/incidents` : ouvre un signalement.
  static String parcelIncidents(String uuid) => '$_v1/parcels/$uuid/incidents';

  /// `POST parcels/{uuid}/cancel` : abandonne un envoi encore
  /// pré-enregistré, avant inspection et paiement.
  static String parcelCancel(String uuid) => '$_v1/parcels/$uuid/cancel';

  /// `POST parcels/{uuid}/share` : émet un lien de suivi révocable.
  ///
  /// Le serveur tire un jeton de 48 caractères et n'en garde que le
  /// hachage : le lien se partage sans exposer le dossier, et chaque
  /// émission invalide le précédent. `DELETE` sur la même route le
  /// révoque sur-le-champ.
  static String parcelShare(String uuid) => '$_v1/parcels/$uuid/share';

  // --- Authentification (documentée) ---

  /// Demande d'un code à 6 chiffres. Corps : `email` + `purpose`.
  static const String otpRequest = '$_v1/auth/otp/request';

  /// Vérification du code. Rend un `verification_token` à usage unique.
  static const String otpVerify = '$_v1/auth/otp/verify';

  /// Création du compte : PIN + empreinte d'appareil. Rend le token.
  static const String registerComplete = '$_v1/auth/register/complete';

  /// Connexion e-mail + PIN. Répond 202 `requires_otp` si l'appareil est
  /// inconnu, auquel cas il faut repasser par l'OTP puis rappeler ce
  /// même endpoint avec le `verification_token`.
  static const String login = '$_v1/auth/login';

  static const String logout = '$_v1/auth/logout';
  static const String me = '$_v1/auth/me';

  /// PIN oublié (après un OTP `pin_reset`).
  static const String pinReset = '$_v1/auth/pin/reset';

  /// Changement de PIN par un utilisateur connecté.
  static const String pinChange = '$_v1/auth/pin/change';

  // --- Notifications push ---

  /// Configuration Firebase **publique** de l'app, par plateforme.
  ///
  /// Authentifié. `?platform=android|ios`. Répond `{enabled: false}` seul
  /// quand l'intégration n'est pas configurée côté OPS : il n'y a alors
  /// rien à initialiser, et l'app se tait plutôt que d'échouer.
  ///
  /// La clé privée du compte de service ne transite jamais par ici —
  /// elle reste au serveur, qui est seul à envoyer les notifications.
  static String passengerFirebaseConfiguration(String platform) =>
      '$_v1/auth/passenger/firebase-configuration?platform=$platform';

  /// Jeton FCM de l'appareil courant.
  ///
  /// `PUT`, authentifié. Corps `{enabled: true, push_token: "…"}` pour
  /// l'inscrire, `{enabled: false}` pour l'effacer — c'est ce second
  /// appel qui sert à la déconnexion.
  static String devicePushToken(String deviceUuid) =>
      '$_v1/auth/devices/$deviceUuid/push-token';

  // --- Centre de notifications ---

  /// Les notifications du voyageur, de la plus récente à la plus ancienne.
  ///
  /// Authentifié, paginé : `per_page` plafonne à 50, et `meta.unread_count`
  /// donne le compteur de non-lues sans second appel. C'est la même file
  /// que celle qui part en push — l'écran la relit, il ne la reconstitue
  /// pas à partir des notifications reçues.
  static String passengerNotifications({int page = 1, int perPage = 20}) =>
      '$_v1/auth/passenger/notifications?page=$page&per_page=$perPage';

  /// Marque une notification lue. `POST`, authentifié.
  static String passengerNotificationRead(String uuid) =>
      '$_v1/auth/passenger/notifications/$uuid/read';

  /// Marque toutes les notifications lues. `POST`, authentifié.
  static const String passengerNotificationsReadAll =
      '$_v1/auth/passenger/notifications/read-all';

  // --- Chat support (tawk.to) ---

  /// La configuration du chat support pour le passager connecté.
  ///
  /// Authentifié. Rend `{enabled: false}` seul quand l'intégration est
  /// éteinte ou jamais configurée : il n'y a alors pas de chat, et
  /// l'entrée disparaît de l'application sans message d'erreur.
  ///
  /// Les identifiants rendus sont publics. La clé d'API tawk.to, elle,
  /// ne transite jamais : le serveur s'en sert pour signer l'identité du
  /// passager et n'envoie que la signature.
  static const String passengerSupportChatConfiguration =
      '$_v1/auth/passenger/support-chat-configuration';

  /// Déverrouillage après trop d'erreurs de PIN (OTP `account_unlock`).
  static const String unlock = '$_v1/auth/unlock';

  static const String devices = '$_v1/auth/devices';
  static String device(String uuid) => '$devices/$uuid';

  static const String preferences = '$_v1/auth/preferences';

  // --- Catalogue Bus (documenté) ---
  //
  // Suit `docs/mintlify/guides/bus-search.mdx` et la spec OpenAPI du
  // dépôt. Ces trois endpoints sont **publics** : ils répondent sans
  // token, ce qui permet de chercher un départ avant de se connecter.

  /// Villes desservies, dérivées des arrêts actifs. Réponse mise en cache
  /// côté serveur. Aucun paramètre.
  static const String busCities = '$_v1/bus/cities';

  /// Lignes du réseau, avec leurs arrêts ordonnés. Filtres facultatifs :
  /// `from` et `to` (noms de villes).
  static const String busLines = '$_v1/bus/lines';

  /// Itinéraires desservant un couple d'arrêts, à une date donnée.
  ///
  /// Remplace `bus/departures`, que MEZ-63 a retiré. Le contrat n'est plus
  /// le même : on interroge des **arrêts** — `from_physical_stop_uuid` et
  /// `to_physical_stop_uuid`, pas des noms de villes — et la réponse rend
  /// des itinéraires, chacun composé d'un ou plusieurs tronçons. `date`
  /// (`aaaa-mm-jj`) est obligatoire ; `passenger_count` est facultatif.
  static const String busItineraries = '$_v1/bus/itineraries';

  /// Plan des sièges d'un départ. Exige `origin_stop_uuid` et
  /// `destination_stop_uuid` en paramètres de requête.
  ///
  /// Seul rescapé de `bus/departures/…` : la liste et le détail d'un départ
  /// sont partis avec MEZ-63, le plan des sièges est resté.
  static String busDepartureSeats(String departureUuid) =>
      '$_v1/bus/departures/$departureUuid/seats';

  /// `POST` : le devis d'un itinéraire, un ou plusieurs tronçons, pour un
  /// nombre de voyageurs donné.
  ///
  /// C'est le seul point d'entrée qui rend la remise de groupe au
  /// passager : `group-discounts` et `group-booking-settings` sont fermés
  /// par la permission `group-discounts.view`, réservée à
  /// l'administration.
  static const String itineraryQuotes = '$_v1/bus/itinerary-quotes';

  /// `POST` : le blocage atomique de tous les sièges d'un groupe.
  static const String itineraryHolds = '$_v1/bus/itinerary-holds';

  /// `GET` : les comptes entreprise dont le voyageur est membre actif.
  ///
  /// Ouvert à tous : sans la permission `company-credit.view`, la réponse
  /// se limite aux comptes du demandeur — et masque leurs plafonds.
  static const String companyAccounts = '$_v1/company-accounts';

  /// `GET` : les billets émis d'une réservation, un par voyageur.
  static String bookingTickets(String reservationUuid) =>
      '$_v1/bookings/$reservationUuid/tickets';

  /// Tous les billets du voyageur connecté, paginés — `GET`.
  static const String tickets = '$_v1/tickets';

  /// Le PDF officiel d'un billet, tel que le backend le génère — `GET`,
  /// réponse binaire.
  ///
  /// Livrée par MEZ-82 : réservée au créateur ou au payeur de la
  /// réservation, pour un billet `issued` ou `used`.
  /// Seul l'UUID du billet y figure, jamais son identifiant numérique.
  static String ticketPdf(String ticketUuid) =>
      '$_v1/tickets/${Uri.encodeComponent(ticketUuid)}/pdf';

  /// Libération d'un blocage avant son échéance (`DELETE`, authentifié).
  /// La clé est l'identifiant de la **réservation**, pas du départ.
  ///
  /// A remplacé `DELETE bus/holds/{uuid}`, retiré par MEZ-63 : côté serveur
  /// c'est la même libération, rangée sous la réservation plutôt que sous
  /// le blocage. Une libération qui échoue ne se voit pas — l'app rend la
  /// main tout de suite — mais les sièges resteraient retenus jusqu'à
  /// l'échéance.
  static String booking(String reservationUuid) =>
      '$_v1/bookings/$reservationUuid';

  /// Identités des voyageurs d'une réservation (`POST`, authentifié).
  ///
  /// Rend la réservation entière, `status` et `expires_at` compris : c'est
  /// l'occasion de resynchroniser le décompte sur ce que dit le serveur.
  static String bookingPassengers(String reservationUuid) =>
      '$_v1/bookings/$reservationUuid/passengers';

  /// Annulation d'une réservation (`POST`, authentifié).
  ///
  /// Libère les sièges, passe les billets en remboursé et clôt la
  /// réservation. Idempotent : annuler une réservation déjà annulée ne
  /// fait rien de plus.
  static String bookingCancel(String reservationUuid) =>
      '$_v1/bookings/$reservationUuid/cancel';

  /// Code promo d'une réservation retenue (`PUT`, authentifié).
  ///
  /// `promo_code` non nul applique la remise, `null` la retire : le
  /// serveur recalcule le total en place, sans toucher aux sièges ni aux
  /// voyageurs.
  static String bookingPromoCode(String reservationUuid) =>
      '$_v1/bookings/$reservationUuid/promo-code';

  // --- Réservation assistée (MEZ-80) ---

  /// `POST` : confie la réservation à une agence ; `GET` : l'état du
  /// dossier.
  static String bookingAssistance(String reservationUuid) =>
      '$_v1/bookings/$reservationUuid/assistance';

  /// `POST` : revient au paiement en ligne tant qu'aucun agent n'a pris le
  /// dossier.
  static String bookingAssistanceResume(String reservationUuid) =>
      '$_v1/bookings/$reservationUuid/assistance/resume-online';

  // --- Paiements (documenté) ---

  /// Catalogue des moyens de paiement actifs (`GET`, authentifié).
  ///
  /// À appeler **avant** d'afficher l'écran de paiement : l'app ne doit
  /// proposer que les providers et les réseaux présents dans la réponse
  /// (voir `docs/mintlify/reference/payments/methods.mdx`).
  ///
  /// Malgré le `security: []` que lui donne `api/openapi.yaml`, la route
  /// est bien derrière `auth:sanctum` : sans token elle répond 401, et
  /// c'est tout le groupe `/payments` qui le fait — même une route
  /// inexistante y répond 401 au lieu de 404. La spec OpenAPI est en
  /// retard sur la page de référence, qui, elle, annonce correctement
  /// « Authentification `Bearer` requise ».
  static const String paymentMethods = '$_v1/payments/methods';

  /// `POST` : lance un paiement pour une réservation retenue.
  static const String paymentInitiate = '$_v1/payments/initiate';

  /// `GET` : l'état d'un paiement, interrogé à la cadence que le serveur
  /// annonce (`polling_interval_seconds`).
  static String payment(String paymentUuid) => '$_v1/payments/$paymentUuid';

  /// `POST` : demande au serveur de vérifier lui-même auprès du provider.
  ///
  /// Distinct de [payment], qui ne fait que relire l'état connu : c'est
  /// l'app qui décide quand forcer une vérification, jamais l'app qui
  /// conclut le paiement.
  static String paymentVerify(String paymentUuid) =>
      '$_v1/payments/$paymentUuid/verify';

  /// `POST` : clôt un paiement encore en vol.
  ///
  /// Une demande laissée en attente verrouille son montant, puisque la
  /// clé d'idempotence rend la même à chaque essai. L'abandonner est la
  /// seule porte de sortie depuis l'app.
  static String paymentCancel(String paymentUuid) =>
      '$_v1/payments/$paymentUuid/cancel';

  // --- Reste de l'API : pas encore documenté ---

  static const String busBooking = '/bus/bookings';

  static const String rideEstimate = '/ride/estimate';
  static const String rideBooking = '/ride/bookings';

  static const String parcelQuote = '/parcels/quote';
  static const String parcelTracking = '/parcels/tracking';

  /// Wallet KORA BUS (MEZ-160) : les soldes, leurs règles et le relevé.
  ///
  /// Les deux chemins déclarés ici avant l'existence du module —
  /// `/wallet/balance` et un `/wallet/transactions` sans préfixe — ne
  /// correspondaient à rien côté serveur.
  static const String wallet = '$_v1/wallet';
  static const String walletTransactions = '$_v1/wallet/transactions';
  static const String walletTopUps = '$_v1/wallet/topups';
  static const String walletReferral = '$_v1/wallet/referral';

  static String walletTopUp(String uuid) => '$_v1/wallet/topups/$uuid';
}
