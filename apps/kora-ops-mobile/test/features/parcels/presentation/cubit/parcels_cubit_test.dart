import 'package:flutter_test/flutter_test.dart';
import 'package:kora_ops_mobile/core/errors/failures.dart';
import 'package:kora_ops_mobile/core/result/result.dart';
import 'package:kora_ops_mobile/features/auth/presentation/cubit/auth_cubit.dart';
import 'package:kora_ops_mobile/features/ops/data/datasources/selected_departure_local_datasource.dart';
import 'package:kora_ops_mobile/features/ops/domain/entities/depart.dart';
import 'package:kora_ops_mobile/features/ops/presentation/cubit/selected_depart_cubit.dart';
import 'package:kora_ops_mobile/features/parcels/domain/entities/parcel_manifest.dart';
import 'package:kora_ops_mobile/features/parcels/domain/repositories/parcel_repository.dart';
import 'package:kora_ops_mobile/features/parcels/presentation/cubit/parcels_cubit.dart';
import 'package:mocktail/mocktail.dart';

class _MockParcelRepository extends Mock implements ParcelRepository {}

class _MockSelectedDepartureLocalDataSource extends Mock
    implements SelectedDepartureLocalDataSource {}

class _MockAuthCubit extends Mock implements AuthCubit {}

const Depart _depart = Depart(
  id: 'dep-uuid-1',
  route: 'Cotonou → Parakou',
  date: '22/12/2026',
  heure: '14:00',
  vehiculeImmat: 'AB-1234-RB',
  totalPlaces: 45,
  placesOccupees: 0,
);

ManifestParcel _parcel(
  int sequence,
  String reference, {
  DateTime? loadedAt,
  DateTime? unloadedAt,
}) => ManifestParcel(
  sequence: sequence,
  reference: reference,
  weightGrams: 3000,
  status: 'assigned',
  loadStopUuid: 'stop-1',
  loadStop: 'Cotonou',
  unloadStopUuid: 'stop-2',
  unloadStop: 'Parakou',
  loadedAt: loadedAt,
  unloadedAt: unloadedAt,
);

ParcelManifest _manifest() => ParcelManifest(
  departure: const ParcelManifestDeparture(
    uuid: 'dep-uuid-1',
    lineCode: 'COT-PKO',
    lineName: 'Cotonou - Parakou',
    status: 'boarding',
  ),
  stops: const <ParcelStop>[
    ParcelStop(sequence: 1, uuid: 'stop-1', name: 'Cotonou'),
    ParcelStop(sequence: 2, uuid: 'stop-2', name: 'Parakou'),
  ],
  summary: const ParcelManifestSummary(
    parcels: 3,
    weightGrams: 9000,
    loaded: 1,
    unloaded: 1,
  ),
  parcels: <ManifestParcel>[
    _parcel(3, 'KC-20261222-00003', unloadedAt: DateTime(2026, 12, 22, 16)),
    _parcel(1, 'KC-20261222-00001'),
    _parcel(2, 'KC-20261222-00002', loadedAt: DateTime(2026, 12, 22, 14)),
  ],
  version: 'v-1',
);

void main() {
  late _MockParcelRepository repository;
  late SelectedDepartCubit selectedDepartCubit;

  setUp(() {
    repository = _MockParcelRepository();
    final _MockSelectedDepartureLocalDataSource local =
        _MockSelectedDepartureLocalDataSource();
    when(() => local.saveSnapshot(any())).thenAnswer((_) async {});
    when(local.clear).thenAnswer((_) async {});
    final _MockAuthCubit authCubit = _MockAuthCubit();
    when(
      () => authCubit.stream,
    ).thenAnswer((_) => const Stream<AuthState>.empty());
    selectedDepartCubit = SelectedDepartCubit(local, authCubit);
  });

  setUpAll(() {
    registerFallbackValue(
      const Depart(
        id: 'fallback',
        route: '—',
        date: '—',
        heure: '—',
        vehiculeImmat: '—',
        totalPlaces: 0,
        placesOccupees: 0,
      ),
    );
  });

  test(
    'état initial : noDepart tant qu\'aucun départ n\'est sélectionné',
    () async {
      final ParcelsCubit cubit = ParcelsCubit(
        selectedDepartCubit: selectedDepartCubit,
        repository: repository,
      );
      expect(cubit.state.status, ParcelsStatus.noDepart);
      expect(cubit.state.hasManifest, isFalse);
      await cubit.close();
    },
  );

  test(
    'sélection d\'un départ : succès, colis classés par état et triés',
    () async {
      when(
        () => repository.loadManifest('dep-uuid-1'),
      ).thenAnswer((_) async => Result<ParcelManifest>.success(_manifest()));
      when(
        () => repository.pendingCount('dep-uuid-1'),
      ).thenAnswer((_) async => 2);

      final ParcelsCubit cubit = ParcelsCubit(
        selectedDepartCubit: selectedDepartCubit,
        repository: repository,
      );
      await selectedDepartCubit.select(_depart);
      final ParcelsState state = await cubit.stream.firstWhere(
        (ParcelsState s) => s.status == ParcelsStatus.success,
      );

      expect(state.toLoad.map((ManifestParcel p) => p.reference), <String>[
        'KC-20261222-00001',
      ]);
      expect(state.inHold.map((ManifestParcel p) => p.reference), <String>[
        'KC-20261222-00002',
      ]);
      expect(state.unloaded.map((ManifestParcel p) => p.reference), <String>[
        'KC-20261222-00003',
      ]);
      expect(state.pendingCount, 2);
      expect(state.isFromCache, isFalse);
      await cubit.close();
    },
  );

  test('échec réseau sans cache : erreur, pas de manifeste', () async {
    when(() => repository.loadManifest('dep-uuid-1')).thenAnswer(
      (_) async => const Result<ParcelManifest>.failure(
        NetworkFailure('Aucun réseau et aucun manifeste colis en mémoire.'),
      ),
    );
    when(
      () => repository.pendingCount('dep-uuid-1'),
    ).thenAnswer((_) async => 0);

    final ParcelsCubit cubit = ParcelsCubit(
      selectedDepartCubit: selectedDepartCubit,
      repository: repository,
    );
    await selectedDepartCubit.select(_depart);
    final ParcelsState state = await cubit.stream.firstWhere(
      (ParcelsState s) => s.status == ParcelsStatus.error,
    );

    expect(state.hasManifest, isFalse);
    expect(state.errorMessage, isNotNull);
    await cubit.close();
  });
}
