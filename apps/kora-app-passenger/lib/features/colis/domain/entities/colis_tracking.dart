import 'package:equatable/equatable.dart';

/// Couche DOMAIN : un jalon public du suivi.
///
/// Le serveur ne publie que les jalons qu'il juge publics, et jamais
/// l'auteur du geste : un suivi se partage, et ce qu'on y lit se lit
/// par n'importe qui.
class ColisTrackingEvent extends Equatable {
  const ColisTrackingEvent({
    required this.kind,
    required this.observedAt,
    this.city,
  });

  /// `registered`, `assigned`, `in_transit`, `available`, `withdrawn`…
  /// tel que le serveur le nomme.
  final String kind;

  final DateTime observedAt;

  /// Où le jalon a été observé, quand le hub est connu.
  final String? city;

  @override
  List<Object?> get props => [kind, observedAt, city];
}

/// Couche DOMAIN : le suivi public d'un colis, par sa référence.
///
/// **Volontairement pauvre.** Ni nom, ni téléphone, ni contenu, ni code
/// de retrait : la route est publique, et le destinataire partage
/// souvent son lien. Tout ce qui identifierait quelqu'un en est absent
/// côté serveur — l'app n'a donc rien à masquer, elle affiche tout ce
/// qu'elle reçoit.
class ColisTracking extends Equatable {
  const ColisTracking({
    required this.reference,
    required this.status,
    required this.timeline,
    this.origin,
    this.destination,
    this.weightGrams,
    this.withdrawBy,
    this.eta,
    this.lastEventAt,
  });

  /// `KC-AAAAMMJJ-NNNNN`.
  final String reference;

  /// L'état public. `incident` signale un incident bloquant non résolu,
  /// sans en dire plus — le détail ne regarde pas le lecteur d'un lien
  /// partagé.
  final String status;

  final String? origin;
  final String? destination;
  final int? weightGrams;

  /// La date limite de retrait, passée laquelle le colis repart.
  final DateTime? withdrawBy;

  /// L'arrivée estimée, telle que le départ affecté la donne.
  final DateTime? eta;

  final DateTime? lastEventAt;

  /// Les jalons, du plus ancien au plus récent.
  final List<ColisTrackingEvent> timeline;

  /// Un incident bloquant retient le colis.
  bool get hasIncident => status == 'incident';

  @override
  List<Object?> get props => [
    reference,
    status,
    origin,
    destination,
    weightGrams,
    withdrawBy,
    eta,
    lastEventAt,
    timeline,
  ];
}
