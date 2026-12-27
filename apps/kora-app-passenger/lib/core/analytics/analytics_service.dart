/// Service analytics de l'app passager : la **seule** porte vers PostHog.
///
/// Règle d'architecture (Clean Architecture) : aucune autre couche n'importe
/// `posthog_flutter` directement. On passe toujours par cette interface, ce qui
/// isole le SDK, garde les call-sites lisibles (méthodes métier, pas de chaînes
/// brutes) et permet l'implémentation Noop quand l'analytics est éteint.
///
/// Deux implémentations :
/// - `PostHogAnalyticsService` : active, quand une clé est configurée.
/// - `NoopAnalyticsService` : ne fait rien, quand l'analytics est éteint.
///
/// Le choix se fait une fois au démarrage selon `AnalyticsConfig`.
abstract interface class AnalyticsService {
  /// Initialise le SDK (setup PostHog + super-propriétés). Appelé une seule
  /// fois au bootstrap, avant `runApp`. No-op si l'analytics est éteint.
  Future<void> init();

  /// Associe la session analytique à un identifiant **opaque** du voyageur
  /// (un pseudonyme stable fourni par l'app, jamais un e-mail ou un
  /// téléphone). À appeler après connexion.
  Future<void> identify(String distinctId);

  /// Réinitialise l'identité analytique : à la **déconnexion** ou au
  /// **changement de compte** (MEZ-184). Les événements suivants repartent
  /// anonymes, et la clé de parcours est oubliée.
  Future<void> reset();

  /// Démarre un nouveau parcours (Bus ou Colis) : génère une clé opaque
  /// [AnalyticsProps.journeyId] et la porte sur les événements suivants
  /// jusqu'au prochain appel. C'est la clé de jointure app↔serveur (MEZ-183).
  Future<void> startJourney();

  /// `search_performed` — une recherche aboutie, avec le nombre de résultats.
  Future<void> trackSearchPerformed({required int resultCount});

  /// `payment_method_selected` — le client choisit (ou rechange) un moyen.
  /// [method] et [provider] sont des **catégories stables**, pas des libellés
  /// bruts.
  Future<void> trackPaymentMethodSelected({
    required String method,
    String? provider,
  });

  /// Vue d'écran, pour l'analyse d'entonnoir (abandons par étape).
  Future<void> trackScreen(String name);

  /// Suspend (ou reprend) toute capture — événements et replay — autour d'une
  /// saisie sensible ou d'un écran de paiement externe/natif (MEZ-184).
  ///
  /// À suspendre avant la saisie/l'écran externe, à reprendre sur un écran KORA
  /// dont le masquage est validé. L'issue du paiement reste documentée par les
  /// événements serveur.
  Future<void> setCapturePaused(bool paused);
}
