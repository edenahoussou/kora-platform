import 'package:equatable/equatable.dart';

import 'parcel_scan_direction.dart';
import 'parcel_scan_status.dart';

/// État de synchronisation d'un scan de colis dans la file locale
/// (`parcel_scan_operations`, MEZ-234).
enum ParcelScanSyncStatus {
  /// Enregistré sur le terminal, pas encore confirmé par le serveur.
  pending,

  /// Accepté par le serveur (en ligne ou au retour du réseau).
  synced,

  /// Refus métier du serveur (`result.reasonCode`) — conservé pour trace et
  /// consigne, jamais rejoué en boucle.
  conflict,

  /// Donnée invalide ou référence inconnue au moment de l'envoi — montré au
  /// convoyeur, jamais rejoué.
  rejected;

  bool get isPending => this == ParcelScanSyncStatus.pending;

  static ParcelScanSyncStatus fromValue(String? value) =>
      ParcelScanSyncStatus.values.firstWhere(
        (ParcelScanSyncStatus s) => s.name == value,
        orElse: () => ParcelScanSyncStatus.pending,
      );
}

/// Un scan de colis mis en file locale (anti-double-scan + file hors ligne),
/// clé d'idempotence [operationUuid]. [observedAt] est figé à la création et
/// renvoyé à l'identique à chaque tentative (en ligne comme en lot), en UTC
/// — voir `ParcelRepository`.
class PendingParcelScan extends Equatable {
  const PendingParcelScan({
    required this.operationUuid,
    required this.departureUuid,
    required this.reference,
    required this.stopUuid,
    required this.direction,
    required this.observedAt,
    required this.syncStatus,
    this.resultStatus,
    this.reasonCode,
    this.message,
  });

  /// Généré côté mobile, une seule fois, enregistré **avant** l'envoi —
  /// clé d'idempotence (`operation_uuid` côté serveur), y compris entre
  /// deux tentatives après une coupure réseau.
  final String operationUuid;
  final String departureUuid;
  final String reference;
  final String stopUuid;
  final ParcelScanDirection direction;
  final DateTime observedAt;
  final ParcelScanSyncStatus syncStatus;

  /// Statut colis renvoyé par le serveur une fois le scan accepté
  /// (`loaded`/`in_transit`/`arrived`/`return_arrived`) — `null` tant que
  /// non confirmé.
  final ParcelScanStatus? resultStatus;

  /// Code de refus métier (`result.reasonCode`) quand [syncStatus] vaut
  /// `conflict`/`rejected`.
  final String? reasonCode;

  /// Message à afficher au convoyeur (consigne du refus ou confirmation).
  final String? message;

  PendingParcelScan copyWith({
    ParcelScanSyncStatus? syncStatus,
    ParcelScanStatus? resultStatus,
    String? reasonCode,
    String? message,
  }) => PendingParcelScan(
    operationUuid: operationUuid,
    departureUuid: departureUuid,
    reference: reference,
    stopUuid: stopUuid,
    direction: direction,
    observedAt: observedAt,
    syncStatus: syncStatus ?? this.syncStatus,
    resultStatus: resultStatus ?? this.resultStatus,
    reasonCode: reasonCode ?? this.reasonCode,
    message: message ?? this.message,
  );

  @override
  List<Object?> get props => <Object?>[
    operationUuid,
    departureUuid,
    reference,
    stopUuid,
    direction,
    observedAt,
    syncStatus,
    resultStatus,
    reasonCode,
    message,
  ];
}
