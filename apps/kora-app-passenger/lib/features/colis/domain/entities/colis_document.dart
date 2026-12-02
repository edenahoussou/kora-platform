import 'package:equatable/equatable.dart';

/// Couche DOMAIN : un document rendu par le serveur pour un colis.
///
/// Trois sortes, et le serveur refuse les autres : `label` l'étiquette,
/// `receipt` le reçu de l'envoi, `return_receipt` celui du retour. Seul
/// l'expéditeur obtient les deux derniers.
///
/// L'app ne compose aucun reçu. Les montants, le statut fiscal et le
/// numéro de certification viennent du serveur, parce qu'un reçu
/// recomposé localement ne vaudrait rien devant un litige.
class ColisDocument extends Equatable {
  const ColisDocument({
    required this.kind,
    required this.reference,
    this.receiptStatus,
    this.fiscalStatus,
    this.net,
    this.tax,
    this.total,
    this.currency,
    this.qrPayload,
  });

  /// `label`, `receipt` ou `return_receipt`.
  final String kind;

  final String reference;

  /// `certified` quand la facture est passée par la MECeF, `provisional`
  /// tant qu'elle attend. La nuance est écrite sur le papier : un reçu
  /// provisoire le dit en toutes lettres.
  final String? receiptStatus;

  final String? fiscalStatus;

  final int? net;
  final int? tax;
  final int? total;
  final String? currency;

  /// Ce que porte le QR de l'étiquette : l'URL de suivi public.
  final String? qrPayload;

  /// Le reçu est-il certifié fiscalement ?
  bool get isCertified => receiptStatus == 'certified';

  @override
  List<Object?> get props => [
    kind,
    reference,
    receiptStatus,
    fiscalStatus,
    net,
    tax,
    total,
    currency,
    qrPayload,
  ];
}
