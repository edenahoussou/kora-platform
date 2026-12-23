import 'package:dio/dio.dart';

import '../../../../core/constants/api_constants.dart';
import '../../domain/entities/parcel_scan_direction.dart';
import '../../domain/entities/parcel_scan_status.dart';
import '../models/parcel_dtos.dart';

/// Refus métier renvoyé par `POST /ops/parcels/departures/{uuid}/scan` sous
/// la forme `{ "error": { "code", "message" } }` — `parcel_unknown` (404),
/// `wrong_stop`/`parcel_already_loaded`/… (409), `departure_not_assigned`
/// (403), etc. (MEZ-234). [code] laisse la présentation choisir la consigne
/// sans reparser le message.
class ParcelApiException implements Exception {
  const ParcelApiException(this.code, this.message);

  final String code;
  final String message;

  @override
  String toString() => 'ParcelApiException($code): $message';
}

/// Résultat d'un scan accepté : la référence et le statut colis renvoyés par
/// le serveur.
class ParcelScanResult {
  const ParcelScanResult({required this.reference, required this.status});

  final String reference;
  final ParcelScanStatus status;
}

abstract class ParcelRemoteDataSource {
  /// Manifeste colis du départ (`GET …/manifest`). Renvoie le corps JSON
  /// décodé brut : le repository le reparse et met en cache la même charge.
  Future<Object?> fetchManifest(String departureUuid);

  /// Enregistre un scan en ligne (`POST …/scan`). Lève [ParcelApiException]
  /// sur un refus métier (`error.code`). Idempotent via [operationUuid] :
  /// un rejeu après coupure renvoie le même résultat sans doublon.
  Future<ParcelScanResult> scan({
    required String departureUuid,
    required String reference,
    required String stopUuid,
    required ParcelScanDirection direction,
    required String operationUuid,
    required DateTime observedAt,
  });
}

class ParcelRemoteDataSourceImpl implements ParcelRemoteDataSource {
  ParcelRemoteDataSourceImpl(this._dio);

  final Dio _dio;

  @override
  Future<Object?> fetchManifest(String departureUuid) async {
    final Response<dynamic> response = await _dio.get<dynamic>(
      ApiConstants.opsParcelsDepartureManifest(departureUuid),
    );
    return response.data;
  }

  @override
  Future<ParcelScanResult> scan({
    required String departureUuid,
    required String reference,
    required String stopUuid,
    required ParcelScanDirection direction,
    required String operationUuid,
    required DateTime observedAt,
  }) async {
    try {
      final Response<dynamic> response = await _dio.post<dynamic>(
        ApiConstants.opsParcelsDepartureScan(departureUuid),
        data: <String, dynamic>{
          'reference': reference,
          'stop_uuid': stopUuid,
          'direction': direction.name,
          'operation_uuid': operationUuid,
          // .toUtc() est essentiel : DateTime.now() est en heure locale et
          // son .toIso8601String() ne porte ni « Z » ni offset ; Carbon
          // côté serveur l'interpréterait comme déjà UTC et lirait une heure
          // dans le futur sur un appareil à UTC+1 (Bénin/Togo), ce qui viole
          // la fenêtre de scan — voir incident_remote_datasource.dart.
          'observed_at': observedAt.toUtc().toIso8601String(),
        },
      );

      return ParcelScanResult(
        reference: ParcelDtos.scanReference(response.data) ?? reference,
        status: ParcelDtos.scanStatus(response.data),
      );
    } on DioException catch (error) {
      final String? code = ParcelDtos.errorCode(error.response?.data);
      if (code == null) rethrow;
      throw ParcelApiException(
        code,
        ParcelDtos.errorMessage(error.response?.data) ??
            'Scan du colis refusé.',
      );
    }
  }
}
