import 'package:dio/dio.dart';
import 'package:flutter_networking/flutter_networking.dart'
    show
        ApiException,
        NetworkApiException,
        ServerApiException,
        TimeoutApiException,
        UnauthorizedApiException;
import 'package:uuid/uuid.dart';

import '../../../../core/errors/failures.dart';
import '../../../../core/result/result.dart';
import '../../../boarding/domain/entities/boarding_outcome.dart';
import '../../../boarding/domain/entities/boarding_outcome_status.dart';
import '../../../boarding/domain/entities/pending_boarding_operation.dart';
import '../../../boarding/domain/repositories/boarding_repository.dart';
import '../../../parcels/domain/entities/pending_parcel_scan.dart';
import '../../../parcels/domain/repositories/parcel_repository.dart';
import '../../../seat_release/domain/entities/pending_seat_release_operation.dart';
import '../../../seat_release/domain/entities/seat_release_outcome.dart';
import '../../../seat_release/domain/entities/seat_release_outcome_status.dart';
import '../../../seat_release/domain/repositories/seat_release_repository.dart';
import '../../domain/entities/sync_summary.dart';
import '../../domain/repositories/sync_repository.dart';
import '../datasources/sync_remote_datasource.dart';

/// Provenance d'une opération dans le lot — décide quel repository local
/// applique le résultat une fois le lot traité (voir `_dispatchResult`).
enum _Origin { boarding, seatRelease, parcel }

class SyncRepositoryImpl implements SyncRepository {
  SyncRepositoryImpl(
    this._remote,
    this._boardingRepository,
    this._seatReleaseRepository,
    this._parcelRepository, {
    Uuid? uuid,
  }) : _uuid = uuid ?? const Uuid();

  final SyncRemoteDataSource _remote;
  final BoardingRepository _boardingRepository;
  final SeatReleaseRepository _seatReleaseRepository;
  final ParcelRepository _parcelRepository;
  final Uuid _uuid;

