import 'dart:async';

import 'package:bloc_test/bloc_test.dart';
import 'package:connectivity_plus/connectivity_plus.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:kora_ops_mobile/core/errors/failures.dart';
import 'package:kora_ops_mobile/core/result/result.dart';
import 'package:kora_ops_mobile/features/boarding/domain/repositories/boarding_repository.dart';
import 'package:kora_ops_mobile/features/incidents/domain/repositories/incident_repository.dart';
import 'package:kora_ops_mobile/features/parcels/domain/repositories/parcel_repository.dart';
import 'package:kora_ops_mobile/features/seat_release/domain/repositories/seat_release_repository.dart';
import 'package:kora_ops_mobile/features/synchro/domain/entities/pending_operation.dart';
import 'package:kora_ops_mobile/features/synchro/domain/entities/sync_summary.dart';
import 'package:kora_ops_mobile/features/synchro/domain/repositories/sync_repository.dart';
import 'package:kora_ops_mobile/features/synchro/presentation/cubit/sync_cubit.dart';
import 'package:mocktail/mocktail.dart';

class MockSyncRepository extends Mock implements SyncRepository {}

class MockBoardingRepository extends Mock implements BoardingRepository {}

class MockSeatReleaseRepository extends Mock implements SeatReleaseRepository {}

class MockIncidentRepository extends Mock implements IncidentRepository {}

class MockParcelRepository extends Mock implements ParcelRepository {}

class MockConnectivity extends Mock implements Connectivity {}

