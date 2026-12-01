import 'package:dartz/dartz.dart';

import '../../../../core/error/api_failure_mapper.dart';
import '../../../../core/error/failures.dart';
import '../../domain/entities/colis_corridor.dart';
import '../../domain/entities/colis_intake.dart';
import '../../domain/entities/colis_parcel.dart';
import '../../domain/entities/colis_quote.dart';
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
}
