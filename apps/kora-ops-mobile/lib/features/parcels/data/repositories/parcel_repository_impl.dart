import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:flutter_networking/flutter_networking.dart'
    show NetworkApiException, TimeoutApiException;
import 'package:uuid/uuid.dart';

import '../../../../core/errors/failures.dart';
import '../../../../core/result/result.dart';
import '../../domain/entities/parcel_manifest.dart';
import '../../domain/entities/parcel_scan_direction.dart';
import '../../domain/entities/parcel_scan_outcome.dart';
import '../../domain/entities/parcel_scan_status.dart';
import '../../domain/entities/pending_parcel_scan.dart';
import '../../domain/repositories/parcel_repository.dart';
import '../datasources/parcel_local_datasource.dart';
import '../datasources/parcel_remote_datasource.dart';
import '../models/parcel_dtos.dart';

/// Couche DATA : assemble le manifeste colis (réseau + cache local) et la
/// file des scans en attente derrière le contrat du domaine — voir
/// `ParcelRepository`.
class ParcelRepositoryImpl implements ParcelRepository {
  ParcelRepositoryImpl(this._remote, this._local, {Uuid? uuid})
    : _uuid = uuid ?? const Uuid();

  final ParcelRemoteDataSource _remote;
  final ParcelLocalDataSource _local;
  final Uuid _uuid;

  /// `error.code` de refus définitifs : à montrer au convoyeur, jamais
  /// rejoués. Tous les autres refus métier (mauvais arrêt, déjà chargé, bus
  /// pas parti…) sont des `conflict` : informatifs, non rejoués en boucle,
  /// mais le convoyeur peut rescanner après correction.
  static const Set<String> _rejectedCodes = <String>{
    'parcel_unknown',
    'invalid_parcel_scan',
  };

  @override
  Future<Result<ParcelManifest>> loadManifest(String departureUuid) async {
    try {
      final Object? body = await _remote.fetchManifest(departureUuid);
      final ParcelManifest manifest = ParcelDtos.manifest(body);
      await _local.replaceManifest(
        departureUuid,
        payloadJson: jsonEncode(body),
        version: manifest.version,
      );
      return Result<ParcelManifest>.success(
        manifest.copyWith(fetchedAt: DateTime.now()),
      );
    } on DioException catch (error) {
      final ParcelManifest? cached = await _readCache(departureUuid);
      if (cached != null) return Result<ParcelManifest>.success(cached);
      if (_isNetworkUnreachable(error)) {
        return const Result<ParcelManifest>.failure(
          NetworkFailure(
            'Aucun réseau et aucun manifeste colis en mémoire pour ce départ.',
          ),
        );
      }
      return const Result<ParcelManifest>.failure(
        ServerFailure('Le serveur est momentanément indisponible.'),
      );
    }
  }