  @override
  Future<Result<SyncSummary>> syncPending() async {
    final List<PendingBoardingOperation> pendingBoarding =
        await _boardingRepository.listPending();
    final List<PendingSeatReleaseOperation> pendingSeatReleases =
        await _seatReleaseRepository.listPending();
    final List<PendingParcelScan> pendingParcels = await _parcelRepository
        .listPending();

    if (pendingBoarding.isEmpty &&
        pendingSeatReleases.isEmpty &&
        pendingParcels.isEmpty) {
      return const Result<SyncSummary>.success(SyncSummary());
    }

    final Map<String, _Origin> originByOperationUuid = <String, _Origin>{
      for (final op in pendingBoarding) op.operationUuid: _Origin.boarding,
      for (final op in pendingSeatReleases)
        op.operationUuid: _Origin.seatRelease,
      for (final op in pendingParcels) op.operationUuid: _Origin.parcel,
    };

    final List<SyncWireOperation> operations = <SyncWireOperation>[
      ...pendingBoarding.map(
        (op) => SyncWireOperation(
          operationUuid: op.operationUuid,
          operationType: 'boarding.scan',
          localRecordedAt: op.localRecordedAt,
          payload: <String, dynamic>{
            'departure_uuid': op.departureUuid,
            if (op.qrPayload != null) 'qr_payload': op.qrPayload,
            if (op.shortCode != null) 'short_code': op.shortCode,
          },
        ),
      ),
      ...pendingSeatReleases.map(
        (op) => SyncWireOperation(
          operationUuid: op.operationUuid,
          operationType: op.type.syncOperationType,
          localRecordedAt: op.localRecordedAt,
          payload: <String, dynamic>{
            'departure_uuid': op.departureUuid,
            'ticket_uuid': op.ticketUuid,
            if (op.actualStopUuid != null)
              'actual_stop_uuid': op.actualStopUuid,
          },
        ),
      ),
      // Scans colis (MEZ-234) : type `parcel.load`/`parcel.unload`, même
      // `operation_uuid` et même `observed_at` (en UTC, figés à la création)
      // qu'en ligne — un rejeu après coupure ne crée ni doublon ni conflit.
      // `observed_at` voyage ici dans le champ générique `local_recorded_at`
      // du lot (le serveur le parse en `localRecordedAt` pour la fenêtre de
      // scan — voir ProcessSyncBatchAction::dispatchParcelScan).
      ...pendingParcels.map(
        (op) => SyncWireOperation(
          operationUuid: op.operationUuid,
          operationType: 'parcel.${op.direction.name}',
          localRecordedAt: op.observedAt,
          payload: <String, dynamic>{
            'departure_uuid': op.departureUuid,
            'reference': op.reference,
            'stop_uuid': op.stopUuid,
          },
        ),
      ),
    ];

    try {
      final SyncBatchFetchResult batch = await _remote.submitBatch(
        batchUuid: _uuid.v4(),
        operations: operations,
      );

      int accepted = 0;
      int pendingResultCount = 0;
      int conflict = 0;
      int rejected = 0;

      for (final SyncOperationRawResult result in batch.results) {
        final _Origin? origin = originByOperationUuid[result.operationUuid];
        if (origin == null) continue; // opération d'un autre lot/appareil

        final _Tally tally = await _dispatchResult(
          origin: origin,
          result: result,
          processedAt: batch.processedAt,
        );
        switch (tally) {
          case _Tally.accepted:
            accepted++;
          case _Tally.pending:
            pendingResultCount++;
          case _Tally.conflict:
            conflict++;
          case _Tally.rejected:
            rejected++;
        }
      }

      return Result<SyncSummary>.success(
        SyncSummary(
          accepted: accepted,
          pending: pendingResultCount,
          conflict: conflict,
          rejected: rejected,
        ),
      );
    } on DioException catch (error) {
      // Une coupure réseau pendant l'envoi du lot n'est pas un échec à
      // afficher : les opérations restent `pending` localement (rien n'a
      // été marqué synchronisé), un prochain `syncNow()` — automatique au
      // retour du réseau — les reprendra telles quelles, sans doublon
      // (idempotence par `operation_uuid`/`batch_uuid`). Toute autre
      // erreur (auth, serveur, permissions) reste un échec visible.
      if (_isNetworkUnreachable(error)) {
        return const Result<SyncSummary>.success(SyncSummary());
      }
      return Result<SyncSummary>.failure(_failureOf(error));
    }
  }

  Future<_Tally> _dispatchResult({
    required _Origin origin,
    required SyncOperationRawResult result,
    required DateTime processedAt,
  }) async {
    if (origin == _Origin.boarding) {
      final BoardingOutcomeStatus status = _boardingStatusOf(result);
      await _boardingRepository.applySyncResult(
        operationUuid: result.operationUuid,
        outcome: BoardingOutcome(
          status: status,
          message: result.message ?? status.defaultMessage,
          operationUuid: result.operationUuid,
        ),
        serverRecordedAt: processedAt,
      );
      return _tallyOfBoarding(status);
    }

    if (origin == _Origin.parcel) {
      final ParcelScanSyncStatus status = _parcelStatusOf(result);
      final bool isAccepted = status == ParcelScanSyncStatus.synced;
      await _parcelRepository.applySyncResult(
        operationUuid: result.operationUuid,
        syncStatus: status,
        // Le lot ne renvoie pas le statut colis (loaded/in_transit…) ; la
        // liste « Colis en soute » le relit depuis le manifeste après la
        // synchro. Pour un refus, on garde la cause détaillée (`reasonCode`)
        // de préférence au code générique du lot.
        reasonCode: isAccepted ? null : (result.reasonCode ?? result.code),
        message: isAccepted ? null : result.message,
      );
      return _tallyOfParcel(status);
    }

    final SeatReleaseOutcomeStatus status = _seatReleaseStatusOf(result);
    await _seatReleaseRepository.applySyncResult(
      operationUuid: result.operationUuid,
      outcome: SeatReleaseOutcome(
        status: status,
        message: result.message ?? status.defaultMessage,
        recommendedAction: result.recommendedAction,
        operationUuid: result.operationUuid,
      ),
      serverRecordedAt: processedAt,
    );
    return _tallyOfSeatRelease(status);
  }

