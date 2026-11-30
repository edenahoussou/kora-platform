/// Clés utilisées pour le stockage local (SharedPreferences et
/// FlutterSecureStorage).
///
/// Centraliser les clés ici évite deux problèmes fréquents : une faute de
/// frappe qui casse silencieusement une lecture/écriture, et deux features
/// différentes qui utilisent la même clé par erreur.
class StorageKeys {
  const StorageKeys._();

  // --- SharedPreferences (données NON sensibles) ---
  static const String themeMode = 'kora_theme_mode';
  static const String onboardingSeen = 'kora_onboarding_seen';
  static const String preferredLanguage = 'kora_preferred_language';

  /// L'invitation à renseigner sa date de naissance a déjà été posée.
  /// Sans elle, elle se rouvrirait à chaque passage par l'accueil.
  static const String birthDatePrompt = 'kora_birth_date_prompt_seen';

  /// Les réservations confiées à une agence depuis ce téléphone : l'API
  /// ne les liste pas.
  static const String assistedBookings = 'kora_assisted_bookings';

  /// Les billets émis, réservation par réservation. C'est eux que l'écran
  /// des QR relit quand le réseau manque à l'embarquement.
  static const String groupTickets = 'kora_group_tickets';

  /// La dernière liste de billets rendue par l'API, telle quelle : sans
  /// elle, l'onglet Voyages est vide hors réseau et le QR devient
  /// injoignable.
  static const String tickets = 'kora_tickets';

  /// Le paiement laissé en cours, pour le reprendre au prochain
  /// lancement. Le parcours vit dans un Bloc du tunnel : l'app fermée,
  /// il disparaît avec tout ce qu'il savait.
  static const String pendingPayment = 'kora_pending_payment';

  /// Les villes desservies, gardées pour que l'accueil s'ouvre sans
  /// réseau plutôt que d'annoncer une panne.
  static const String cities = 'kora_cities';

  // --- FlutterSecureStorage (données SENSIBLES) ---
  // Ne jamais mettre un token, un mot de passe ou une donnée bancaire
  // dans SharedPreferences : toujours passer par FlutterSecureStorage
  // (voir core/di/injector.dart, DioClient est câblé sur cette clé via
  // `getAccessToken`, et packages/flutter-networking/lib/src/dio_client.dart
  // pour l'intercepteur qui le lit).
  static const String accessToken = 'kora_secure_access_token';
  static const String refreshToken = 'kora_secure_refresh_token';
  static const String userId = 'kora_secure_user_id';

  /// Date d'expiration du token (ISO 8601). Il n'existe pas d'endpoint de
  /// rafraîchissement : l'app doit savoir toute seule quand la session est
  /// périmée, sans attendre un 401.
  static const String tokenExpiresAt = 'kora_secure_token_expires_at';

  /// Profil du dernier utilisateur connecté, en JSON. Permet d'ouvrir
  /// l'app sur son nom sans attendre le réseau.
  static const String authUser = 'kora_secure_auth_user';

  /// Dernier compte connecté, tel qu'on s'y reconnecte : le téléphone du
  /// compte, ou son e-mail s'il n'en a pas. Survit à la déconnexion :
  /// c'est lui que l'écran de connexion affiche (« Bon retour parmi
  /// nous »), et sans lui il faudrait redemander qui vous êtes à chaque
  /// fois.
  static const String lastIdentifier = 'kora_secure_last_identifier';

  /// L'ancienne clé, qui ne gardait qu'une adresse e-mail.
  ///
  /// Relue une dernière fois quand [lastIdentifier] est vide : une app
  /// déjà installée a son e-mail ici, et l'effacer ferait réapparaître un
  /// écran de connexion anonyme à la mise à jour.
  static const String lastEmail = 'kora_secure_last_email';

  /// L'appareil rattaché à la session ouverte. Sans lui, l'écran
  /// Sécurité ne saurait plus, après un redémarrage, lequel des
  /// appareils listés est celui qu'on tient en main.
  static const String authDevice = 'kora_secure_auth_device';

  /// Empreinte de l'appareil envoyée à l'API. Générée une fois puis
  /// relue : c'est sa stabilité qui évite un OTP à chaque connexion.
  static const String deviceFingerprint = 'kora_secure_device_fingerprint';

  /// Configuration Firebase mise en cache, **en préférences simples et
  /// non dans le stockage sécurisé**.
  ///
  /// Deux raisons. D'abord, elle est publique : clé d'API web,
  /// identifiant de projet, numéro d'expéditeur, identifiant d'app — rien
  /// qu'un décompilateur ne lirait dans n'importe quelle app Firebase.
  /// Ensuite et surtout, c'est l'isolat de fond qui la relit : réveillé
  /// par une notification alors que l'app est tuée, il n'a ni session ni
  /// réseau, et doit initialiser Firebase avec ce qu'il trouve sur
  /// l'appareil.
  static const String firebaseConfiguration = 'kora_firebase_configuration';

  /// Le topic d'annonces auquel cette installation est abonnée.
  ///
  /// Gardé pour pouvoir le **résilier** le jour où il change — passage
  /// de la recette à la production, par exemple. Sans cette trace, on
  /// ne saurait pas quoi résilier.
  static const String releaseTopic = 'kora_release_topic';
}
