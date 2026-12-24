import 'package:dio/dio.dart';
import 'package:flutter_networking/flutter_networking.dart'
    show NetworkApiException, ServerApiException;
import 'package:flutter_test/flutter_test.dart';
import 'package:kora_ops_mobile/core/errors/failures.dart';
import 'package:kora_ops_mobile/features/boarding/domain/entities/boarding_outcome.dart';
import 'package:kora_ops_mobile/features/boarding/domain/entities/boarding_outcome_status.dart';
import 'package:kora_ops_mobile/features/boarding/domain/entities/pending_boarding_operation.dart';
import 'package:kora_ops_mobile/features/boarding/domain/repositories/boarding_repository.dart';
import 'package:kora_ops_mobile/features/parcels/domain/entities/parcel_scan_direction.dart';
import 'package:kora_ops_mobile/features/parcels/domain/entities/pending_parcel_scan.dart';
import 'package:kora_ops_mobile/features/parcels/domain/repositories/parcel_repository.dart';
import 'package:kora_ops_mobile/features/seat_release/domain/entities/pending_seat_release_operation.dart';
import 'package:kora_ops_mobile/features/seat_release/domain/entities/seat_release_outcome.dart';
import 'package:kora_ops_mobile/features/seat_release/domain/entities/seat_release_outcome_status.dart';
import 'package:kora_ops_mobile/features/seat_release/domain/repositories/seat_release_repository.dart';
import 'package:kora_ops_mobile/features/synchro/data/datasources/sync_remote_datasource.dart';
import 'package:kora_ops_mobile/features/synchro/data/repositories/sync_repository_impl.dart';
import 'package:mocktail/mocktail.dart';

class MockSyncRemoteDataSource extends Mock implements SyncRemoteDataSource {}

class MockBoardingRepository extends Mock implements BoardingRepository {}

class MockSeatReleaseRepository extends Mock implements SeatReleaseRepository {}

class MockParcelRepository extends Mock implements ParcelRepository {}

DioException _networkError() => DioException(
  requestOptions: RequestOptions(path: '/api/v1/ops/sync/batches'),
  error: const NetworkApiException(),
  type: DioExceptionType.connectionError,
);

