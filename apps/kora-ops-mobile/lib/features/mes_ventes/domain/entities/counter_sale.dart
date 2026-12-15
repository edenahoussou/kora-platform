import 'package:equatable/equatable.dart';

/// Où en est une vente guichet — les onglets de « Mes ventes ».
enum CounterSaleStatus {
  /// Places retenues, pas encore payées (ou paiement Mobile Money en
  /// attente sur le téléphone du payeur).
  awaitingPayment('awaiting_payment'),

  /// Payée : les billets sont émis (ou en cours d'émission).
  paid('paid'),

  /// Le voyageur est monté à bord.
  boarded('boarded'),

  /// Annulée.
  cancelled('cancelled'),

  /// Places relâchées sans paiement.
  expired('expired');

  const CounterSaleStatus(this.code);

  final String code;

  static CounterSaleStatus fromCode(String? code) => values.firstWhere(
    (CounterSaleStatus s) => s.code == code,
    orElse: () => awaitingPayment,
  );

  /// Statut d'une réservation tel que le serveur l'écrit
  /// (`ReservationStatus`), ramené à ce que le convoyeur doit savoir.
  static CounterSaleStatus? fromReservation(String? status) => switch (status) {
    'held' || 'assistance_pending' || 'confirmed' => awaitingPayment,
    'paid' || 'ticketed' => paid,
    'boarded' => boarded,
    'cancelled' => cancelled,
    'expired' || 'unavailable' => expired,
    _ => null,
  };

  /// L'argent est encaissé.
  bool get isCollected => this == paid || this == boarded;

  /// Plus rien ne changera.
  bool get isFinal => this != awaitingPayment;
}

/// Comment le voyageur a payé.
enum CounterSalePayment {
  /// Espèces, au comptoir.
  cash('cash'),

  /// Mobile Money reçu sur un compte de l'agence, au comptoir.
  counterMobileMoney('counter_mobile_money'),

  /// Mobile Money validé par le payeur sur son téléphone (passerelle).
  mobileMoney('mobile_money');

  const CounterSalePayment(this.code);

  final String code;

  static CounterSalePayment? fromCode(String? code) {
    for (final CounterSalePayment value in values) {
      if (value.code == code) return value;
    }

    return null;
  }

  String get label => switch (this) {
    cash => 'Espèces',
    counterMobileMoney => 'Mobile Money agence',
    mobileMoney => 'Mobile Money',
  };
}

/// Une vente faite au guichet par le convoyeur : ce qu'il a vendu, à qui,
/// pour combien, et où elle en est.
class CounterSale extends Equatable {
  const CounterSale({
    required this.reservationUuid,
    required this.reference,
    required this.status,
    required this.totalAmount,
    required this.currency,
    required this.lineLabel,
    required this.departsAt,
    required this.soldAt,
    this.seatCodes = const <String>[],
    this.travellerNames = const <String>[],
    this.payment,
    this.paymentDetail,
    this.paidAt,
    this.returnLineLabel,
    this.returnDepartsAt,
    this.returnSeatCodes = const <String>[],
  });

  factory CounterSale.fromJson(Map<String, dynamic> json) => CounterSale(
    reservationUuid: json['reservation_uuid'] as String,
    reference: json['reference'] as String? ?? '',
    status: CounterSaleStatus.fromCode(json['status'] as String?),
    totalAmount: (json['total_amount'] as num?)?.toInt() ?? 0,
    currency: json['currency'] as String? ?? 'XOF',
    lineLabel: json['line_label'] as String? ?? '',
    departsAt: DateTime.parse(json['departs_at'] as String),
    soldAt: DateTime.parse(json['sold_at'] as String),
    seatCodes: _strings(json['seat_codes']),
    travellerNames: _strings(json['traveller_names']),
    payment: CounterSalePayment.fromCode(json['payment'] as String?),
    paymentDetail: json['payment_detail'] as String?,
    paidAt: _date(json['paid_at']),
    returnLineLabel: json['return_line_label'] as String?,
    returnDepartsAt: _date(json['return_departs_at']),
    returnSeatCodes: _strings(json['return_seat_codes']),
  );

  final String reservationUuid;

  /// Référence courte de la réservation, à donner au voyageur.
  final String reference;
  final CounterSaleStatus status;
  final int totalAmount;
  final String currency;

