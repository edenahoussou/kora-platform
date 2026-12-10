import 'package:equatable/equatable.dart';

/// Nature de l'opération conclue au guichet.
enum GuichetSaleKind {
  /// Place tenue sans encaissement : le billet reste à payer.
  reserved,

  /// Encaissement immédiat : le billet est payé.
  sold,
}

/// Ce que le serveur renvoie quand la vente (ou la réservation) aboutit.
///
/// Le terminal n'invente rien : la **référence**, le montant et l'état
/// payé/à payer viennent du serveur. En démo, ils sont fabriqués de façon
/// cohérente, le temps que le backend publie les routes guichet.
class GuichetSaleOutcome extends Equatable {
  const GuichetSaleOutcome({
    required this.reference,
    required this.kind,
    required this.totalAmount,
    required this.currency,
    required this.seatCodes,
    required this.lineLabel,
    required this.departsAt,
    required this.issuedAt,
    this.holdUntil,
  });

  /// Référence courte à communiquer au voyageur (« KG-7F3A2B »).
  final String reference;

  final GuichetSaleKind kind;

  final int totalAmount;
  final String currency;

  /// Les sièges couverts par l'opération (« 5A », « 5B »).
  final List<String> seatCodes;

  final String lineLabel;
  final DateTime departsAt;
  final DateTime issuedAt;

  /// Pour une réservation : échéance au-delà de laquelle la tenue tombe.
  /// `null` pour une vente encaissée.
  final DateTime? holdUntil;

  bool get isReserved => kind == GuichetSaleKind.reserved;

  @override
  List<Object?> get props => <Object?>[
        reference,
        kind,
        totalAmount,
        currency,
        seatCodes,
        lineLabel,
        departsAt,
        issuedAt,
        holdUntil,
      ];
}
