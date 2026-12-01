import 'package:equatable/equatable.dart';

import 'colis_quote.dart';

/// Couche DOMAIN : le colis tel que le serveur le tient.
///
/// L'app n'invente ni son état, ni sa référence, ni son prix : elle les
/// lit. Un dossier pré-enregistré n'a d'ailleurs **pas encore de
/// référence** — elle naît au paiement, et c'est le serveur qui la
/// donne.
class ColisParcel extends Equatable {
  const ColisParcel({
    required this.uuid,
    required this.status,
    required this.weightGrams,
    required this.declaredGrams,
    required this.inspectionState,
    this.reference,
    this.trackingUrl,
    this.quote,
    this.expiresAt,
  });

  final String uuid;

  /// `KC-20261130-00042`, ou `null` tant que rien n'est payé.
  final String? reference;

  final String? trackingUrl;

  /// `registered`, `weighed`, `ready`, `assigned`, `arrived`,
  /// `available`, `withdrawn`… tel que le serveur le nomme. L'app ne
  /// traduit cet état qu'à l'affichage.
  final String status;

  /// Le poids retenu, et celui qui avait été déclaré : tant que le
  /// guichet n'a pas pesé, les deux sont égaux.
  final int weightGrams;
  final int declaredGrams;

  /// `pending_inspection`, `accepted` ou `refused`.
  final String inspectionState;

  /// Le montant dû, dès que le serveur l'a arrêté.
  final ColisQuote? quote;

  /// La date au-delà de laquelle le pré-enregistrement tombe.
  final DateTime? expiresAt;

  bool get isWeighed => weightGrams != declaredGrams;

  @override
  List<Object?> get props => [
    uuid,
    reference,
    trackingUrl,
    status,
    weightGrams,
    declaredGrams,
    inspectionState,
    quote,
    expiresAt,
  ];
}