  /// « Cotonou → Malanville ».
  final String lineLabel;
  final DateTime departsAt;
  final List<String> seatCodes;
  final List<String> travellerNames;

  /// Le moment où les places ont été réservées.
  final DateTime soldAt;
  final CounterSalePayment? payment;

  /// Le compte de l'agence ou le réseau (« MTN MoMo agence »).
  final String? paymentDetail;
  final DateTime? paidAt;

  /// Le retour d'un aller-retour ; `null` sur un aller simple.
  final String? returnLineLabel;
  final DateTime? returnDepartsAt;
  final List<String> returnSeatCodes;

  bool get isRoundTrip => returnDepartsAt != null;

  int get travellerCount => travellerNames.isNotEmpty
      ? travellerNames.length
      : (seatCodes.isEmpty ? 1 : seatCodes.length);

  CounterSale copyWith({
    CounterSaleStatus? status,
    CounterSalePayment? payment,
    String? paymentDetail,
    DateTime? paidAt,
  }) => CounterSale(
    reservationUuid: reservationUuid,
    reference: reference,
    status: status ?? this.status,
    totalAmount: totalAmount,
    currency: currency,
    lineLabel: lineLabel,
    departsAt: departsAt,
    soldAt: soldAt,
    seatCodes: seatCodes,
    travellerNames: travellerNames,
    payment: payment ?? this.payment,
    paymentDetail: paymentDetail ?? this.paymentDetail,
    paidAt: paidAt ?? this.paidAt,
    returnLineLabel: returnLineLabel,
    returnDepartsAt: returnDepartsAt,
    returnSeatCodes: returnSeatCodes,
  );

  Map<String, dynamic> toJson() => <String, dynamic>{
    'reservation_uuid': reservationUuid,
    'reference': reference,
    'status': status.code,
    'total_amount': totalAmount,
    'currency': currency,
    'line_label': lineLabel,
    'departs_at': departsAt.toIso8601String(),
    'sold_at': soldAt.toIso8601String(),
    'seat_codes': seatCodes,
    'traveller_names': travellerNames,
    if (payment != null) 'payment': payment!.code,
    if (paymentDetail != null) 'payment_detail': paymentDetail,
    if (paidAt != null) 'paid_at': paidAt!.toIso8601String(),
    if (returnLineLabel != null) 'return_line_label': returnLineLabel,
    if (returnDepartsAt != null)
      'return_departs_at': returnDepartsAt!.toIso8601String(),
    'return_seat_codes': returnSeatCodes,
  };

  static List<String> _strings(Object? value) => value is List
      ? value.map((Object? e) => e.toString()).toList()
      : const <String>[];

  static DateTime? _date(Object? value) =>
      value is String ? DateTime.tryParse(value) : null;

  @override
  List<Object?> get props => <Object?>[
    reservationUuid,
    reference,
    status,
    totalAmount,
    currency,
    lineLabel,
    departsAt,
    seatCodes,
    travellerNames,
    soldAt,
    payment,
    paymentDetail,
    paidAt,
    returnLineLabel,
    returnDepartsAt,
    returnSeatCodes,
  ];
}

/// Le bilan d'une journée de vente.
class CounterSalesSummary extends Equatable {
  const CounterSalesSummary({
    this.count = 0,
    this.collected = 0,
    this.awaiting = 0,
    this.currency = 'XOF',
  });

  factory CounterSalesSummary.of(Iterable<CounterSale> sales) {
    int count = 0;
    int collected = 0;
    int awaiting = 0;
    String currency = 'XOF';
    for (final CounterSale sale in sales) {
      currency = sale.currency;
      if (sale.status.isCollected) {
        count++;
        collected += sale.totalAmount;
      } else if (sale.status == CounterSaleStatus.awaitingPayment) {
        awaiting++;
      }
    }

    return CounterSalesSummary(
      count: count,
      collected: collected,
      awaiting: awaiting,
      currency: currency,
    );
  }

  /// Ventes payées.
  final int count;

  /// Montant encaissé.
  final int collected;

  /// Ventes en attente de paiement.
  final int awaiting;
  final String currency;

  @override
  List<Object?> get props => <Object?>[count, collected, awaiting, currency];
}
