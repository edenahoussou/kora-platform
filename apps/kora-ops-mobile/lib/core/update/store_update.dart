import 'installed_version.dart';
import 'release_catalog.dart';
import 'update_gateway.dart';

/// Le contrôle de mise à jour **par les boutiques**, pour l'app convoyeur.
///
/// Distinct de la mise à jour hors store (APK sideloadé sur les P501,
/// AppUpdateGate / MEZ-150) : ici on s'en remet à Google Play sur un
/// build Play Store, et à la fiche App Store sur iOS. Aucun appel à KORA,
/// aucun réglage serveur à ce stade.
///
/// Sur Android (Play), le seul arbitrage qui reste est **imposer ou
/// proposer**, et il se lit dans la priorité choisie au moment de publier
/// dans la Play Console. C'est le bon endroit : on y sait si la version
/// corrige un détail ou une panne.
class StoreUpdate {
  const StoreUpdate(
    this._gateway,
    this._catalog,
    this._installed, {
    this.immediateFrom = 4,
  });

  final UpdateGateway _gateway;
  final ReleaseCatalog _catalog;
  final InstalledVersion _installed;

  /// Seuil à partir duquel la mise à jour s'impose, sur l'échelle 0–5 de
  /// la Play Console. Quatre et cinq sont réservés, par convention Google,
  /// aux versions qu'il faut vraiment installer.
  final int immediateFrom;

  /// Demande à Play s'il y a quelque chose à installer, et le lance.
  ///
  /// Silencieux de bout en bout : pas de mise à jour en attente, pas de
  /// Play, pas d'Android — rien ne se passe et rien ne s'affiche. Le
  /// contrôle de version est un confort, jamais un obstacle entre l'agent
  /// et son travail.
  Future<void> run() async {
    final update = await _gateway.pending();
    if (update == null) return;

    try {
      if (update.priority >= immediateFrom && update.immediateAllowed) {
        await _gateway.startImmediate();
        return;
      }

      if (update.flexibleAllowed) await _gateway.startFlexible();
    } on Exception {
      // Mise à jour refusée ou interrompue par l'agent : c'est son droit,
      // et Play le redemandera au prochain lancement.
    }
  }

  /// La version publiée qui dépasse celle installée, ou `null`.
  ///
  /// Là où la boutique ne sait pas se charger de la mise à jour — iOS —,
  /// c'est à l'app de comparer et de proposer. Le catalogue rend `null`
  /// partout ailleurs, pour ne pas doubler ce que Play fait déjà.
  ///
  /// Se tait dans tous les cas douteux : version installée illisible,
  /// boutique injoignable, fiche introuvable. Un contrôle de version ne
  /// doit jamais s'interposer entre l'agent et son travail.
  Future<StoreRelease?> storeUpdate() async {
    final installed = await _installed.current();
    if (installed == null) return null;

    final release = await _catalog.latest(installed);
    if (release == null) return null;

    return release.version.isNewerThan(installed) ? release : null;
  }
}
