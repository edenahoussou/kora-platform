import 'package:equatable/equatable.dart';

/// Le prix du segment, figé par le serveur.
///
/// Le terminal ne calcule jamais un tarif : il affiche celui-ci. Un prix
/// calculé à bord et un prix calculé au guichet qui divergeraient d'un
/// franc rendraient la recette impossible à rapprocher.
class OnboardFare extends Equatable {
  const OnboardFare({
    required this.quoteUuid,
    required this.amount,
    required this.currency,
    this.expiresAt,
    this.totalAmount,
  });

  final String quoteUuid;

  /// Prix d'une place, dans la plus petite unité de [currency] telle que
  /// le serveur la renvoie (XOF n'a pas de centimes).
  final int amount;

  /// Total du devis pour toutes les places, tel que le serveur l'a figé
  /// (remises de groupe comprises). Absent, on retombe sur le prix
  /// unitaire multiplié par le nombre de places.
  final int? totalAmount;

  /// Ce qu'il faut encaisser pour [seats] places.
  int totalFor(int seats) => totalAmount ?? amount * seats;

  final String currency;

  /// Échéance du devis. Passée, il faut en redemander un : le serveur
  /// refusera de retenir un siège sur un devis périmé.
  final DateTime? expiresAt;

  bool get isExpired {
    final DateTime? deadline = expiresAt;

    return deadline != null && DateTime.now().isAfter(deadline);
  }

  @override
  List<Object?> get props => <Object?>[
    quoteUuid,
    amount,
    currency,
    expiresAt,
    totalAmount,
  ];
}

/// Le siège retenu, et le temps qu'il le reste.
///
/// Retenir n'est pas vendre : tant que l'encaissement n'est pas confirmé,
/// le siège retourne à la vente à l'échéance.
class OnboardHold extends Equatable {
  const OnboardHold({
    required this.reservationUuid,
    required this.seatCode,
    this.expiresAt,
  });

  final String reservationUuid;
  final String seatCode;
  final DateTime? expiresAt;

  @override
  List<Object?> get props => <Object?>[reservationUuid, seatCode, expiresAt];
}

/// Un mode d'encaissement proposé par le serveur.
///
/// Jamais codé en dur dans l'app : le catalogue vient de
/// `GET /payments/methods`, et c'est le serveur qui décide de ce que la
/// vente à bord accepte. Le jour où il publie le paiement en espèces, cet
/// écran le propose sans qu'une ligne change ici.
class OnboardPaymentOption extends Equatable {
  const OnboardPaymentOption({
    required this.code,
    required this.label,
    required this.enabled,
    this.requires = const <String>[],
    this.provider,
  });

  /// `cash`, `mobile_money`, `card`, `wallet`...
  final String code;

  final String label;
  final bool enabled;

  /// Champs que le serveur réclame pour ce mode (`phone`,
  /// `mobile_money_network`...). L'écran n'affiche que ceux-là.
  final List<String> requires;

  /// Fournisseur retenu quand le mode en a plusieurs (`mtn_momo`,
  /// `fedapay`, `kkiapay`).
  final String? provider;

  bool get needsPhone => requires.contains('phone');

  bool get needsNetwork => requires.contains('mobile_money_network');

  /// Le serveur exige la référence de la transaction Mobile Money, lue
  /// sur le SMS de confirmation du payeur.
  bool get needsReference => requires.contains('reference');

  @override
  List<Object?> get props => <Object?>[
    code,
    label,
    enabled,
    requires,
    provider,
  ];
}
