import 'package:dartz/dartz.dart';

import '../../../../core/error/failures.dart';
import '../../../payment/domain/entities/payment_attempt.dart';
import '../../../payment/domain/entities/payment_catalog.dart';
import '../entities/colis_corridor.dart';
import '../entities/colis_document.dart';
import '../entities/colis_intake.dart';
import '../entities/colis_parcel.dart';
import '../entities/colis_pdf.dart';
import '../entities/colis_quote.dart';
import '../entities/colis_tracking.dart';

/// Couche DOMAIN : ce que l'app sait demander à l'API Colis.
///
/// Le contrat grandira au fil du branchement — devis, pré-enregistrement,
/// paiement, suivi. Il commence par les corridors, parce que tout le
/// parcours en dépend : sans liaison ouverte, il n'y a ni prix à
/// calculer ni envoi à déposer.
abstract class ColisRepository {
  /// Les liaisons ouvertes au dépôt, telles que le serveur les publie.
  Future<Either<Failure, List<ColisCorridor>>> corridors();

  /// Ce que coûterait l'envoi, au poids déclaré. Estimatif jusqu'à la
  /// pesée du guichet.
  Future<Either<Failure, ColisQuote>> quote({
    required String corridorUuid,
    required int weightGrams,
  });

  /// Dépose le dossier. Rejouable grâce à la clé d'idempotence que
  /// porte [intake].
  Future<Either<Failure, ColisParcel>> preregister(ColisIntake intake);

  /// L'état d'un envoi déjà déposé : poids constaté, issue du contrôle
  /// et devis arrêté, quand le guichet est passé.
  Future<Either<Failure, ColisParcel>> parcel(String uuid);

  /// Les envois du titulaire, les plus récents d'abord.
  Future<Either<Failure, List<ColisParcel>>> parcels();

  /// Le suivi public d'un colis par sa référence. Aucune donnée
  /// personnelle : la route se partage.
  Future<Either<Failure, ColisTracking>> tracking(String reference);

  /// Les moyens de paiement acceptés pour cet envoi.
  Future<Either<Failure, PaymentCatalog>> paymentMethods(String parcelUuid);

  /// Règle l'envoi. [amount] est le montant du serveur, relu sur le
  /// colis et jamais recomposé.
  Future<Either<Failure, PaymentAttempt>> pay({
    required String parcelUuid,
    required String method,
    required int amount,
    required String idempotencyKey,
    String? provider,
    String? network,
    String? payerPhone,
    int? walletAmount,
    int? pointsAmount,
  });

  /// Relit l'état d'un paiement, sans rien demander au prestataire.
  Future<Either<Failure, PaymentAttempt>> paymentStatus({
    required String parcelUuid,
    required String paymentUuid,
  });

  /// Demande au serveur d'interroger le prestataire maintenant.
  Future<Either<Failure, PaymentAttempt>> verifyPayment({
    required String parcelUuid,
    required String paymentUuid,
    String? transactionId,
  });

  /// Étiquette, reçu ou reçu de retour, rendus par le serveur.
  Future<Either<Failure, ColisDocument>> document(
    String parcelUuid, {
    required String kind,
  });

  /// Le même document en PDF : celui que le serveur imprime, prêt à
  /// enregistrer ou à transmettre. [kind] vaut `receipt` ou `label`.
  Future<Either<Failure, ColisPdf>> documentPdf(
    String parcelUuid, {
    required String kind,
  });

  /// Ouvre un signalement, et rend le numéro du dossier.
  Future<Either<Failure, String>> reportIncident({
    required String parcelUuid,
    required String kind,
    required String description,
    String? idempotencyKey,
  });

  /// Abandonne un envoi encore pré-enregistré.
  Future<Either<Failure, ColisParcel>> cancel(String parcelUuid);

  /// Émet un lien de suivi révocable, et rend son adresse complète.
  Future<Either<Failure, String>> share(String parcelUuid);

  /// Coupe le lien de suivi partagé.
  Future<Either<Failure, void>> revokeShare(String parcelUuid);
}
