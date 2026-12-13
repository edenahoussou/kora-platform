import 'package:equatable/equatable.dart';

/// Couche DOMAIN — vente guichet : la réservation que le serveur vient de
/// créer (places retenues, voyageurs enregistrés), avant ou sans
/// encaissement.
///
/// Le montant est **celui du serveur** : il peut différer du prix affiché
/// dans la liste des départs (remise de groupe, promotion), et c'est lui
/// qu'on encaisse.
class GuichetBooking extends Equatable {
  const GuichetBooking({
    required this.reservationUuid,
    required this.reference,
    required this.totalAmount,
    required this.currency,
    required this.seatCodes,
    this.expiresAt,
  });

  final String reservationUuid;

  /// Référence courte à communiquer au voyageur.
  final String reference;

  final int totalAmount;
  final String currency;
  final List<String> seatCodes;

  /// Fin de la tenue des places : passé ce moment, sans paiement, le
  /// serveur les remet en vente.
  final DateTime? expiresAt;

  @override
  List<Object?> get props => <Object?>[
    reservationUuid,
    reference,
    totalAmount,
    currency,
    seatCodes,
    expiresAt,
  ];
}

/// Un réseau Mobile Money proposé par un prestataire (`mtn_momo`,
/// `moov_flooz`…).
class GuichetNetwork extends Equatable {
  const GuichetNetwork({required this.code, required this.label});

  final String code;
  final String label;

  @override
  List<Object?> get props => <Object?>[code, label];
}

/// Un moyen d'encaissement proposé par le serveur (`GET payments/methods`).
///
/// Le guichet convoyeur passe aujourd'hui par l'API de l'app passager :
/// seuls les prestataires Mobile Money à **validation sur le téléphone du
/// payeur** sont proposés. Les espèces n'existent pas encore côté API.
class GuichetPaymentOption extends Equatable {
  const GuichetPaymentOption({
    required this.method,
    required this.provider,
    required this.label,
    this.networks = const <GuichetNetwork>[],
    this.needsPhone = true,
    this.needsNetwork = true,
    this.pollingIntervalSeconds,
  });

  /// `mobile_money`.
  final String method;

  /// `mtn_momo`, `fedapay`.
  final String provider;

  final String label;
  final List<GuichetNetwork> networks;
  final bool needsPhone;
  final bool needsNetwork;
  final int? pollingIntervalSeconds;

  @override
  List<Object?> get props => <Object?>[
    method,
    provider,
    label,
    networks,
    needsPhone,
    needsNetwork,
    pollingIntervalSeconds,
  ];
}

enum GuichetPaymentStatus { pending, confirmed, failed }

/// Où en est un paiement, selon le serveur.
///
/// Tout ce qui n'est pas explicitement confirmé ou refusé reste une
/// attente : le guichet n'annonce jamais un billet payé que le serveur
/// n'a pas confirmé.
class GuichetPayment extends Equatable {
  const GuichetPayment({
    required this.uuid,
    required this.status,
    this.message,
    this.pollingIntervalSeconds,
  });

  final String uuid;
  final GuichetPaymentStatus status;
  final String? message;
  final int? pollingIntervalSeconds;

  bool get isConfirmed => status == GuichetPaymentStatus.confirmed;
  bool get isPending => status == GuichetPaymentStatus.pending;
  bool get isFailed => status == GuichetPaymentStatus.failed;

  @override
  List<Object?> get props => <Object?>[
    uuid,
    status,
    message,
    pollingIntervalSeconds,
  ];
}
