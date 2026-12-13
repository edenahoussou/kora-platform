import 'environment.dart';
import 'terminal_mode.dart';

/// Configuration centralisée de l'application, résolue une seule fois au
/// démarrage à partir de `--dart-define=ENV=...`. Aucune URL d'API ne doit
/// être écrite en dur ailleurs dans le code : tout passe par [AppConfig].
///
/// Lancement :
///   flutter run --dart-define=ENV=dev
///   flutter run --dart-define=ENV=staging
///   flutter run --dart-define=ENV=prod
class AppConfig {
  AppConfig._({
    required this.environment,
    required this.appName,
    required this.apiBaseUrl,
    required this.enableDebugBanner,
    required this.enableLogging,
    required this.useMockHardware,
    required this.terminalMode,
    required this.ticketSigningPublicKeyBase64,
    required this.venteBordDemo,
    required this.venteGuichetDemo,
  });

  final Environment environment;

  /// Branche le serveur de vente à bord **de démonstration** à la place
  /// du vrai (`OnboardSaleDemoRepository`).
  ///
  /// Échafaudage de recette : les routes `onboard-sale/*` ne sont pas
  /// encore publiées par le backend (voir
  /// `docs/api/plan-api-vente-a-bord-convoyeur.md`), et sans ce drapeau
  /// l'écran de vente n'afficherait que le refus du serveur. Il ne
  /// s'active que par `--dart-define=VENTE_BORD_DEMO=true`, et **jamais
  /// en production** : une vente simulée qui passerait pour vraie
  /// fausserait une recette.
  final bool venteBordDemo;

  /// Branche le dépôt de vente **guichet** de démonstration
  /// (`GuichetSaleDemoRepository`) et fait apparaître l'entrée « vendre
  /// comme au guichet » sur l'accueil.
  ///
  /// Même raison d'être et mêmes gardes que [venteBordDemo] : tant que le
  /// backend ne publie pas de routes guichet avec l'auth ops, cet
  /// échafaudage permet de dérouler le parcours sans parler à un mur. Il
  /// ne s'active que par `--dart-define=VENTE_GUICHET_DEMO=true`, et
  /// **jamais en production**.
  final bool venteGuichetDemo;
  final String appName;
  final String apiBaseUrl;
  final bool enableDebugBanner;
  final bool enableLogging;

  /// Détermine si les adaptateurs P501 (scanner, imprimante) utilisent les
  /// implémentations Mock (`true`, par défaut hors prod) ou le SDK matériel
  /// réel (`false`). Voir document.md § Adaptateurs P501.
  ///
  /// Override explicite : `--dart-define=USE_MOCK_HARDWARE=true|false`.
  /// Sans override, `dev`/`staging` utilisent le Mock et `prod` le matériel
  /// réel.
  final bool useMockHardware;

  /// Matériel de scan/impression pour ce build — P501 ou caméra téléphone
  /// (voir [TerminalMode]). Indépendant de [useMockHardware] : le mock
  /// reste prioritaire et disponible dans les deux modes (utile en
  /// dev/CI sans terminal ni caméra), voir document.md § Adaptateurs P501.
  ///
  /// Override explicite : `--dart-define=TERMINAL_MODE=p501|phone`. Sans
  /// override, tous les environnements utilisent P501 — le mode téléphone
  /// est un choix de build explicite, jamais un défaut silencieux.
  final TerminalMode terminalMode;

  /// Clé PUBLIQUE Ed25519 (base64 standard, 32 octets) utilisée pour
  /// vérifier l'authenticité des billets hors ligne (voir
  /// `TicketQrVerifier`) — le pendant public de la clé privée qui signe
  /// les QR côté backend (`BuildTicketQrPayloadAction`,
  /// `config/tickets.php` → `KORA_TICKET_SIGNING_PUBLIC_KEY`). Non
  /// secrète : safe à embarquer dans le code (voir la commande `php
  /// artisan tickets:public-key`, dont c'est la sortie « Base64 » telle
  /// quelle) — seule la clé privée, restée côté serveur, permet de
  /// signer un billet.
  ///
  /// Résolue via `--dart-define=TICKET_SIGNING_PUBLIC_KEY=...` (comme
  /// `ENV`, voir [init]) — PAS un override direct dans le code comme
  /// [kTerminalModeOverride]/[kUseMockHardwareOverride] : cette clé est
  /// amenée à tourner (rotation périodique), un `--dart-define` passé en
  /// CI au moment du build permet de la changer sans toucher au code
  /// source ni recompiler manuellement. Sans override, retombe sur
  /// [_ticketSigningPublicKeyBase64] — la clé actuelle, valable pour les
  /// 3 environnements pour l'instant (comme `apiBaseUrl` pour
  /// staging/prod) ; passer un `--dart-define` différent par
  /// environnement le jour où chaque backend aura son propre keypair.
  final String ticketSigningPublicKeyBase64;

