import 'package:equatable/equatable.dart';

import '../../../../core/domain/travel_document_type.dart';

export '../../../../core/domain/travel_document_type.dart';

/// L'identité du voyageur qui monte en route.
///
/// Même formulaire que le guichet (porté de l'app passager) : sur une
/// liaison intérieure, nom, téléphone et courriel facultatif suffisent ;
/// au-delà d'une frontière s'ajoutent la nationalité, la date de
/// naissance, la pièce d'identité quand le voyageur en a une et la
/// déclaration de vaccination fièvre jaune — ce que le manifeste
/// frontière réclame. Rien de cela ne doit se perdre entre la saisie et
/// le serveur.
class OnboardTraveller extends Equatable {
  const OnboardTraveller({
    required this.fullName,
    required this.phone,
    this.firstName,
    this.lastName,
    this.seatCode,
    this.email,
    this.documentType,
    this.documentNumber,
    this.nationality,
    this.birthDate,
    this.yellowFeverVaccinated = false,
  });

  final String fullName;

  /// Prénom et nom séparés, quand la saisie les distingue : le manifeste
  /// frontière les veut séparément.
  final String? firstName;
  final String? lastName;

  /// Sert à deux choses : rattacher le billet à un compte voyageur
  /// (le serveur le crée au besoin) et lui envoyer son billet.
  /// Indicatif pays compris.
  final String phone;

  /// Siège occupé par ce voyageur. Un billet par siège : sur une vente
  /// de groupe, chaque voyageur a le sien.
  final String? seatCode;

  /// Facultatif — envoi du billet par courriel.
  final String? email;

  final TravelDocumentType? documentType;
  final String? documentNumber;

  /// Code pays ISO de la nationalité déclarée (`BJ`, `TG`).
  final String? nationality;

  final DateTime? birthDate;

  /// Déclaration de vaccination fièvre jaune (déclarative, pas une preuve).
  final bool yellowFeverVaccinated;

  @override
  List<Object?> get props => <Object?>[
        fullName,
        firstName,
        lastName,
        phone,
        seatCode,
        email,
        documentType,
        documentNumber,
        nationality,
        birthDate,
        yellowFeverVaccinated,
      ];
}

/// Où en est l'encaissement, selon le serveur.
///
/// [pending] n'est pas un succès. Tant que le serveur n'a pas dit
/// [confirmed], l'écran attend — il n'annonce ni paiement reçu ni billet
/// émis.
enum OnboardSettlementStatus { pending, confirmed, failed }

/// La réponse du serveur à une demande d'encaissement.
class OnboardSettlement extends Equatable {
  const OnboardSettlement({
    required this.status,
    this.paymentUuid,
    this.message,
    this.pollingIntervalSeconds,
  });

  final OnboardSettlementStatus status;
  final String? paymentUuid;

  /// Message du serveur, affiché tel quel en cas d'échec : le convoyeur
  /// doit pouvoir lire la raison du refus au voyageur.
  final String? message;

  /// Cadence d'interrogation réclamée par le serveur quand le paiement
  /// reste en attente.
  final int? pollingIntervalSeconds;

  bool get isConfirmed => status == OnboardSettlementStatus.confirmed;

  bool get isPending => status == OnboardSettlementStatus.pending;

  @override
  List<Object?> get props =>
      <Object?>[status, paymentUuid, message, pollingIntervalSeconds];
}

/// Le billet émis, tel que le serveur le renvoie.
///
/// Un billet n'existe que lorsque le serveur l'a émis. Le terminal ne
/// fabrique jamais de référence : il imprime celle qu'il a reçue.
class OnboardTicket extends Equatable {
  const OnboardTicket({
    required this.uuid,
    required this.reference,
    required this.seatCode,
    required this.travellerName,
    required this.originName,
    required this.destinationName,
    required this.amount,
    required this.currency,
    this.qrPayload,
  });

  final String uuid;

  /// Référence lisible, celle que le voyageur verra sur son billet.
  final String reference;

  final String seatCode;
  final String travellerName;
  final String originName;
  final String destinationName;
  final int amount;
  final String currency;

  /// Charge signée du QR, à imprimer. `null` tant que le serveur ne l'a
  /// pas fournie — le billet reste valable, il se contrôle alors par sa
  /// référence.
  final String? qrPayload;

  @override
  List<Object?> get props => <Object?>[
        uuid,
        reference,
        seatCode,
        travellerName,
        originName,
        destinationName,
        amount,
        currency,
        qrPayload,
      ];
}
