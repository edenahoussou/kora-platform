import '../env/app_env.dart';

/// Configuration runtime de l'analytics PostHog pour l'app passager (MEZ-184).
///
/// **D'où vient la clé ?** La clé de projet PostHog et l'hôte sont des
/// paramètres d'intégration. Par convention KORA, ils vivent côté backend
/// (`IntegrationsSettings`) et sont servis au mobile par un endpoint de config,
/// exactement comme Firebase (`firebase-configuration`) ou tawk.to
/// (`support-chat-configuration`) : réponse `{enabled:false}` quand rien n'est
/// configuré, la clé étant publique (write-only) côté client. Cet endpoint
/// `analytics-configuration` est à publier par MEZ-183 (Banel) — Banel confirme
/// « une clé à saisir côté serveur, un projet par environnement ».
///
/// **En attendant cet endpoint**, un repli **de développement uniquement** lit
/// la clé via `--dart-define`, pour pouvoir recetter sur appareil. Ce repli
/// n'est PAS le mécanisme cible : aucune clé n'est commitée, et sans clé
/// l'analytics reste éteint.
class AnalyticsConfig {
  const AnalyticsConfig({
    required this.enabled,
    required this.projectApiKey,
    required this.host,
    required this.environmentName,
    required this.sessionReplayEnabled,
    this.sessionReplaySampleRate,
  });

  /// Analytics totalement éteint : rien n'est collecté ni envoyé. C'est le
  /// défaut tant qu'aucune clé n'est fournie (« désactivé par défaut »,
  /// MEZ-183).
  const AnalyticsConfig.disabled()
      : enabled = false,
        projectApiKey = '',
        host = '',
        environmentName = 'unknown',
        sessionReplayEnabled = false,
        sessionReplaySampleRate = null;

  /// Si `false`, aucune initialisation du SDK : l'app utilise
  /// l'implémentation Noop.
  final bool enabled;

  /// Clé de projet PostHog (publique, côté client).
  final String projectApiKey;

  /// Hôte d'ingestion PostHog (ex. `https://eu.i.posthog.com`).
  final String host;

  /// `dev` | `staging` | `production`. Porté sur chaque événement via la
  /// super-propriété `environment`, et sert à isoler staging de la production
  /// (MEZ-183).
  final String environmentName;

  /// Active l'enregistrement de session (replay). Reste soumis au réglage
  /// « Record user sessions » du projet PostHog côté serveur.
  final bool sessionReplayEnabled;

  /// Taux d'échantillonnage du replay (0..1). `null` : laissé au réglage
  /// distant du projet. L'objectif MEZ-184 est 10 % des sessions éligibles,
  /// à activer seulement après validation du masquage.
  final double? sessionReplaySampleRate;

  // --- Repli développement via --dart-define (jamais le mécanisme cible) ---

  static const String _devApiKey = String.fromEnvironment('POSTHOG_API_KEY');

  static const String _devHost = String.fromEnvironment(
    'POSTHOG_HOST',
    defaultValue: 'https://eu.i.posthog.com',
  );

  static const bool _devSessionReplay = bool.fromEnvironment(
    'POSTHOG_SESSION_REPLAY',
  );

  /// Résout la configuration au démarrage.
  ///
  /// Source cible (à venir) : l'endpoint backend `analytics-configuration`.
  /// Aujourd'hui : repli dev via `--dart-define=POSTHOG_API_KEY=...`. Sans
  /// clé, renvoie [AnalyticsConfig.disabled].
  static AnalyticsConfig resolve(AppEnv env) {
    if (_devApiKey.isEmpty) {
      return const AnalyticsConfig.disabled();
    }
    return AnalyticsConfig(
      enabled: true,
      projectApiKey: _devApiKey,
      host: _devHost,
      environmentName: environmentNameFor(env),
      sessionReplayEnabled: _devSessionReplay,
    );
  }

  /// Nom d'environnement stable pour l'analytics.
  static String environmentNameFor(AppEnv env) {
    switch (env.environment) {
      case Environment.dev:
        return 'dev';
      case Environment.staging:
        return 'staging';
      case Environment.prod:
        return 'production';
    }
  }
}