void main() {
  late MockSyncRepository syncRepository;
  late MockBoardingRepository boardingRepository;
  late MockSeatReleaseRepository seatReleaseRepository;
  late MockIncidentRepository incidentRepository;
  late MockParcelRepository parcelRepository;
  late MockConnectivity connectivity;
  late StreamController<List<ConnectivityResult>> connectivityController;

  setUp(() {
    syncRepository = MockSyncRepository();
    boardingRepository = MockBoardingRepository();
    seatReleaseRepository = MockSeatReleaseRepository();
    incidentRepository = MockIncidentRepository();
    parcelRepository = MockParcelRepository();
    connectivity = MockConnectivity();
    connectivityController =
        StreamController<List<ConnectivityResult>>.broadcast();

    when(
      () => connectivity.onConnectivityChanged,
    ).thenAnswer((_) => connectivityController.stream);
    when(
      () => connectivity.checkConnectivity(),
    ).thenAnswer((_) async => <ConnectivityResult>[ConnectivityResult.wifi]);
    when(
      () => boardingRepository.totalPendingCount(),
    ).thenAnswer((_) async => 0);
    when(
      () => seatReleaseRepository.totalPendingCount(),
    ).thenAnswer((_) async => 0);
    when(
      () => incidentRepository.totalPendingCount(),
    ).thenAnswer((_) async => 0);
    when(() => incidentRepository.retryPending()).thenAnswer((_) async {});
    when(
      () => parcelRepository.totalPendingCount(),
    ).thenAnswer((_) async => 0);
  });

  tearDown(() => connectivityController.close());

  SyncCubit buildCubit() => SyncCubit(
    syncRepository,
    boardingRepository,
    seatReleaseRepository,
    incidentRepository,
    parcelRepository,
    connectivity: connectivity,
  );

  blocTest<SyncCubit, SyncState>(
    'bootstrap() additionne le compteur en attente de toutes les files '
    '(embarquements + libérations de siège + incidents + colis), sans '
    'déclencher de synchro',
    setUp: () {
      when(
        () => boardingRepository.totalPendingCount(),
      ).thenAnswer((_) async => 3);
      when(
        () => seatReleaseRepository.totalPendingCount(),
      ).thenAnswer((_) async => 2);
      when(
        () => incidentRepository.totalPendingCount(),
      ).thenAnswer((_) async => 1);
      when(
        () => parcelRepository.totalPendingCount(),
      ).thenAnswer((_) async => 4);
    },
    build: buildCubit,
    act: (cubit) => cubit.bootstrap(),
    expect: () => <dynamic>[
      predicate<SyncState>(
        (s) => s.pendingOperationsCount == 10 && s.isOnline == true,
      ),
    ],
    verify: (_) {
      verifyNever(() => syncRepository.syncPending());
    },
  );

  blocTest<SyncCubit, SyncState>(
    'bootstrap() compte les scans colis en attente même sans aucun '
    'embarquement ni libération en attente (MEZ-234)',
    setUp: () {
      when(
        () => parcelRepository.totalPendingCount(),
      ).thenAnswer((_) async => 2);
    },
    build: buildCubit,
    act: (cubit) => cubit.bootstrap(),
    expect: () => <dynamic>[
      predicate<SyncState>((s) => s.pendingOperationsCount == 2),
    ],
  );

  blocTest<SyncCubit, SyncState>(
    'goOffline() passe isOnline à false',
    build: buildCubit,
    act: (cubit) => cubit.goOffline(),
    expect: () => <dynamic>[predicate<SyncState>((s) => s.isOnline == false)],
  );

  blocTest<SyncCubit, SyncState>(
    'enqueue() ajoute une opération mock en tête de file (flux encore '
    'mockés, hors périmètre)',
    build: buildCubit,
    act: (cubit) => cubit.enqueue(
      const PendingOperation(
        id: '1',
        label: 'Refus — Siège 12A',
        createdAtLabel: 'À l\'instant',
      ),
    ),
    expect: () => <dynamic>[predicate<SyncState>((s) => s.pending.length == 1)],
  );

  group('syncNow', () {
    blocTest<SyncCubit, SyncState>(
      'succès : résumé affiché, compteur (des trois files) mis à jour, '
      'incidents en attente réémis',
      setUp: () {
        when(() => syncRepository.syncPending()).thenAnswer(
          (_) async => const Result<SyncSummary>.success(
            SyncSummary(accepted: 2, rejected: 1),
          ),
        );
        when(
          () => boardingRepository.totalPendingCount(),
        ).thenAnswer((_) async => 0);
        when(
          () => seatReleaseRepository.totalPendingCount(),
        ).thenAnswer((_) async => 0);
      },
      build: buildCubit,
      act: (cubit) => cubit.syncNow(),
      expect: () => <dynamic>[
        predicate<SyncState>((s) => s.isSyncing == true),
        predicate<SyncState>(
          (s) =>
              s.isSyncing == false &&
              s.lastSyncSummary?.accepted == 2 &&
              s.lastSyncError == null,
        ),
      ],
      verify: (_) {
        verify(() => incidentRepository.retryPending()).called(1);
      },
    );

    blocTest<SyncCubit, SyncState>(
      'ne fait rien si hors ligne',
      build: () {
        final cubit = buildCubit();
        cubit.goOffline();
        return cubit;
      },
      act: (cubit) => cubit.syncNow(),
      expect: () => <dynamic>[],
      verify: (_) {
        verifyNever(() => syncRepository.syncPending());
        verifyNever(() => incidentRepository.retryPending());
      },
    );

    blocTest<SyncCubit, SyncState>(
      'échec technique : message affiché, ancien résumé conservé',
      setUp: () {
        when(() => syncRepository.syncPending()).thenAnswer(
          (_) async => const Result<SyncSummary>.failure(
            ServerFailure('Le serveur est momentanément indisponible.'),
          ),
        );
      },
      build: buildCubit,
      act: (cubit) => cubit.syncNow(),
      expect: () => <dynamic>[
        predicate<SyncState>((s) => s.isSyncing == true),
        predicate<SyncState>(
          (s) =>
              s.isSyncing == false &&
              s.lastSyncError == 'Le serveur est momentanément indisponible.',
        ),
      ],
    );
  });

  blocTest<SyncCubit, SyncState>(
    'retour de connectivité après une coupure déclenche une synchro '
    'automatique',
    setUp: () {
      when(() => syncRepository.syncPending()).thenAnswer(
        (_) async =>
            const Result<SyncSummary>.success(SyncSummary(accepted: 1)),
      );
    },
    build: buildCubit,
    act: (cubit) async {
      await cubit.bootstrap();
      cubit.goOffline();
      connectivityController.add(<ConnectivityResult>[ConnectivityResult.wifi]);
      await Future<void>.delayed(const Duration(milliseconds: 20));
    },
    verify: (_) {
      verify(() => syncRepository.syncPending()).called(1);
    },
  );
}
