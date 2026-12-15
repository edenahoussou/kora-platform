import 'package:equatable/equatable.dart';

/// Couche DOMAIN — la trésorerie du convoyeur (`GET ops/conductor-cash`).
///
/// Le convoyeur n'ouvre pas de caisse : chaque vente en espèces devient
/// une somme due à son agence, soldée par des remises que l'agence déclare
/// et que **les deux** confirment. Le Mobile Money déclaré est rapproché
/// par l'agence.
class ConductorCash extends Equatable {
  const ConductorCash({
    required this.currency,
    required this.collected,
    required this.remittedConfirmed,
    required this.declaredPending,
    required this.dueToAgency,
    required this.momoDeclared,
    required this.salesCount,
    this.agencyName,
    this.departures = const <ConductorCashDeparture>[],
    this.remittances = const <ConductorRemittance>[],
  });

  const ConductorCash.empty()
    : currency = 'XOF',
      collected = 0,
      remittedConfirmed = 0,
      declaredPending = 0,
      dueToAgency = 0,
      momoDeclared = 0,
      salesCount = 0,
      agencyName = null,
      departures = const <ConductorCashDeparture>[],
      remittances = const <ConductorRemittance>[];

  final String currency;

  /// Espèces encaissées, toutes ventes confondues.
  final int collected;
  final int remittedConfirmed;

  /// Remises déclarées par l'agence, pas encore confirmées des deux côtés.
  final int declaredPending;

  /// Ce que le convoyeur doit encore à l'agence.
  final int dueToAgency;
  final int momoDeclared;
  final int salesCount;
  final String? agencyName;
  final List<ConductorCashDeparture> departures;
  final List<ConductorRemittance> remittances;

  /// Les remises qui attendent la confirmation du convoyeur.
  List<ConductorRemittance> get awaitingMe =>
      remittances.where((ConductorRemittance r) => r.awaitsConductor).toList();

  @override
  List<Object?> get props => <Object?>[
    currency,
    collected,
    remittedConfirmed,
    declaredPending,
    dueToAgency,
    momoDeclared,
    salesCount,
    agencyName,
    departures,
    remittances,
  ];
}

/// Les espèces d'un départ.
class ConductorCashDeparture extends Equatable {
  const ConductorCashDeparture({
    required this.lineCode,
    required this.salesCount,
    required this.collected,
    required this.outstanding,
    this.departsOn,
    this.departureTime,
  });

  final String lineCode;
  final DateTime? departsOn;

  /// `HH:mm`.
  final String? departureTime;
  final int salesCount;
  final int collected;
  final int outstanding;

  @override
  List<Object?> get props => <Object?>[
    lineCode,
    departsOn,
    departureTime,
    salesCount,
    collected,
    outstanding,
  ];
}

/// Une remise d'espèces à l'agence.
class ConductorRemittance extends Equatable {
  const ConductorRemittance({
    required this.uuid,
    required this.amount,
    required this.status,
    required this.statusLabel,
    this.reference,
    this.declaredAt,
    this.declaredBy,
    this.awaiting = const <String>[],
    this.rejectionReason,
  });

  final String uuid;
  final int amount;

  /// `declared`, `confirmed`, `rejected`…
  final String status;
  final String statusLabel;
  final String? reference;
  final DateTime? declaredAt;
  final String? declaredBy;

  /// Qui doit encore confirmer : `conductor`, `receiver`.
  final List<String> awaiting;
  final String? rejectionReason;

  bool get awaitsConductor =>
      status == 'declared' && awaiting.contains('conductor');

  @override
  List<Object?> get props => <Object?>[
    uuid,
    amount,
    status,
    statusLabel,
    reference,
    declaredAt,
    declaredBy,
    awaiting,
    rejectionReason,
  ];
}
