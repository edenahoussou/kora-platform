import '../../../app/config/app_config.dart';
import '../../auth/domain/entities/auth_user.dart';

/// Qui voit la vente guichet sur l'accueil.
///
/// Le convoyeur vend comme un agent au comptoir, via l'API de l'app
/// passager ; c'est le serveur qui accepte ou refuse chaque opération. En
/// recette, `--dart-define=VENTE_GUICHET_DEMO=true` ouvre le parcours sur
/// des données simulées (refusé en production).
bool peutVendreAuGuichet(AuthUser? user) {
  if (AppConfig.instance.venteGuichetDemo) return true;

  return user?.isConductor ?? false;
}
