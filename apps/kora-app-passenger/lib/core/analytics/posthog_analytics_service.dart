import 'dart:math';

import 'package:posthog_flutter/posthog_flutter.dart';

import 'analytics_config.dart';
import 'analytics_events.dart';
import 'analytics_service.dart';

/// Implémentation [AnalyticsService] adossée au SDK `posthog_flutter`.
///
/// Seule classe de l'app autorisée à importer `posthog_flutter`.
class PostHogAnalyticsService implements AnalyticsService {
  PostHogAnalyticsService(this._config);

  final AnalyticsConfig _config;
  final Posthog _posthog = Posthog();

  @override
  Future<void> init() async {
    final config = PostHogConfig(_config.projectApiKey)
      ..host = _config.host
      ..captureApplicationLifecycleEvents = true
      // Les profils ne sont créés qu'après identification : avant connexion,
      // tout reste anonyme (vie privée).
      ..personProfiles = PostHogPersonProfiles.identifiedOnly
      ..sessionReplay = _config.sessionReplayEnabled
      ..debug = false;

    // Réglages vie privée du session replay (MEZ-184).
    config.sessionReplayConfig
      // Capture des coordonnées de toucher désactivée.
      ..captureTouches = false
      // Champs et textes masqués par défaut : on révélera sélectivement les
      // libellés publics sûrs avec PostHogUnmaskWidget, écran par écran.
      ..maskAllTexts = true
      // Images masquées (couvre les QR codes rendus comme images).
      ..maskAllImages = true
      // WebView, cartes et autres vues natives masquées.
      ..maskAllPlatformViews = true
      // Painters personnalisés masqués (couvre les QR/décors custom-paint).
      ..maskCustomPaint = true;
    final sampleRate = _config.sessionReplaySampleRate;
    if (sampleRate != null) {
      config.sessionReplayConfig.sampleRate = sampleRate;
    }

    await _posthog.setup(config);

    // Super-propriétés portées par tous les événements.
    await _posthog.register(AnalyticsProps.surface, AnalyticsProps.surfaceApp);
    await _posthog.register(
      AnalyticsProps.environment,
      _config.environmentName,
    );
  }

  @override
  Future<void> identify(String distinctId) =>
      _posthog.identify(userId: distinctId);

  @override
  Future<void> reset() async {
    await _posthog.unregister(AnalyticsProps.journeyId);
    await _posthog.reset();
  }

  @override
  Future<void> startJourney() =>
      _posthog.register(AnalyticsProps.journeyId, _generateOpaqueId());

  @override
  Future<void> trackSearchPerformed({required int resultCount}) =>
      _posthog.capture(
        eventName: AnalyticsEvents.searchPerformed,
        properties: {AnalyticsProps.resultCount: resultCount},
      );

  @override
  Future<void> trackPaymentMethodSelected({
    required String method,
    String? provider,
  }) =>
      _posthog.capture(
        eventName: AnalyticsEvents.paymentMethodSelected,
        properties: {
          AnalyticsProps.paymentMethod: method,
          AnalyticsProps.paymentProvider: ?provider,
        },
      );

  @override
  Future<void> trackScreen(String name) => _posthog.screen(screenName: name);

  @override
  Future<void> setCapturePaused(bool paused) =>
      paused ? _posthog.optOut() : _posthog.optIn();

  /// Identifiant opaque aléatoire (128 bits) en hexadécimal. Sans information
  /// personnelle : sert uniquement de clé de jointure de parcours.
  static String _generateOpaqueId() {
    final random = Random.secure();
    final bytes = List<int>.generate(16, (_) => random.nextInt(256));
    return bytes.map((b) => b.toRadixString(16).padLeft(2, '0')).join();
  }
}
