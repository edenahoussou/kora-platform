import '../../../app/config/app_config.dart';
import '../../auth/domain/entities/auth_user.dart';
import '../../auth/domain/entities/ops_profile.dart';

/// Qui voit la vente guichet sur l'accueil : l'agence au comptoir et,
/// provisoirement, le convoyeur (voir [OpsProfile.sellsTickets]).
///
/// C'est le serveur qui accepte ou refuse chaque opération. En recette,
/// `--dart-define=VENTE_GUICHET_DEMO=true` ouvre le parcours sur des
/// données simulées (refusé en production).
bool peutVendreAuGuichet(AuthUser? user) {
  if (AppConfig.instance.venteGuichetDemo) return true;

  return OpsProfile.of(user, demo: AppConfig.instance.demoProfile).sellsTickets;
}
