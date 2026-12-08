// La liste des envois, et le détail des premiers.
//
// `GET parcels` tient la liste légère : `ParcelResource::relations()`
// ne charge pas `events`, donc `timeline` y arrive vide. Les cartes de
// l'accueil veulent l'heure de chaque étape — le cubit relit donc le
// détail des envois mis en avant, et laisse les autres tels quels.

import 'package:dartz/dartz.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:kora_app_passenger/core/error/failures.dart';
import 'package:kora_app_passenger/features/colis/domain/entities/colis_parcel.dart';
import 'package:kora_app_passenger/features/colis/domain/entities/colis_tracking.dart';
import 'package:kora_app_passenger/features/colis/domain/repositories/colis_repository.dart';
import 'package:kora_app_passenger/features/colis/presentation/bloc/colis_shipments_cubit.dart';

ColisParcel _parcel(
  String uuid, {
  List<ColisTrackingEvent> timeline = const [],
}) => ColisParcel(
  uuid: uuid,
  status: 'in_transit',
  weightGrams: 5000,
  declaredGrams: 5000,
  inspectionState: 'accepted',
  reference: 'KC-20261207-0000$uuid',
  timeline: timeline,
);

class _Server implements ColisRepository {
  _Server(this.listed, {this.details = const {}});

  final List<ColisParcel> listed;
  final Map<String, ColisParcel> details;

  /// Les UUID dont le détail a été demandé, dans l'ordre.
  final List<String> asked = [];

  @override
  Future<Either<Failure, List<ColisParcel>>> parcels() async => Right(listed);

  @override
  Future<Either<Failure, ColisParcel>> parcel(String uuid) async {
    asked.add(uuid);
    final detail = details[uuid];

    return detail == null
        ? const Left(ServerFailure('détail indisponible'))
        : Right(detail);
  }

  @override
  dynamic noSuchMethod(Invocation invocation) =>
      Future<Either<Failure, Never>>.value(
        const Left(ServerFailure('appel inattendu')),
      );
}

void main() {
  final observed = DateTime(2026, 12, 7, 13, 40);

  test('les premiers envois sont relus en entier', () async {
    final server = _Server(
      [for (var i = 1; i <= 5; i++) _parcel('$i')],
      details: {
        '1': _parcel(
          '1',
          timeline: [ColisTrackingEvent(kind: 'weighed', observedAt: observed)],
        ),
      },
    );
    final cubit = ColisShipmentsCubit(server);

    await cubit.load();

    // Trois lectures, pas cinq : l'accueil n'en détaille que trois, et
    // la liste complète vit sur son propre écran.
    expect(server.asked, ['1', '2', '3']);
    expect(cubit.state.parcels.first.timeline.single.observedAt, observed);
    expect(cubit.state.status, ColisShipmentsStatus.loaded);
  });

  test('un détail en échec laisse la carte telle quelle', () async {
    // Elle perd ses heures, pas sa place : la liste est déjà à
    // l'écran, et ces lectures ne font que la compléter.
    final server = _Server([_parcel('1')]);
    final cubit = ColisShipmentsCubit(server);

    await cubit.load();

    expect(cubit.state.parcels.single.uuid, '1');
    expect(cubit.state.parcels.single.timeline, isEmpty);
    expect(cubit.state.status, ColisShipmentsStatus.loaded);
  });

  test('un colis retiré ne compte pas parmi ceux mis en avant', () async {
    final server = _Server([
      const ColisParcel(
        uuid: 'clos',
        status: 'withdrawn',
        weightGrams: 3000,
        declaredGrams: 3000,
        inspectionState: 'accepted',
      ),
      _parcel('1'),
    ]);
    final cubit = ColisShipmentsCubit(server);

    await cubit.load();

    expect(server.asked, ['1']);
    expect(cubit.state.featured.single.uuid, '1');
  });
}