  @override
  Future<ParcelScanOutcome> recordScan({
    required String departureUuid,
    required String reference,
    required String stopUuid,
    required ParcelScanDirection direction,
  }) async {
    // Anti-double-scan : une opération déjà en file (`pending`) ou déjà
    // acceptée (`synced`) pour ce colis et ce sens ne doit pas en créer une
    // seconde. Un refus antérieur (`conflict`) n'empêche pas de rescanner
    // après correction — une NOUVELLE opération est alors créée.
    final PendingParcelScan? existing = await _local.findConclusiveScan(
      departureUuid: departureUuid,
      reference: reference,
      direction: direction,
    );
    if (existing != null &&
        (existing.syncStatus == ParcelScanSyncStatus.pending ||
            existing.syncStatus == ParcelScanSyncStatus.synced)) {
      return ParcelScanOutcome(
        kind: ParcelScanOutcomeKind.duplicate,
        reference: reference,
        status: existing.resultStatus,
        message: existing.syncStatus == ParcelScanSyncStatus.synced
            ? 'Ce colis a déjà été scanné pour ce sens.'
            : 'Scan déjà enregistré sur le terminal, en attente d\'envoi.',
      );
    }

    // `operation_uuid` et `observed_at` générés une seule fois et ENREGISTRÉS
    // AVANT l'envoi : une réponse perdue se rejoue à l'identique (idempotence),
    // et le scan survit à la fermeture de l'app.
    final PendingParcelScan op = PendingParcelScan(
      operationUuid: _uuid.v4(),
      departureUuid: departureUuid,
      reference: reference,
      stopUuid: stopUuid,
      direction: direction,
      observedAt: DateTime.now().toUtc(),
      syncStatus: ParcelScanSyncStatus.pending,
    );
    await _local.enqueueScan(op);

    try {
      final ParcelScanResult result = await _remote.scan(
        departureUuid: departureUuid,
        reference: reference,
        stopUuid: stopUuid,
        direction: direction,
        operationUuid: op.operationUuid,
        observedAt: op.observedAt,
      );
      await _local.markResult(
        operationUuid: op.operationUuid,
        syncStatus: ParcelScanSyncStatus.synced,
        resultStatus: result.status,
      );
      return ParcelScanOutcome(
        kind: ParcelScanOutcomeKind.accepted,
        reference: result.reference,
        status: result.status,
        message: _acceptedMessage(result.status),
      );
    } on ParcelApiException catch (error) {
      final bool rejected = _rejectedCodes.contains(error.code);
      await _local.markResult(
        operationUuid: op.operationUuid,
        syncStatus: rejected
            ? ParcelScanSyncStatus.rejected
            : ParcelScanSyncStatus.conflict,
        reasonCode: error.code,
        message: error.message,
      );
      return ParcelScanOutcome(
        kind: rejected
            ? ParcelScanOutcomeKind.rejected
            : ParcelScanOutcomeKind.conflict,
        reference: reference,
        reasonCode: error.code,
        message: error.message,
      );
    } on DioException catch (error) {
      // Donnée invalide (422, sans `error.code`) : définitivement refusée,
      // jamais rejouée.
      if (error.response?.statusCode == 422) {
        await _local.markResult(
          operationUuid: op.operationUuid,
          syncStatus: ParcelScanSyncStatus.rejected,
          message: 'Donnée du scan invalide.',
        );
        return ParcelScanOutcome(
          kind: ParcelScanOutcomeKind.rejected,
          reference: reference,
          message: 'Donnée du scan invalide.',
        );
      }
      // Réseau injoignable ou erreur transitoire : le scan reste en file
      // (`pending`) et partira à la synchronisation — jamais annoncé « chargé ».
      return ParcelScanOutcome(
        kind: ParcelScanOutcomeKind.pendingSync,
        reference: reference,
        message:
            'Enregistré sur le terminal, à synchroniser dès le retour du '
            'réseau.',
      );
    }
  }

  String _acceptedMessage(ParcelScanStatus status) {
    switch (status) {
      case ParcelScanStatus.loaded:
        return 'Colis chargé en soute.';
      case ParcelScanStatus.inTransit:
        return 'Colis pris en charge (en transit).';
      case ParcelScanStatus.arrived:
        return 'Colis arrivé à destination.';
      case ParcelScanStatus.returnArrived:
        return 'Colis revenu à l\'agence d\'origine.';
      case ParcelScanStatus.unknown:
        return 'Scan enregistré.';
    }
  }

  @override
  Future<List<PendingParcelScan>> listPending() => _local.listPending();

  @override
  Future<int> pendingCount(String departureUuid) =>
      _local.pendingCount(departureUuid);

  @override
  Future<int> totalPendingCount() => _local.totalPendingCount();

  @override
  Future<void> applySyncResult({
    required String operationUuid,
    required ParcelScanSyncStatus syncStatus,
    ParcelScanStatus? resultStatus,
    String? reasonCode,
    String? message,
  }) => _local.markResult(
    operationUuid: operationUuid,
    syncStatus: syncStatus,
    resultStatus: resultStatus,
    reasonCode: reasonCode,
    message: message,
  );

  Future<ParcelManifest?> _readCache(String departureUuid) async {
    final CachedParcelManifest? cached = await _local.readManifest(
      departureUuid,
    );
    if (cached == null || cached.payloadJson.isEmpty) return null;
    try {
      final ParcelManifest manifest = ParcelDtos.manifest(
        jsonDecode(cached.payloadJson),
      );
      return manifest.copyWith(fetchedAt: cached.fetchedAt, isFromCache: true);
    } on FormatException {
      return null;
    }
  }

  bool _isNetworkUnreachable(DioException error) {
    final Object? apiError = error.error;
    return apiError is NetworkApiException ||
        apiError is TimeoutApiException ||
        error.type == DioExceptionType.connectionError ||
        error.type == DioExceptionType.connectionTimeout ||
        error.type == DioExceptionType.receiveTimeout ||
        error.type == DioExceptionType.sendTimeout;
  }
}
