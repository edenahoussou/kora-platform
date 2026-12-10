import '../../../app/config/app_config.dart';
import '../../auth/domain/entities/auth_user.dart';

/// Qui a le droit de vendre à bord.
///
/// Le droit vient du serveur (`onboard-sales.create`) : c'est lui qui
/// sait quel convoyeur peut encaisser. La seule dérogation est la
/// recette — `--dart-define=VENTE_BORD_DEMO=true` — parce que le backend
/// ne publie encore ni la permission ni les routes. Elle est refusée en
/// production (voir [AppConfig.venteBordDemo]).
bool peutVendreABord(AuthUser? user) {
  if (AppConfig.instance.venteBordDemo) return true;

  return user?.canSellOnboard ?? false;
}
