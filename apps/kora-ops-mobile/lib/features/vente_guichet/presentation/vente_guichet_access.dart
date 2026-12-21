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

  // `GUICHET_CAISSE=false` coupe **tout** le module guichet d'un build (pas
  // seulement l'encaissement) : sans lui, pas de carte compositeur à
  // l'accueil, donc aucune navigation vers un parcours dont la caisse serait
  // désactivée. Sert aux livraisons qui n'embarquent pas la vente guichet.
  if (!AppConfig.instance.guichetCaisse) return false;

  return OpsProfile.of(user, demo: AppConfig.instance.demoProfile).sellsTickets;
}