void main() {
  setUpAll(() {
    registerFallbackValue(
      const BoardingOutcome(
        status: BoardingOutcomeStatus.valid,
        message: 'fallback',
      ),
    );
    registerFallbackValue(
      const SeatReleaseOutcome(
        status: SeatReleaseOutcomeStatus.accepted,
        message: 'fallback',
      ),
    );
    registerFallbackValue(ParcelScanSyncStatus.pending);
  });

  late MockSyncRemoteDataSource remote;
  late MockBoardingRepository boardingRepository;
  late MockSeatReleaseRepository seatReleaseRepository;
  late MockParcelRepository parcelRepository;
  late SyncRepositoryImpl repository;

  final DateTime recordedAt = DateTime(2026, 9, 15, 8);

  setUp(() {
    remote = MockSyncRemoteDataSource();
    boardingRepository = MockBoardingRepository();
    seatReleaseRepository = MockSeatReleaseRepository();
    parcelRepository = MockParcelRepository();
    repository = SyncRepositoryImpl(
      remote,
      boardingRepository,
      seatReleaseRepository,
      parcelRepository,
    );
    when(
      () => boardingRepository.applySyncResult(
        operationUuid: any(named: 'operationUuid'),
        outcome: any(named: 'outcome'),
        serverRecordedAt: any(named: 'serverRecordedAt'),
      ),
    ).thenAnswer((_) async {});
    when(
      () => seatReleaseRepository.applySyncResult(
        operationUuid: any(named: 'operationUuid'),
        outcome: any(named: 'outcome'),
        serverRecordedAt: any(named: 'serverRecordedAt'),
      ),
    ).thenAnswer((_) async {});
    // Par défaut la file colis est vide : les scénarios boarding/seat_release
    // existants ne déclenchent aucune opération colis.
    when(
      () => parcelRepository.listPending(),
    ).thenAnswer((_) async => const <PendingParcelScan>[]);
    when(
      () => parcelRepository.applySyncResult(
        operationUuid: any(named: 'operationUuid'),
        syncStatus: any(named: 'syncStatus'),
        resultStatus: any(named: 'resultStatus'),
        reasonCode: any(named: 'reasonCode'),
        message: any(named: 'message'),
      ),
    ).thenAnswer((_) async {});
  });

  test('les deux files vides : aucun appel réseau, résumé vide', () async {
    when(
      () => boardingRepository.listPending(),
    ).thenAnswer((_) async => const <PendingBoardingOperation>[]);
    when(
      () => seatReleaseRepository.listPending(),
    ).thenAnswer((_) async => const <PendingSeatReleaseOperation>[]);

    final result = await repository.syncPending();

    result.when(
      onSuccess: (summary) => expect(summary.total, 0),
      onFailure: (_) => fail('devait réussir'),
    );
    verifyNever(
      () => remote.submitBatch(
        batchUuid: any(named: 'batchUuid'),
        operations: any(named: 'operations'),
      ),
    );
  });

  test('lot mixte (embarquement + descente anticipée) : chaque résultat '
      'appliqué au bon repository', () async {
    when(() => boardingRepository.listPending()).thenAnswer(
      (_) async => <PendingBoardingOperation>[
        PendingBoardingOperation(
          operationUuid: 'op-boarding-1',
          departureUuid: 'dep-1',
          qrPayload: 'QR-1',
          localRecordedAt: recordedAt,
        ),
      ],
    );
    when(() => seatReleaseRepository.listPending()).thenAnswer(
      (_) async => <PendingSeatReleaseOperation>[
        PendingSeatReleaseOperation(
          operationUuid: 'op-release-1',
          type: SeatReleaseType.earlyDropOff,
          departureUuid: 'dep-1',
          ticketUuid: 'ticket-1',
          actualStopUuid: 'stop-1',
          localRecordedAt: recordedAt,
        ),
      ],
    );
    when(
      () => remote.submitBatch(
        batchUuid: any(named: 'batchUuid'),
        operations: any(named: 'operations'),
      ),
    ).thenAnswer(
      (_) async => SyncBatchFetchResult(recordedAt, <SyncOperationRawResult>[
        const SyncOperationRawResult(
          operationUuid: 'op-boarding-1',
          status: 'accepted',
        ),
        const SyncOperationRawResult(
          operationUuid: 'op-release-1',
          status: 'accepted',
        ),
      ]),
    );

    final result = await repository.syncPending();

    result.when(
      onSuccess: (summary) => expect(summary.accepted, 2),
      onFailure: (_) => fail('devait réussir'),
    );
    verify(
      () => boardingRepository.applySyncResult(
        operationUuid: 'op-boarding-1',
        outcome: any(named: 'outcome'),
        serverRecordedAt: recordedAt,
      ),
    ).called(1);
    verify(
      () => seatReleaseRepository.applySyncResult(
        operationUuid: 'op-release-1',
        outcome: any(named: 'outcome'),
        serverRecordedAt: recordedAt,
      ),
    ).called(1);

    // Vérifie le contenu du lot envoyé : bons types d'opération.
    final captured =
        verify(
              () => remote.submitBatch(
                batchUuid: any(named: 'batchUuid'),
                operations: captureAny(named: 'operations'),
              ),
            ).captured.single
            as List<SyncWireOperation>;
    expect(
      captured.map((o) => o.operationType),
      containsAll(<String>['boarding.scan', 'seat_release']),
    );
  });

  test('conflit sur une libération de siège comptabilisé', () async {
    when(
      () => boardingRepository.listPending(),
    ).thenAnswer((_) async => const <PendingBoardingOperation>[]);
    when(() => seatReleaseRepository.listPending()).thenAnswer(
      (_) async => <PendingSeatReleaseOperation>[
        PendingSeatReleaseOperation(
          operationUuid: 'op-release-2',
          type: SeatReleaseType.noShow,
          departureUuid: 'dep-1',
          ticketUuid: 'ticket-2',
          localRecordedAt: recordedAt,
        ),
      ],
    );
    when(
      () => remote.submitBatch(
        batchUuid: any(named: 'batchUuid'),
        operations: any(named: 'operations'),
      ),
    ).thenAnswer(
      (_) async => SyncBatchFetchResult(recordedAt, <SyncOperationRawResult>[
        const SyncOperationRawResult(
          operationUuid: 'op-release-2',
          status: 'conflict',
          code: 'seat_release_conflict',
          message: 'Ce trajet a déjà été libéré depuis un autre terminal.',
          recommendedAction: 'Vérifiez auprès de l’autre terminal.',
        ),
      ]),
    );

    final result = await repository.syncPending();

    result.when(
      onSuccess: (summary) => expect(summary.conflict, 1),
      onFailure: (_) => fail('devait réussir'),
    );
  });

  test('résultat pour une opération inconnue (autre lot/terminal) : '
      'ignoré sans erreur', () async {
    when(() => boardingRepository.listPending()).thenAnswer(
      (_) async => <PendingBoardingOperation>[
        PendingBoardingOperation(
          operationUuid: 'op-boarding-1',
          departureUuid: 'dep-1',
          qrPayload: 'QR-1',
          localRecordedAt: recordedAt,
        ),
      ],
    );
    when(
      () => seatReleaseRepository.listPending(),
    ).thenAnswer((_) async => const <PendingSeatReleaseOperation>[]);
    when(
      () => remote.submitBatch(
        batchUuid: any(named: 'batchUuid'),
        operations: any(named: 'operations'),
      ),
    ).thenAnswer(
      (_) async => SyncBatchFetchResult(recordedAt, <SyncOperationRawResult>[
        const SyncOperationRawResult(
          operationUuid: 'op-boarding-1',
          status: 'accepted',
        ),
        const SyncOperationRawResult(
          operationUuid: 'op-inconnue',
          status: 'accepted',
        ),
      ]),
    );

    final result = await repository.syncPending();

    result.when(
      onSuccess: (summary) => expect(summary.accepted, 1),
      onFailure: (_) => fail('devait réussir'),
    );
    verifyNever(
      () => seatReleaseRepository.applySyncResult(
        operationUuid: any(named: 'operationUuid'),
        outcome: any(named: 'outcome'),
        serverRecordedAt: any(named: 'serverRecordedAt'),
      ),
    );
  });

  test('coupure réseau pendant l\'envoi : silencieux, résumé vide', () async {
    when(() => boardingRepository.listPending()).thenAnswer(
      (_) async => <PendingBoardingOperation>[
        PendingBoardingOperation(
          operationUuid: 'op-1',
          departureUuid: 'dep-1',
          qrPayload: 'QR-1',
          localRecordedAt: recordedAt,
        ),
      ],
    );
    when(
      () => seatReleaseRepository.listPending(),
    ).thenAnswer((_) async => const <PendingSeatReleaseOperation>[]);
    when(
      () => remote.submitBatch(
        batchUuid: any(named: 'batchUuid'),
        operations: any(named: 'operations'),
      ),
    ).thenThrow(_networkError());

    final result = await repository.syncPending();

    result.when(
      onSuccess: (summary) => expect(summary.total, 0),
      onFailure: (_) => fail('l\'absence de réseau n\'est pas un échec'),
    );
  });

  test('erreur serveur (5xx) : Failure', () async {
    when(() => boardingRepository.listPending()).thenAnswer(
      (_) async => <PendingBoardingOperation>[
        PendingBoardingOperation(
          operationUuid: 'op-1',
          departureUuid: 'dep-1',
          qrPayload: 'QR-1',
          localRecordedAt: recordedAt,
        ),
      ],
    );
    when(
      () => seatReleaseRepository.listPending(),
    ).thenAnswer((_) async => const <PendingSeatReleaseOperation>[]);
    when(
      () => remote.submitBatch(
        batchUuid: any(named: 'batchUuid'),
        operations: any(named: 'operations'),
      ),
    ).thenThrow(
      DioException(
        requestOptions: RequestOptions(path: '/api/v1/ops/sync/batches'),
        error: const ServerApiException(),
        type: DioExceptionType.badResponse,
      ),
    );

    final result = await repository.syncPending();

    result.when(
      onSuccess: (_) => fail('devait échouer'),
      onFailure: (failure) => expect(failure, isA<ServerFailure>()),
    );
  });

  group('scans colis en attente (MEZ-234)', () {
    // Scan colis en file, observed_at figé en UTC (comme à la création).
    final DateTime observedAt = DateTime.utc(2026, 12, 22, 9);

    PendingParcelScan parcelScan({
      required String operationUuid,
      required String reference,
      required ParcelScanDirection direction,
    }) => PendingParcelScan(
      operationUuid: operationUuid,
      departureUuid: 'dep-colis',
      reference: reference,
      stopUuid: 'stop-cotonou',
      direction: direction,
      observedAt: observedAt,
      syncStatus: ParcelScanSyncStatus.pending,
    );

    void emptyBoardingAndSeatRelease() {
      when(
        () => boardingRepository.listPending(),
      ).thenAnswer((_) async => const <PendingBoardingOperation>[]);
      when(
        () => seatReleaseRepository.listPending(),
      ).thenAnswer((_) async => const <PendingSeatReleaseOperation>[]);
    }

    test(
      'lot ne contenant que des colis : bons types et payload, '
      'observed_at renvoyé à l\'identique en UTC, scans marqués synced',
      () async {
        emptyBoardingAndSeatRelease();
        when(() => parcelRepository.listPending()).thenAnswer(
          (_) async => <PendingParcelScan>[
            parcelScan(
              operationUuid: 'op-parcel-load',
              reference: 'KC-20261220-39498',
              direction: ParcelScanDirection.load,
            ),
            parcelScan(
              operationUuid: 'op-parcel-unload',
              reference: 'KC-20261220-39498',
              direction: ParcelScanDirection.unload,
            ),
          ],
        );
        when(
          () => remote.submitBatch(
            batchUuid: any(named: 'batchUuid'),
            operations: any(named: 'operations'),
          ),
        ).thenAnswer(
          (_) async =>
              SyncBatchFetchResult(recordedAt, <SyncOperationRawResult>[
                const SyncOperationRawResult(
                  operationUuid: 'op-parcel-load',
                  status: 'accepted',
                  code: 'parcel_scan_accepted',
                ),
                const SyncOperationRawResult(
                  operationUuid: 'op-parcel-unload',
                  status: 'accepted',
                  code: 'parcel_scan_accepted',
                ),
              ]),
        );

        final result = await repository.syncPending();

        result.when(
          onSuccess: (summary) => expect(summary.accepted, 2),
          onFailure: (_) => fail('devait réussir'),
        );

        final captured =
            verify(
                  () => remote.submitBatch(
                    batchUuid: any(named: 'batchUuid'),
                    operations: captureAny(named: 'operations'),
                  ),
                ).captured.single
                as List<SyncWireOperation>;
        expect(
          captured.map((o) => o.operationType),
          containsAll(<String>['parcel.load', 'parcel.unload']),
        );
        final SyncWireOperation loadOp = captured.firstWhere(
          (o) => o.operationType == 'parcel.load',
        );
        expect(loadOp.payload, <String, dynamic>{
          'departure_uuid': 'dep-colis',
          'reference': 'KC-20261220-39498',
          'stop_uuid': 'stop-cotonou',
        });
        // observed_at renvoyé à l'identique, en UTC (fenêtre de scan serveur).
        expect(loadOp.localRecordedAt, observedAt);
        expect(loadOp.localRecordedAt.isUtc, isTrue);

        verify(
          () => parcelRepository.applySyncResult(
            operationUuid: 'op-parcel-load',
            syncStatus: ParcelScanSyncStatus.synced,
            resultStatus: any(named: 'resultStatus'),
            reasonCode: any(named: 'reasonCode'),
            message: any(named: 'message'),
          ),
        ).called(1);
      },
    );

    test('refus métier (conflict) : la cause détaillée reasonCode est '
        'appliquée, pas le code générique du lot', () async {
      emptyBoardingAndSeatRelease();
      when(() => parcelRepository.listPending()).thenAnswer(
        (_) async => <PendingParcelScan>[
          parcelScan(
            operationUuid: 'op-parcel-1',
            reference: 'KC-20261220-39498',
            direction: ParcelScanDirection.load,
          ),
        ],
      );
      when(
        () => remote.submitBatch(
          batchUuid: any(named: 'batchUuid'),
          operations: any(named: 'operations'),
        ),
      ).thenAnswer(
        (_) async => SyncBatchFetchResult(recordedAt, <SyncOperationRawResult>[
          const SyncOperationRawResult(
            operationUuid: 'op-parcel-1',
            status: 'conflict',
            code: 'parcel_scan_conflict',
            reasonCode: 'wrong_stop',
            message: 'Vérifiez l’arrêt choisi.',
          ),
        ]),
      );

      final result = await repository.syncPending();

      result.when(
        onSuccess: (summary) => expect(summary.conflict, 1),
        onFailure: (_) => fail('devait réussir'),
      );
      verify(
        () => parcelRepository.applySyncResult(
          operationUuid: 'op-parcel-1',
          syncStatus: ParcelScanSyncStatus.conflict,
          resultStatus: any(named: 'resultStatus'),
          reasonCode: 'wrong_stop',
          message: 'Vérifiez l’arrêt choisi.',
        ),
      ).called(1);
    });

    test('refus définitif (rejected) : marqué rejected, non rejoué', () async {
      emptyBoardingAndSeatRelease();
      when(() => parcelRepository.listPending()).thenAnswer(
        (_) async => <PendingParcelScan>[
          parcelScan(
            operationUuid: 'op-parcel-2',
            reference: 'KC-20261220-00000',
            direction: ParcelScanDirection.load,
          ),
        ],
      );
      when(
        () => remote.submitBatch(
          batchUuid: any(named: 'batchUuid'),
          operations: any(named: 'operations'),
        ),
      ).thenAnswer(
        (_) async => SyncBatchFetchResult(recordedAt, <SyncOperationRawResult>[
          const SyncOperationRawResult(
            operationUuid: 'op-parcel-2',
            status: 'rejected',
            code: 'parcel_unknown',
            message: 'Colis introuvable.',
          ),
        ]),
      );

      final result = await repository.syncPending();

      result.when(
        onSuccess: (summary) => expect(summary.rejected, 1),
        onFailure: (_) => fail('devait réussir'),
      );
      verify(
        () => parcelRepository.applySyncResult(
          operationUuid: 'op-parcel-2',
          syncStatus: ParcelScanSyncStatus.rejected,
          resultStatus: any(named: 'resultStatus'),
          reasonCode: 'parcel_unknown',
          message: 'Colis introuvable.',
        ),
      ).called(1);
    });

    test('file colis seule non vide : un lot est bien envoyé '
        '(ne s\'arrête pas quand boarding/seat_release sont vides)', () async {
      emptyBoardingAndSeatRelease();
      when(() => parcelRepository.listPending()).thenAnswer(
        (_) async => <PendingParcelScan>[
          parcelScan(
            operationUuid: 'op-parcel-3',
            reference: 'KC-20261220-39498',
            direction: ParcelScanDirection.load,
          ),
        ],
      );
      when(
        () => remote.submitBatch(
          batchUuid: any(named: 'batchUuid'),
          operations: any(named: 'operations'),
        ),
      ).thenAnswer(
        (_) async => SyncBatchFetchResult(recordedAt, <SyncOperationRawResult>[
          const SyncOperationRawResult(
            operationUuid: 'op-parcel-3',
            status: 'accepted',
            code: 'parcel_scan_accepted',
          ),
        ]),
      );

      await repository.syncPending();

      verify(
        () => remote.submitBatch(
          batchUuid: any(named: 'batchUuid'),
          operations: any(named: 'operations'),
        ),
      ).called(1);
    });

    test(
      'toutes les files vides (colis compris) : aucun appel réseau',
      () async {
        emptyBoardingAndSeatRelease();
        when(
          () => parcelRepository.listPending(),
        ).thenAnswer((_) async => const <PendingParcelScan>[]);

        final result = await repository.syncPending();

        result.when(
          onSuccess: (summary) => expect(summary.total, 0),
          onFailure: (_) => fail('devait réussir'),
        );
        verifyNever(
          () => remote.submitBatch(
            batchUuid: any(named: 'batchUuid'),
            operations: any(named: 'operations'),
          ),
        );
      },
    );
  });
}
