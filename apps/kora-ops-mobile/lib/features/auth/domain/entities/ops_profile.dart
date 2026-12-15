import 'auth_user.dart';

/// Le métier de la personne connectée, tel que l'app le présente.
///
/// Un seul endroit décide de l'accueil, des onglets et des accès : les
/// écrans lisent ce profil plutôt que de tester chacun un rôle ou une
/// permission.
enum OpsProfileKind {
  /// Agent d'agence au comptoir : vend des billets et tient la caisse.
  agencyAgent,

  /// Chef d'agence : comme l'agent, avec la supervision de l'agence.
  agencyManager,

  /// Convoyeur : embarque, suit et fait avancer son départ.
  conductor,

  /// Chauffeur : progression du départ et carnet de bord.
  driver,

  /// Tout autre compte terrain (mécanicien…) : accueil d'exploitation.
  other,
}

/// Profil métier d'un [AuthUser].
///
/// Calculé d'après les **permissions** renvoyées par le serveur, pas
/// d'après le nom du rôle : si le backend change ce qu'un rôle peut faire,
/// l'app suit sans mise à jour. Le rôle ne sert qu'en dernier recours,
/// pour un ancien cache sans permissions.
class OpsProfile {
  const OpsProfile._(this.kind);

  /// [demo] : profil imposé en recette (`AppConfig.demoProfile`) — `agent`,
  /// `manager`, `conductor` ou `driver`. Une valeur inconnue est ignorée.
  factory OpsProfile.of(AuthUser? user, {String? demo}) {
    final OpsProfileKind? forced = _demoKinds[demo];
    if (forced != null) return OpsProfile._(forced);
    if (user == null) return const OpsProfile._(OpsProfileKind.other);

    // Vente au comptoir + caisse : le métier d'agence. La supervision de
    // la caisse de l'agence distingue le chef de l'agent.
    if (user.can('counter-sales.create') && user.can('cash.open')) {
      return OpsProfile._(
        user.canAny(const <String>['cash.view-agency', 'cash.approve-variance'])
            ? OpsProfileKind.agencyManager
            : OpsProfileKind.agencyAgent,
      );
    }
    if (user.can('boarding.scan') || user.isConductor) {
      return const OpsProfile._(OpsProfileKind.conductor);
    }
    if (user.hasRole('agency_manager')) {
      return const OpsProfile._(OpsProfileKind.agencyManager);
    }
    if (user.hasRole('agency_agent')) {
      return const OpsProfile._(OpsProfileKind.agencyAgent);
    }
    if (user.isDriver) return const OpsProfile._(OpsProfileKind.driver);

    return const OpsProfile._(OpsProfileKind.other);
  }

  static const Map<String?, OpsProfileKind> _demoKinds =
      <String?, OpsProfileKind>{
        'agent': OpsProfileKind.agencyAgent,
        'manager': OpsProfileKind.agencyManager,
        'conductor': OpsProfileKind.conductor,
        'driver': OpsProfileKind.driver,
      };

  final OpsProfileKind kind;

  /// Agent ou chef d'agence : accueil du comptoir.
  bool get isAgency =>
      kind == OpsProfileKind.agencyAgent ||
      kind == OpsProfileKind.agencyManager;

  bool get isConductor => kind == OpsProfileKind.conductor;

  /// Voit la vente de billets « comme au guichet ».
  ///
  /// L'agence vend au comptoir. Le convoyeur garde provisoirement la même
  /// vente, livrée avant que le backend ne tranche entre vente guichet et
  /// vente convoyeur à paiement déclaré (branche `feat/onboard-sale-payment`).
  bool get sellsTickets => isAgency || isConductor;

  /// Libellé court du métier, pour l'en-tête et le profil.
  String get label => switch (kind) {
    OpsProfileKind.agencyAgent => 'Agent d’agence',
    OpsProfileKind.agencyManager => 'Chef d’agence',
    OpsProfileKind.conductor => 'Convoyeur',
    OpsProfileKind.driver => 'Chauffeur',
    OpsProfileKind.other => 'Équipe KORA',
  };

  @override
  bool operator ==(Object other) => other is OpsProfile && other.kind == kind;

  @override
  int get hashCode => kind.hashCode;

  @override
  String toString() => 'OpsProfile($kind)';
}
