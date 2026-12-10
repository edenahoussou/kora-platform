import 'package:equatable/equatable.dart';

import '../../../../core/domain/travel_document_type.dart';

export '../../../../core/domain/travel_document_type.dart';

/// Identité d'un voyageur pour un billet guichet, rattachée à son siège.
///
/// Deux jeux de champs selon le trajet (cf. app passager) : sur une
/// liaison intérieure, prénom, nom, téléphone et courriel facultatif
/// suffisent ; au-delà d'une frontière s'ajoutent la nationalité, la date
/// de naissance et, quand le voyageur en dispose, sa pièce d'identité. La
/// pièce reste **facultative** : c'est la confirmation d'exactitude qui
/// engage le voyageur, pas la présence d'un numéro de passeport.
class GuichetTraveller extends Equatable {
  const GuichetTraveller({
    required this.firstName,
    required this.lastName,
    required this.phone,
    required this.seatCode,
    this.email,
    this.documentType,
    this.documentNumber,
    this.nationality,
    this.birthDate,
    this.yellowFeverVaccinated = false,
  });

  final String firstName;
  final String lastName;

  /// Numéro joignable le jour du départ (indicatif compris).
  final String phone;

  /// Code du siège occupé (« 5A »).
  final String seatCode;

  /// Facultatif — envoi du billet par courriel.
  final String? email;

  final TravelDocumentType? documentType;
  final String? documentNumber;

  /// Code pays ISO de la nationalité déclarée (`BJ`, `TG`).
  final String? nationality;

  final DateTime? birthDate;

  /// Déclaration de vaccination fièvre jaune (déclarative, pas une preuve).
  final bool yellowFeverVaccinated;

  String get fullName => '$firstName $lastName';

  bool get hasTravelDocument =>
      documentType != null && (documentNumber?.isNotEmpty ?? false);

  @override
  List<Object?> get props => <Object?>[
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
