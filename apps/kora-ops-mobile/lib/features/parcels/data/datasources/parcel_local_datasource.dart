import 'package:sqflite/sqflite.dart';

import '../../../../core/database/app_database.dart';
import '../../domain/entities/parcel_scan_direction.dart';
import '../../domain/entities/parcel_scan_status.dart';
import '../../domain/entities/pending_parcel_scan.dart';

/// Manifeste colis en cache pour un départ, conservé tel que renvoyé par le
/// serveur (`payloadJson`) plutôt qu'éclaté en colonnes : un manifeste tient
/// sur un bus (quelques colis), et le même [ParcelDtos.manifest] reparse la
/// copie locale comme la réponse réseau — même convention que
/// `trip_log_cache`.
class CachedParcelManifest {
  const CachedParcelManifest({
    required this.payloadJson,
    this.version,
    this.fetchedAt,
  });

  final String payloadJson;
  final String? version;
  final DateTime? fetchedAt;
}

/// Couche DATA : cache du manifeste colis par départ (`parcel_manifest_cache`)
/// et file des scans de colis en attente de synchronisation
/// (`parcel_scan_operations`) — voir `AppDatabase` (schéma v11, MEZ-234).
abstract class ParcelLocalDataSource {
  /// `null` si aucun manifeste colis n'a jamais été mis en cache pour ce
  /// départ.
  Future<CachedParcelManifest?> readManifest(String departureUuid);

  /// Remplace le manifeste colis en cache pour [departureUuid].
  Future<void> replaceManifest(
    String departureUuid, {
    required String payloadJson,
    String? version,
  });

  /// Met un scan en file locale (`sync_status = pending`), avant tout envoi.
  Future<void> enqueueScan(PendingParcelScan scan);

  /// Scan conclusif déjà connu pour ce colis et ce sens sur ce départ
  /// (anti-double-scan) : une opération `pending`, `synced` ou `conflict`
  /// pour la même `reference`+`direction`. `null` si aucune — voir
  /// `ParcelRepository.scan`.
  Future<PendingParcelScan?> findConclusiveScan({
    required String departureUuid,
    required String reference,
    required ParcelScanDirection direction,
  });

  /// Tous les scans `sync_status = pending`, tous départs confondus — pour
  /// la synchronisation.
  Future<List<PendingParcelScan>> listPending();

  /// Nombre de scans `pending` pour un départ.
  Future<int> pendingCount(String departureUuid);

  /// Nombre total de scans `pending`, tous départs confondus — compté dans
  /// le total de l'écran de synchronisation.
  Future<int> totalPendingCount();

  /// Enregistre le résultat serveur d'un scan (accepté, conflit ou rejet).
  /// Silencieux si [operationUuid] est inconnu localement.
  Future<void> markResult({
    required String operationUuid,
    required ParcelScanSyncStatus syncStatus,
    ParcelScanStatus? resultStatus,
    String? reasonCode,
    String? message,
  });
}

class ParcelLocalDataSourceImpl implements ParcelLocalDataSource {
  ParcelLocalDataSourceImpl(this._database);

  final AppDatabase _database;

  @override
  Future<CachedParcelManifest?> readManifest(String departureUuid) async {
    final Database db = await _database.database;
    final List<Map<String, Object?>> rows = await db.query(
      'parcel_manifest_cache',
      where: 'departure_uuid = ?',
      whereArgs: <Object?>[departureUuid],
      limit: 1,
    );
    if (rows.isEmpty) return null;

    final Map<String, Object?> row = rows.first;
    return CachedParcelManifest(
      payloadJson: row['payload'] as String? ?? '',
      version: row['manifest_version'] as String?,
      fetchedAt: DateTime.tryParse(row['fetched_at'] as String? ?? ''),
    );
  }

  @override
  Future<void> replaceManifest(
    String departureUuid, {
    required String payloadJson,
    String? version,
  }) async {
    final Database db = await _database.database;
    await db.insert('parcel_manifest_cache', <String, Object?>{
      'departure_uuid': departureUuid,
      'payload': payloadJson,
      'manifest_version': version,
      'fetched_at': DateTime.now().toIso8601String(),
    }, conflictAlgorithm: ConflictAlgorithm.replace);
  }

