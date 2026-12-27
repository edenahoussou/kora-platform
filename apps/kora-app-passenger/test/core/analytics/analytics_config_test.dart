// La config analytics décide, au démarrage, si PostHog s'allume et sous quel
// nom d'environnement les événements partent. Deux garde-fous MEZ-184 :
// « désactivé par défaut » (aucune clé → éteint) et un nom d'environnement
// stable qui isole staging de la production.

import 'package:flutter_test/flutter_test.dart';
import 'package:kora_app_passenger/core/analytics/analytics_config.dart';
import 'package:kora_app_passenger/core/env/app_env.dart';

void main() {
  group('AnalyticsConfig.disabled', () {
    test('ne collecte rien et n\'expose aucune clé', () {
      const config = AnalyticsConfig.disabled();

      expect(config.enabled, isFalse);
      expect(config.projectApiKey, isEmpty);
      expect(config.host, isEmpty);
      expect(config.sessionReplayEnabled, isFalse);
      expect(config.sessionReplaySampleRate, isNull);
    });
  });

  group('AnalyticsConfig.resolve', () {
    test(
      'reste éteint quand aucune clé n\'est fournie (défaut MEZ-183)',
      () {
        // En `flutter test` sans --dart-define=POSTHOG_API_KEY, le repli dev
        // est vide : l'analytics doit rester totalement éteint, quel que soit
        // l'environnement. C'est la garantie « désactivé par défaut ».
        expect(AnalyticsConfig.resolve(AppEnv.dev).enabled, isFalse);
        expect(AnalyticsConfig.resolve(AppEnv.staging).enabled, isFalse);
        expect(AnalyticsConfig.resolve(AppEnv.prod).enabled, isFalse);
      },
    );
  });

  group('AnalyticsConfig.environmentNameFor', () {
    test('donne un nom d\'environnement stable et distinct', () {
      // Ces chaînes partent sur chaque événement (super-propriété
      // `environment`) et servent à router staging vs production dans PostHog.
      // Un changement ici déplace des données entre projets : on le verrouille.
      expect(AnalyticsConfig.environmentNameFor(AppEnv.dev), 'dev');
      expect(AnalyticsConfig.environmentNameFor(AppEnv.staging), 'staging');
      expect(AnalyticsConfig.environmentNameFor(AppEnv.prod), 'production');
    });
  });
}
