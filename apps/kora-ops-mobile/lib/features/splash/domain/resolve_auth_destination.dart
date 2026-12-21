import '../../../app/router/app_routes.dart';
import '../../auth/presentation/cubit/auth_cubit.dart';
import '../../terminal/domain/terminal_requirement.dart';
import '../../terminal/presentation/cubit/terminal_cubit.dart';

/// Décide de la destination une fois `checkAuthStatus()` **et**
/// `TerminalCubit.bootstrap()` résolus.
///
/// Extrait de `SplashPage` pour être réutilisé tel quel par `OnboardingPage`
/// : un agent qui voit l'onboarding au premier lancement doit atterrir
/// exactement là où le splash l'aurait envoyé s'il l'avait déjà vu — les
/// deux ne doivent jamais diverger sur cette logique.
///
/// Authentifié mais sans terminal lié (`TerminalUnlinked`/`TerminalUnknown`/
/// `TerminalNotUsable`, ou `TerminalInitial`/`TerminalLinking` si appelé
/// avant la résolution) → écran de liaison terminal, jamais `/home`
/// directement — voir `AuthGuard`, qui applique exactement la même règle
/// pour toute navigation ultérieure.
String resolveAuthDestination(
  AuthState authState,
  TerminalState terminalState,
) {
  switch (authState) {
    case AuthAuthenticated(:final user):
      // Chauffeur dispensé de terminal (voir `needsTerminal`) : accueil
      // directement, sans passer par la liaison P501.
      if (!needsTerminal(user)) return AppRoutes.home;
      return terminalState is TerminalLinked
          ? AppRoutes.home
          : AppRoutes.terminalSetup;
    case AuthUnauthenticated(savedIdentifier: final String? savedIdentifier):
      return savedIdentifier == null
          ? AppRoutes.loginEmail
          : AppRoutes.loginPin;
    case AuthInitial() || AuthLoading():
      // Ne devrait pas arriver quand checkAuthStatus() a été attendu — mais
      // peut survenir si le garde-fou du splash a coupé court sur un
      // bootstrap qui traînait (voir `SplashPage._bootstrap`). On envoie
      // alors vers la connexion plutôt que de lever.
      return AppRoutes.loginEmail;
    case AuthCheckFailed(savedIdentifier: final String? savedIdentifier):
      // La lecture locale a échoué : on ne peut pas affirmer l'état de
      // session. Comme `AuthGuard`, on retombe sur la connexion (PIN si
      // l'appareil garde un identifiant, email sinon) plutôt que de lever —
      // le splash ne doit jamais rester bloqué.
      return savedIdentifier == null
          ? AppRoutes.loginEmail
          : AppRoutes.loginPin;
  }
}
