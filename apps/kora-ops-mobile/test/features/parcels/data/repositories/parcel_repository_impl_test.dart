import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:flutter_networking/flutter_networking.dart'
    show NetworkApiException;
import 'package:flutter_test/flutter_test.dart';
import 'package:kora_ops_mobile/core/errors/failures.dart';
import 'package:kora_ops_mobile/features/parcels/data/datasources/parcel_local_datasource.dart';
import 'package:kora_ops_mobile/features/parcels/data/datasources/parcel_remote_datasource.dart';
import 'package:kora_ops_mobile/features/parcels/data/repositories/parcel_repository_impl.dart';
import 'package:kora_ops_mobile/features/parcels/domain/entities/parcel_scan_direction.dart';
import 'package:kora_ops_mobile/features/parcels/domain/entities/parcel_scan_outcome.dart';
import 'package:kora_ops_mobile/features/parcels/domain/entities/parcel_scan_status.dart';
import 'package:kora_ops_mobile/features/parcels/domain/entities/pending_parcel_scan.dart';
import 'package:mocktail/mocktail.dart';

class _MockRemote extends Mock implements ParcelRemoteDataSource {}

class _MockLocal extends Mock implements ParcelLocalDataSource {}

PendingParcelScan _pending(ParcelScanSyncStatus syncStatus) =>
    PendingParcelScan(
      operationUuid: 'op-existing',
      departureUuid: 'dep-1',
      reference: 'KC-20261222-38616',
      stopUuid: 'stop-1',
      direction: ParcelScanDirection.load,
      observedAt: DateTime(2026, 12, 22, 9),
      syncStatus: syncStatus,
    );

Map<String, dynamic> _body() => <String, dynamic>{
  'data': <String, dynamic>{
    'departure': <String, dynamic>{
      'uuid': 'dep-1',
      'line_code': 'COT-PKO',
      'line_name': 'Cotonou - Parakou',
      'status': 'boarding',
    },
    'stops': <Map<String, dynamic>>[
      <String, dynamic>{'sequence': 1, 'uuid': 'stop-1', 'name': 'Cotonou'},
    ],
    'summary': <String, dynamic>{
      'parcels': 1,
      'weight_grams': 3000,
      'loaded': 0,
      'unloaded': 0,
    },
    'parcels': <Map<String, dynamic>>[
      <String, dynamic>{
        'sequence': 1,
        'reference': 'KC-20261222-38616',
        'weight_grams': 3000,
        'status': 'assigned',
        'load_stop_uuid': 'stop-1',
        'load_stop': 'Cotonou',
        'unload_stop_uuid': 'stop-2',
        'unload_stop': 'Parakou',
      },
    ],
    'version': 'v-1',
  },
};

DioException _networkError() => DioException(
  requestOptions: RequestOptions(path: '/manifest'),
  error: const NetworkApiException(),
  type: DioExceptionType.connectionError,
);

DioException _serverError() => DioException(
  requestOptions: RequestOptions(path: '/manifest'),
  type: DioExceptionType.badResponse,
  response: Response<dynamic>(
    requestOptions: RequestOptions(path: '/manifest'),
    statusCode: 500,
  ),
);

