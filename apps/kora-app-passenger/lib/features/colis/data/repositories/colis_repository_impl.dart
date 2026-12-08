import 'package:dartz/dartz.dart';

import '../../../../core/error/api_failure_mapper.dart';
import '../../../../core/error/failures.dart';
import '../../../payment/domain/entities/payment_attempt.dart';
import '../../../payment/domain/entities/payment_catalog.dart';
import '../../domain/entities/colis_corridor.dart';
import '../../domain/entities/colis_document.dart';
import '../../domain/entities/colis_intake.dart';
import '../../domain/entities/colis_parcel.dart';
import '../../domain/entities/colis_pdf.dart';
import '../../domain/entities/colis_quote.dart';
import '../../domain/entities/colis_tracking.dart';
import '../../domain/repositories/colis_repository.dart';
import '../datasources/colis_remote_data_source.dart';

/// Couche DATA : implémentation du contrat [ColisRepository].
///
/// Son seul travail est de traduire les erreurs techniques en [Failure]
/// métier : au-delà de cette frontière, plus personne ne connaît Dio ni
/// les codes HTTP. La règle de traduction vit dans [ApiFailureMapper],
/// partagée avec les autres dépôts — un corridor injoignable doit se
/// lire comme un départ injoignable.
class ColisRepositoryImpl with ApiFailureMapper implements ColisRepository {
  const ColisRepositoryImpl(this._remote);

  final ColisRemoteDataSource _remote;

  @override
  Future<Either<Failure, List<ColisCorridor>>> corridors() =>
      attempt(_remote.corridors);

  @override
  Future<Either<Failure, ColisQuote>> quote({
    required String corridorUuid,
    required int weightGrams,
  }) => attempt(
    () => _remote.quote(corridorUuid: corridorUuid, weightGrams: weightGrams),
  );

  @override
  Future<Either<Failure, ColisParcel>> preregister(ColisIntake intake) =>
      attempt(() => _remote.preregister(intake));

  @override
  Future<Either<Failure, ColisParcel>> parcel(String uuid) =>
      attempt(() => _remote.parcel(uuid));

  @override
  Future<Either<Failure, List<ColisParcel>>> parcels() =>
      attempt(_remote.parcels);

  @override
  Future<Either<Failure, ColisTracking>> tracking(String reference) =>
      attempt(() => _remote.tracking(reference));

  @override
  Future<Either<Failure, PaymentCatalog>> paymentMethods(String parcelUuid) =>
      attempt(() => _remote.paymentMethods(parcelUuid));

  @override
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
  }) => attempt(
    () => _remote.pay(
      parcelUuid: parcelUuid,
      method: method,
      amount: amount,
      idempotencyKey: idempotencyKey,
      provider: provider,
      network: network,
      payerPhone: payerPhone,
      walletAmount: walletAmount,
      pointsAmount: pointsAmount,
    ),
  );

  @override
  Future<Either<Failure, PaymentAttempt>> paymentStatus({
    required String parcelUuid,
    required String paymentUuid,
  }) => attempt(
    () =>
        _remote.paymentStatus(parcelUuid: parcelUuid, paymentUuid: paymentUuid),
  );

  @override
  Future<Either<Failure, PaymentAttempt>> verifyPayment({
    required String parcelUuid,
    required String paymentUuid,
    String? transactionId,
  }) => attempt(
    () => _remote.verifyPayment(
      parcelUuid: parcelUuid,
      paymentUuid: paymentUuid,
      transactionId: transactionId,
    ),
  );

  @override
  Future<Either<Failure, ColisDocument>> document(
    String parcelUuid, {
    required String kind,
  }) => attempt(() => _remote.document(parcelUuid, kind: kind));

  @override
  Future<Either<Failure, ColisPdf>> documentPdf(
    String parcelUuid, {
    required String kind,
  }) => attempt(() => _remote.documentPdf(parcelUuid, kind: kind));

  @override
  Future<Either<Failure, String>> reportIncident({
    required String parcelUuid,
    required String kind,
    required String description,
    String? idempotencyKey,
  }) => attempt(
    () => _remote.reportIncident(
      parcelUuid: parcelUuid,
      kind: kind,
      description: description,
      idempotencyKey: idempotencyKey,
    ),
  );

  @override
  Future<Either<Failure, ColisParcel>> cancel(String parcelUuid) =>
      attempt(() => _remote.cancel(parcelUuid));

  @override
  Future<Either<Failure, String>> share(String parcelUuid) =>
      attempt(() => _remote.share(parcelUuid));

  @override
  Future<Either<Failure, void>> revokeShare(String parcelUuid) =>
      attempt(() => _remote.revokeShare(parcelUuid));
}
