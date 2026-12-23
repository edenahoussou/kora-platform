import 'package:equatable/equatable.dart';

import 'parcel_scan_status.dart';

/// Issue d'un scan de colis enregistré par `ParcelRepository.recordScan`
/// (MEZ-234).
enum ParcelScanOutcomeKind {
  /// Accepté par le serveur en ligne — [ParcelScanOutcome.status] porte le
  /// statut colis renvoyé (`loaded`/`in_transit`/`arrived`/`return_arrived`).
  accepted,

  /// Enregistré sur le terminal faute de réseau : « à synchroniser ». Jamais
  /// « chargé » tant que le serveur n'a pas confirmé.
  pendingSync,

  /// Refus métier du serveur (`error.code`) — l'action est contre-indiquée
  /// (mauvais arrêt, déjà chargé, bus pas encore parti…).
  conflict,

  /// Référence inconnue ou donnée invalide : à montrer au convoyeur, jamais
  /// rejouée.
  rejected,

  /// Un scan conclusif existe déjà pour ce colis et ce sens (double appui ou
  /// double scan) : aucune nouvelle opération n'est envoyée.
  duplicate,
}

/// Résultat prêt à afficher d'un scan de colis — issu de l'enregistrement
/// local puis, si le réseau répond, de la réponse serveur.
class ParcelScanOutcome extends Equatable {
  const ParcelScanOutcome({
    required this.kind,
    required this.reference,
    required this.message,
    this.status,
    this.reasonCode,
  });

  final ParcelScanOutcomeKind kind;
  final String reference;

  /// Message prêt à afficher (confirmation ou consigne de refus).
  final String message;

  /// Statut colis serveur quand [kind] vaut `accepted`.
  final ParcelScanStatus? status;

  /// `error.code`/`reasonCode` quand [kind] vaut `conflict`/`rejected`.
  final String? reasonCode;

  bool get isSuccess => kind == ParcelScanOutcomeKind.accepted;

  @override
  List<Object?> get props => <Object?>[
    kind,
    reference,
    message,
    status,
    reasonCode,
  ];
}
