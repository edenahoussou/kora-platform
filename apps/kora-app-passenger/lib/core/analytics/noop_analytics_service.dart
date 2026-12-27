import 'analytics_service.dart';

/// Implémentation inerte de [AnalyticsService] : ne collecte et n'envoie rien.
///
/// Utilisée quand l'analytics est éteint (aucune clé configurée) — le défaut.
/// Les call-sites appellent les mêmes méthodes sans se soucier de l'état : ici
/// elles ne font rien.
class NoopAnalyticsService implements AnalyticsService {
  const NoopAnalyticsService();

  @override
  Future<void> init() async {}

  @override
  Future<void> identify(String distinctId) async {}

  @override
  Future<void> reset() async {}

  @override
  Future<void> startJourney() async {}

  @override
  Future<void> trackSearchPerformed({required int resultCount}) async {}

  @override
  Future<void> trackPaymentMethodSelected({
    required String method,
    String? provider,
  }) async {}

  @override
  Future<void> trackScreen(String name) async {}

  @override
  Future<void> setCapturePaused(bool paused) async {}
}
