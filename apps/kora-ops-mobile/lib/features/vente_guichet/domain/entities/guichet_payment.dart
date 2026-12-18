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
    this.legs = const <GuichetBookingLeg>[],
    int? subtotalAmount,
    this.promotionDiscountAmount = 0,
  }) : subtotalAmount = subtotalAmount ?? totalAmount;

  /// La réservation de l'aller : celle qu'on note et qu'on relit.
  final String reservationUuid;

  /// Une réservation par trajet (le serveur n'en prend qu'un à la fois) :
  /// l'aller, puis le retour. Vide si la vente ne vient pas du serveur.
  final List<GuichetBookingLeg> legs;

  /// Référence courte à communiquer au voyageur.
  final String reference;

  final int totalAmount;

  /// Prix avant remises (tarif × voyageurs), tel que le serveur l'a
  /// calculé. Égal à [totalAmount] quand aucune remise ne s'applique.
  final int subtotalAmount;

  /// Part de la remise due à un code promo (rare au guichet).
  final int promotionDiscountAmount;

  /// Remise accordée par le serveur hors promotion : au guichet, c'est la
  /// remise groupe, appliquée d'office dès le seuil de voyageurs atteint
  /// (réglage d'exploitation, comme sur OPS Web).
  int get groupDiscountAmount {
    final int amount = subtotalAmount - totalAmount - promotionDiscountAmount;

    return amount > 0 ? amount : 0;
  }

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
    legs,
    subtotalAmount,
    promotionDiscountAmount,
  ];
}

/// Une réservation d'un seul trajet, sur un départ.
class GuichetBookingLeg extends Equatable {
  const GuichetBookingLeg({
    required this.departureUuid,
    required this.reservationUuid,
    required this.amount,
  });

  final String departureUuid;
  final String reservationUuid;
  final int amount;

  @override
  List<Object?> get props => <Object?>[departureUuid, reservationUuid, amount];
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

/// Encaissement **au comptoir**, comme au guichet web : le client paie
/// devant le convoyeur, en espèces ou par Mobile Money sur un compte de
/// l'agence, et le montant entre dans la caisse ouverte.
sealed class CounterPayment extends Equatable {
  const CounterPayment();

  /// Préfixe d'un « compte » qui n'est qu'un réseau Mobile Money : le
  /// convoyeur déclare un paiement reçu, sans compte d'agence.
  static const String networkOnlyPrefix = 'network:';

  static bool isNetworkOnly(String accountUuid) =>
      accountUuid.startsWith(networkOnlyPrefix);

  /// `cash` ou `mobile_money`.
  String get method;
}

/// Espèces : le montant remis par le client, pour calculer la monnaie.
class CashCounterPayment extends CounterPayment {
  const CashCounterPayment({
    required this.receivedAmount,
    required this.payerName,
  });

  final int receivedAmount;

  /// Nom du payeur, exigé par le serveur pour un paiement en espèces.
  final String payerName;

  @override
  String get method => 'cash';

  @override
  List<Object?> get props => <Object?>[receivedAmount, payerName];
}

/// Mobile Money reçu sur le compte de l'agence : le convoyeur a vu la
/// transaction arriver et en recopie la référence.
class MobileMoneyCounterPayment extends CounterPayment {
  const MobileMoneyCounterPayment({
    required this.accountUuid,
    required this.network,
    required this.payerPhone,
    required this.providerReference,
  });

  final String accountUuid;
  final String network;
  final String payerPhone;

  /// Référence de la transaction, lue sur le SMS ou l'application.
  final String providerReference;

  @override
  String get method => 'mobile_money';

  @override
  List<Object?> get props => <Object?>[
    accountUuid,
    network,
    payerPhone,
    providerReference,
  ];
}