  BoardingOutcomeStatus _boardingStatusOf(SyncOperationRawResult result) {
    if (result.status == 'accepted') return BoardingOutcomeStatus.valid;
    if (result.status == 'conflict') return BoardingOutcomeStatus.conflict;
    return switch (result.code) {
      'ticket_cancelled' => BoardingOutcomeStatus.cancelled,
      'wrong_departure' ||
      'leg_not_active' => BoardingOutcomeStatus.wrongDeparture,
      'ticket_already_boarded' => BoardingOutcomeStatus.alreadyBoarded,
      _ => BoardingOutcomeStatus.error,
    };
  }

  /// Traduit le `status` d'un résultat de lot colis en état de file locale.
  /// Le serveur ne renvoie qu'`accepted`/`conflict`/`rejected` pour ce type
  /// (voir ProcessSyncBatchAction::dispatchParcelScan) ; tout autre cas reste
  /// `pending` par prudence — l'opération repartira au prochain lot.
  ParcelScanSyncStatus _parcelStatusOf(SyncOperationRawResult result) =>
      switch (result.status) {
        'accepted' => ParcelScanSyncStatus.synced,
        'conflict' => ParcelScanSyncStatus.conflict,
        'rejected' => ParcelScanSyncStatus.rejected,
        _ => ParcelScanSyncStatus.pending,
      };

  SeatReleaseOutcomeStatus _seatReleaseStatusOf(
    SyncOperationRawResult result,
  ) => switch (result.status) {
    'accepted' => SeatReleaseOutcomeStatus.accepted,
    'conflict' => SeatReleaseOutcomeStatus.conflict,
    'pending' => SeatReleaseOutcomeStatus.pendingSync,
    'rejected' => SeatReleaseOutcomeStatus.rejected,
    _ => SeatReleaseOutcomeStatus.error,
  };

  _Tally _tallyOfBoarding(BoardingOutcomeStatus status) => switch (status) {
    BoardingOutcomeStatus.valid => _Tally.accepted,
    BoardingOutcomeStatus.pendingSync => _Tally.pending,
    BoardingOutcomeStatus.conflict => _Tally.conflict,
    _ => _Tally.rejected,
  };

  _Tally _tallyOfSeatRelease(SeatReleaseOutcomeStatus status) =>
      switch (status) {
        SeatReleaseOutcomeStatus.accepted => _Tally.accepted,
        SeatReleaseOutcomeStatus.pendingSync => _Tally.pending,
        SeatReleaseOutcomeStatus.conflict => _Tally.conflict,
        _ => _Tally.rejected,
      };

  _Tally _tallyOfParcel(ParcelScanSyncStatus status) => switch (status) {
    ParcelScanSyncStatus.synced => _Tally.accepted,
    ParcelScanSyncStatus.pending => _Tally.pending,
    ParcelScanSyncStatus.conflict => _Tally.conflict,
    ParcelScanSyncStatus.rejected => _Tally.rejected,
  };

  bool _isNetworkUnreachable(DioException error) {
    final apiError = error.error;
    return apiError is NetworkApiException ||
        apiError is TimeoutApiException ||
        error.type == DioExceptionType.connectionError ||
        error.type == DioExceptionType.connectionTimeout ||
        error.type == DioExceptionType.receiveTimeout ||
        error.type == DioExceptionType.sendTimeout;
  }

  Failure _failureOf(DioException error) {
    final apiError = error.error;
    final message = apiError is ApiException ? apiError.message : null;

    return switch (apiError) {
      UnauthorizedApiException() => AuthenticationFailure(
        message ?? 'Authentification requise.',
      ),
      ServerApiException() => ServerFailure(
        message ?? 'Le serveur est momentanément indisponible.',
      ),
      _ => const NetworkFailure(),
    };
  }
}

enum _Tally { accepted, pending, conflict, rejected }