  /// Valeur par défaut si aucun `--dart-define=TICKET_SIGNING_PUBLIC_KEY`
  /// n'est passé au build — sortie de `php artisan tickets:public-key`
  /// (section "Base64") sur le backend KORA OPS au 23/09/2026. À mettre
  /// à jour ici SI la clé tourne et qu'aucun `--dart-define` n'est
  /// utilisé pour la nouvelle valeur (sinon, rien à changer dans le code
  /// — voir docstring [ticketSigningPublicKeyBase64]).
  static const String _ticketSigningPublicKeyBase64 =
      '9csxdLdBfzIoFPHrt76YDy/F43oY6rtU6gCZEcSFE8A=';

  /// `--dart-define=DISTRIBUTION=play` : build destiné au Play Store. La
  /// mise à jour hors store (MEZ-150) y est coupée, Google ne l'autorise
  /// pas ; la permission d'installation est retirée côté Gradle.
  static const bool isPlayStore =
      String.fromEnvironment('DISTRIBUTION') == 'play';

  static AppConfig? _instance;

  static AppConfig get instance {
    final AppConfig? instance = _instance;
    if (instance == null) {
      throw StateError(
        'AppConfig non initialisé. Appeler AppConfig.init() dans main() avant runApp().',
      );
    }
    return instance;
  }

  static void init() {
    const String rawEnv = String.fromEnvironment('ENV', defaultValue: 'dev');
    final Environment env = EnvironmentX.fromString(rawEnv);

    // `--dart-define=USE_MOCK_HARDWARE=true|false` prime sur l'override
    // committé dans le code, qui prime lui-même sur le défaut par
    // environnement — voir docstring [useMockHardware]. Sans dart-define,
    // le comportement reste exactement celui de [kUseMockHardwareOverride].
    const String rawUseMockHardware = String.fromEnvironment(
      'USE_MOCK_HARDWARE',
    );
    bool resolveUseMockHardware(bool defaultValue) {
      return switch (rawUseMockHardware) {
        'true' => true,
        'false' => false,
        _ => kUseMockHardwareOverride,
      };
    }

    // `--dart-define=TERMINAL_MODE=p501|phone` — même principe, voir
    // docstring [terminalMode] : le dart-define doit pouvoir basculer un
    // build de test en mode téléphone (scan caméra + PDF de confirmation)
    // sans modifier [kTerminalModeOverride], qui reste le défaut.
    const String rawTerminalMode = String.fromEnvironment('TERMINAL_MODE');
    final TerminalMode terminalMode = rawTerminalMode.isEmpty
        ? kTerminalModeOverride
        : TerminalModeX.fromString(rawTerminalMode);

    // --dart-define=TICKET_SIGNING_PUBLIC_KEY=... — voir docstring
    // [ticketSigningPublicKeyBase64] sur pourquoi celle-ci passe par un
    // vrai dart-define plutôt qu'un override direct dans le code.
    const String ticketSigningPublicKeyBase64 = String.fromEnvironment(
      'TICKET_SIGNING_PUBLIC_KEY',
      defaultValue: _ticketSigningPublicKeyBase64,
    );

    // `--dart-define=VENTE_BORD_DEMO=true` — voir docstring
    // [venteBordDemo]. Refusé en production, quoi qu'on passe.
    final bool venteBordDemo =
        const String.fromEnvironment('VENTE_BORD_DEMO') == 'true' &&
        env != Environment.prod;

    // `--dart-define=VENTE_GUICHET_DEMO=true` — voir docstring
    // [venteGuichetDemo]. Refusé en production, quoi qu'on passe.
    final bool venteGuichetDemo =
        const String.fromEnvironment('VENTE_GUICHET_DEMO') == 'true' &&
        env != Environment.prod;

    switch (env) {
      case Environment.dev:
        _instance = AppConfig._(
          environment: env,
          appName: 'KORA OPS (dev)',
          apiBaseUrl: 'http://10.170.40.87/kora-ops-web/public/',
          enableDebugBanner: false,
          enableLogging: true,
          useMockHardware: resolveUseMockHardware(true),
          terminalMode: terminalMode,
          ticketSigningPublicKeyBase64: ticketSigningPublicKeyBase64,
          venteBordDemo: venteBordDemo,
          venteGuichetDemo: venteGuichetDemo,
        );
      case Environment.staging:
        _instance = AppConfig._(
          environment: env,
          appName: 'KORA OPS (staging)',
          apiBaseUrl: 'https://staging.koraexpress.app',
          enableDebugBanner: true,
          enableLogging: true,
          useMockHardware: resolveUseMockHardware(true),
          terminalMode: terminalMode,
          ticketSigningPublicKeyBase64: ticketSigningPublicKeyBase64,
          venteBordDemo: venteBordDemo,
          venteGuichetDemo: venteGuichetDemo,
        );
      case Environment.prod:
        _instance = AppConfig._(
          environment: env,
          appName: 'KORA OPS',
          apiBaseUrl: 'https://prod.koraexpress.app',
          enableDebugBanner: false,
          enableLogging: false,
          useMockHardware: resolveUseMockHardware(false),
          terminalMode: terminalMode,
          ticketSigningPublicKeyBase64: ticketSigningPublicKeyBase64,
          venteBordDemo: venteBordDemo,
          venteGuichetDemo: venteGuichetDemo,
        );
    }
  }
}