void main() {
  late _MockRemote remote;
  late _MockLocal local;
  late ParcelRepositoryImpl repository;

  const String departureUuid = 'dep-1';

  setUpAll(() {
    registerFallbackValue(ParcelScanDirection.load);
    registerFallbackValue(DateTime(2026));
    registerFallbackValue(ParcelScanSyncStatus.pending);
    registerFallbackValue(_pending(ParcelScanSyncStatus.pending));
  });

  setUp(() {
    remote = _MockRemote();
    local = _MockLocal();
    repository = ParcelRepositoryImpl(remote, local);

    when(
      () => local.replaceManifest(
        any(),
        payloadJson: any(named: 'payloadJson'),
        version: any(named: 'version'),
      ),
    ).thenAnswer((_) async {});
  });

  group('loadManifest', () {
    test(
      'en ligne : parse, met en cache (payload + version) et renvoie',
      () async {
        when(
          () => remote.fetchManifest(departureUuid),
        ).thenAnswer((_) async => _body());

        final result = await repository.loadManifest(departureUuid);

        result.when(
          onSuccess: (manifest) {
            expect(manifest.departure.lineCode, 'COT-PKO');
            expect(manifest.parcels.single.reference, 'KC-20261222-38616');
            expect(manifest.fetchedAt, isNotNull);
            expect(manifest.isFromCache, isFalse);
          },
          onFailure: (_) => fail('devait réussir'),
        );
        verify(
          () => local.replaceManifest(
            departureUuid,
            payloadJson: any(named: 'payloadJson'),
            version: 'v-1',
          ),
        ).called(1);
      },
    );

    test('hors ligne avec cache : retombe sur la copie locale', () async {
      when(
        () => remote.fetchManifest(departureUuid),
      ).thenThrow(_networkError());
      when(() => local.readManifest(departureUuid)).thenAnswer(
        (_) async => CachedParcelManifest(
          payloadJson: jsonEncode(_body()),
          version: 'v-1',
          fetchedAt: DateTime(2026, 12, 22, 9),
        ),
      );

      final result = await repository.loadManifest(departureUuid);

      result.when(
        onSuccess: (manifest) {
          expect(manifest.parcels.single.reference, 'KC-20261222-38616');
          expect(manifest.fetchedAt, DateTime(2026, 12, 22, 9));
          expect(manifest.isFromCache, isTrue);
        },
        onFailure: (_) => fail('le cache devait répondre'),
      );
      verifyNever(
        () => local.replaceManifest(
          any(),
          payloadJson: any(named: 'payloadJson'),
          version: any(named: 'version'),
        ),
      );
    });

    test('hors ligne sans cache : NetworkFailure', () async {
      when(
        () => remote.fetchManifest(departureUuid),
      ).thenThrow(_networkError());
      when(
        () => local.readManifest(departureUuid),
      ).thenAnswer((_) async => null);

      final result = await repository.loadManifest(departureUuid);

      result.when(
        onSuccess: (_) => fail('devait échouer'),
        onFailure: (failure) => expect(failure, isA<NetworkFailure>()),
      );
    });

    test('erreur serveur sans cache : ServerFailure', () async {
      when(() => remote.fetchManifest(departureUuid)).thenThrow(_serverError());
      when(
        () => local.readManifest(departureUuid),
      ).thenAnswer((_) async => null);

      final result = await repository.loadManifest(departureUuid);

      result.when(
        onSuccess: (_) => fail('devait échouer'),
        onFailure: (failure) => expect(failure, isA<ServerFailure>()),
      );
    });
  });

  group('recordScan', () {
    const String reference = 'KC-20261222-38616';
    const String stopUuid = 'stop-1';

    setUp(() {
      when(
        () => local.findConclusiveScan(
          departureUuid: any(named: 'departureUuid'),
          reference: any(named: 'reference'),
          direction: any(named: 'direction'),
        ),
      ).thenAnswer((_) async => null);
      when(() => local.enqueueScan(any())).thenAnswer((_) async {});
      when(
        () => local.markResult(
          operationUuid: any(named: 'operationUuid'),
          syncStatus: any(named: 'syncStatus'),
          resultStatus: any(named: 'resultStatus'),
          reasonCode: any(named: 'reasonCode'),
          message: any(named: 'message'),
        ),
      ).thenAnswer((_) async {});
    });

    test('accepté en ligne : enfile AVANT envoi, puis marque synced', () async {
      when(
        () => remote.scan(
          departureUuid: any(named: 'departureUuid'),
          reference: any(named: 'reference'),
          stopUuid: any(named: 'stopUuid'),
          direction: any(named: 'direction'),
          operationUuid: any(named: 'operationUuid'),
          observedAt: any(named: 'observedAt'),
        ),
      ).thenAnswer(
        (_) async => const ParcelScanResult(
          reference: reference,
          status: ParcelScanStatus.loaded,
        ),
      );

      final ParcelScanOutcome outcome = await repository.recordScan(
        departureUuid: departureUuid,
        reference: reference,
        stopUuid: stopUuid,
        direction: ParcelScanDirection.load,
      );

      expect(outcome.kind, ParcelScanOutcomeKind.accepted);
      expect(outcome.status, ParcelScanStatus.loaded);
      // Persisté avant l'appel réseau (idempotence + survie à la fermeture).
      verifyInOrder(<dynamic Function()>[
        () => local.enqueueScan(any()),
        () => remote.scan(
          departureUuid: any(named: 'departureUuid'),
          reference: any(named: 'reference'),
          stopUuid: any(named: 'stopUuid'),
          direction: any(named: 'direction'),
          operationUuid: any(named: 'operationUuid'),
          observedAt: any(named: 'observedAt'),
        ),
        () => local.markResult(
          operationUuid: any(named: 'operationUuid'),
          syncStatus: ParcelScanSyncStatus.synced,
          resultStatus: ParcelScanStatus.loaded,
          reasonCode: any(named: 'reasonCode'),
          message: any(named: 'message'),
        ),
      ]);
    });

    test(
      'hors ligne : reste en file (pendingSync), jamais « chargé »',
      () async {
        when(
          () => remote.scan(
            departureUuid: any(named: 'departureUuid'),
            reference: any(named: 'reference'),
            stopUuid: any(named: 'stopUuid'),
            direction: any(named: 'direction'),
            operationUuid: any(named: 'operationUuid'),
            observedAt: any(named: 'observedAt'),
          ),
        ).thenThrow(_networkError());

        final ParcelScanOutcome outcome = await repository.recordScan(
          departureUuid: departureUuid,
          reference: reference,
          stopUuid: stopUuid,
          direction: ParcelScanDirection.load,
        );

        expect(outcome.kind, ParcelScanOutcomeKind.pendingSync);
        verify(() => local.enqueueScan(any())).called(1);
        verifyNever(
          () => local.markResult(
            operationUuid: any(named: 'operationUuid'),
            syncStatus: any(named: 'syncStatus'),
            resultStatus: any(named: 'resultStatus'),
            reasonCode: any(named: 'reasonCode'),
            message: any(named: 'message'),
          ),
        );
      },
    );

    test('refus métier : conflict avec reasonCode', () async {
      when(
        () => remote.scan(
          departureUuid: any(named: 'departureUuid'),
          reference: any(named: 'reference'),
          stopUuid: any(named: 'stopUuid'),
          direction: any(named: 'direction'),
          operationUuid: any(named: 'operationUuid'),
          observedAt: any(named: 'observedAt'),
        ),
      ).thenThrow(
        const ParcelApiException('wrong_stop', 'Vérifier l\'arrêt choisi.'),
      );

      final ParcelScanOutcome outcome = await repository.recordScan(
        departureUuid: departureUuid,
        reference: reference,
        stopUuid: stopUuid,
        direction: ParcelScanDirection.load,
      );

      expect(outcome.kind, ParcelScanOutcomeKind.conflict);
      expect(outcome.reasonCode, 'wrong_stop');
      verify(
        () => local.markResult(
          operationUuid: any(named: 'operationUuid'),
          syncStatus: ParcelScanSyncStatus.conflict,
          resultStatus: any(named: 'resultStatus'),
          reasonCode: 'wrong_stop',
          message: any(named: 'message'),
        ),
      ).called(1);
    });

    test('référence inconnue : rejected (jamais rejoué)', () async {
      when(
        () => remote.scan(
          departureUuid: any(named: 'departureUuid'),
          reference: any(named: 'reference'),
          stopUuid: any(named: 'stopUuid'),
          direction: any(named: 'direction'),
          operationUuid: any(named: 'operationUuid'),
          observedAt: any(named: 'observedAt'),
        ),
      ).thenThrow(
        const ParcelApiException('parcel_unknown', 'Référence inconnue.'),
      );

      final ParcelScanOutcome outcome = await repository.recordScan(
        departureUuid: departureUuid,
        reference: reference,
        stopUuid: stopUuid,
        direction: ParcelScanDirection.load,
      );

      expect(outcome.kind, ParcelScanOutcomeKind.rejected);
    });

    test('double scan : aucune seconde opération', () async {
      when(
        () => local.findConclusiveScan(
          departureUuid: any(named: 'departureUuid'),
          reference: any(named: 'reference'),
          direction: any(named: 'direction'),
        ),
      ).thenAnswer((_) async => _pending(ParcelScanSyncStatus.synced));

      final ParcelScanOutcome outcome = await repository.recordScan(
        departureUuid: departureUuid,
        reference: reference,
        stopUuid: stopUuid,
        direction: ParcelScanDirection.load,
      );

      expect(outcome.kind, ParcelScanOutcomeKind.duplicate);
      verifyNever(() => local.enqueueScan(any()));
      verifyNever(
        () => remote.scan(
          departureUuid: any(named: 'departureUuid'),
          reference: any(named: 'reference'),
          stopUuid: any(named: 'stopUuid'),
          direction: any(named: 'direction'),
          operationUuid: any(named: 'operationUuid'),
          observedAt: any(named: 'observedAt'),
        ),
      );
    });
  });
}
