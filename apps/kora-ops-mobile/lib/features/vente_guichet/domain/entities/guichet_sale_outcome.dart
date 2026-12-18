import 'package:equatable/equatable.dart';

/// Un billet émis par le serveur, un par voyageur — ce que le voyageur
/// présente à l'embarquement (QR signé, ou code court à défaut).
class GuichetTicket extends Equatable {
  const GuichetTicket({
    required this.uuid,
    required this.shortCode,
    required this.qrCode,
    required this.passengerName,
    required this.seatCode,
  });

  final String uuid;

  /// Code court lisible (« K7F3A2 »), à saisir si le QR ne passe pas.
  final String shortCode;

  /// Charge utile signée du QR, telle que le serveur l'a émise. Vide tant
  /// que le serveur ne l'a pas encore produite.
  final String qrCode;

  final String passengerName;
  final String seatCode;

  @override
  List<Object?> get props => <Object?>[
    uuid,
    shortCode,
    qrCode,
    passengerName,
    seatCode,
  ];
}

/// Ce que le serveur confirme quand la vente aboutit (paiement confirmé).
///
/// Le terminal n'invente rien : la **référence**, le montant et les
/// billets viennent du serveur. En démo, ils sont fabriqués de façon
/// cohérente, le temps que le backend publie les routes guichet.
class GuichetSaleOutcome extends Equatable {
  const GuichetSaleOutcome({
    required this.reservationUuid,
    required this.reference,
    required this.totalAmount,
    required this.currency,
    required this.seatCodes,
    required this.lineLabel,
    required this.departsAt,
    required this.issuedAt,
    this.tickets = const <GuichetTicket>[],
    this.returnLineLabel,
    this.returnDepartsAt,
    this.returnSeatCodes = const <String>[],
  });

  final String reservationUuid;

  /// Référence courte de la réservation (« A1B2C3D4 »).
  final String reference;

  final int totalAmount;
  final String currency;

  /// Les sièges couverts par la vente (« 5A », « 5B »).
  final List<String> seatCodes;

  final String lineLabel;
  final DateTime departsAt;
  final DateTime issuedAt;

  /// Les billets émis ; vide tant que le serveur ne les a pas produits
  /// (l'émission suit le paiement de quelques secondes).
  final List<GuichetTicket> tickets;

  /// Le retour d'un aller-retour ; `null` sur un aller simple.
  final String? returnLineLabel;
  final DateTime? returnDepartsAt;
  final List<String> returnSeatCodes;

  bool get isRoundTrip => returnDepartsAt != null;

  GuichetSaleOutcome withTickets(List<GuichetTicket> value) =>
      GuichetSaleOutcome(
        reservationUuid: reservationUuid,
        reference: reference,
        totalAmount: totalAmount,
        currency: currency,
        seatCodes: seatCodes,
        lineLabel: lineLabel,
        departsAt: departsAt,
        issuedAt: issuedAt,
        tickets: value,
        returnLineLabel: returnLineLabel,
        returnDepartsAt: returnDepartsAt,
        returnSeatCodes: returnSeatCodes,
      );

  @override
  List<Object?> get props => <Object?>[
    reservationUuid,
    reference,
    totalAmount,
    currency,
    seatCodes,
    lineLabel,
    departsAt,
    issuedAt,
    tickets,
    returnLineLabel,
    returnDepartsAt,
    returnSeatCodes,
  ];
}