  @override
  Future<void> enqueueScan(PendingParcelScan scan) async {
    final Database db = await _database.database;
    await db.insert('parcel_scan_operations', <String, Object?>{
      'operation_uuid': scan.operationUuid,
      'departure_uuid': scan.departureUuid,
      'reference': scan.reference,
      'stop_uuid': scan.stopUuid,
      'direction': scan.direction.name,
      'observed_at': scan.observedAt.toUtc().toIso8601String(),
      'sync_status': scan.syncStatus.name,
      'result_status': scan.resultStatus?.name,
      'reason_code': scan.reasonCode,
      'result_message': scan.message,
      'created_at': DateTime.now().toIso8601String(),
    }, conflictAlgorithm: ConflictAlgorithm.replace);
  }

  @override
  Future<PendingParcelScan?> findConclusiveScan({
    required String departureUuid,
    required String reference,
    required ParcelScanDirection direction,
  }) async {
    final Database db = await _database.database;
    final List<Map<String, Object?>> rows = await db.query(
      'parcel_scan_operations',
      where:
          'departure_uuid = ? AND reference = ? AND direction = ? '
          "AND sync_status IN ('pending', 'synced', 'conflict')",
      whereArgs: <Object?>[departureUuid, reference, direction.name],
      orderBy: 'created_at DESC',
      limit: 1,
    );
    if (rows.isEmpty) return null;
    return _scanOf(rows.first);
  }

  @override
  Future<List<PendingParcelScan>> listPending() async {
    final Database db = await _database.database;
    final List<Map<String, Object?>> rows = await db.query(
      'parcel_scan_operations',
      where: 'sync_status = ?',
      whereArgs: <Object?>['pending'],
      orderBy: 'created_at ASC',
    );
    return rows.map(_scanOf).toList();
  }

  @override
  Future<int> pendingCount(String departureUuid) async {
    final Database db = await _database.database;
    final List<Map<String, Object?>> rows = await db.rawQuery(
      'SELECT COUNT(*) AS c FROM parcel_scan_operations '
      'WHERE sync_status = ? AND departure_uuid = ?',
      <Object?>['pending', departureUuid],
    );
    return Sqflite.firstIntValue(rows) ?? 0;
  }

  @override
  Future<int> totalPendingCount() async {
    final Database db = await _database.database;
    final List<Map<String, Object?>> rows = await db.rawQuery(
      'SELECT COUNT(*) AS c FROM parcel_scan_operations WHERE sync_status = ?',
      <Object?>['pending'],
    );
    return Sqflite.firstIntValue(rows) ?? 0;
  }

  @override
  Future<void> markResult({
    required String operationUuid,
    required ParcelScanSyncStatus syncStatus,
    ParcelScanStatus? resultStatus,
    String? reasonCode,
    String? message,
  }) async {
    final Database db = await _database.database;
    await db.update(
      'parcel_scan_operations',
      <String, Object?>{
        'sync_status': syncStatus.name,
        'result_status': resultStatus?.name,
        'reason_code': reasonCode,
        'result_message': message,
      },
      where: 'operation_uuid = ?',
      whereArgs: <Object?>[operationUuid],
    );
  }

  PendingParcelScan _scanOf(Map<String, Object?> row) => PendingParcelScan(
    operationUuid: row['operation_uuid'] as String,
    departureUuid: row['departure_uuid'] as String,
    reference: row['reference'] as String? ?? '',
    stopUuid: row['stop_uuid'] as String? ?? '',
    direction: ParcelScanDirection.fromValue(row['direction'] as String?),
    observedAt:
        DateTime.tryParse(row['observed_at'] as String? ?? '') ??
        DateTime.now().toUtc(),
    syncStatus: ParcelScanSyncStatus.fromValue(row['sync_status'] as String?),
    resultStatus: row['result_status'] == null
        ? null
        : ParcelScanStatus.fromValue(row['result_status'] as String?),
    reasonCode: row['reason_code'] as String?,
    message: row['result_message'] as String?,
  );
}
