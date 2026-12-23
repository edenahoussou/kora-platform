import '../../domain/entities/parcel_manifest.dart';
import '../../domain/entities/parcel_scan_status.dart';

/// Couche DATA : lecture des réponses JSON du contrat Colis convoyeur
/// (MEZ-234) — `GET /ops/parcels/departures/{uuid}/manifest` et
/// `POST …/scan`. Le manifeste est en snake_case (voir l'exemple du
/// ticket) ; l'enveloppe d'erreur métier suit `{ "error": { "code",
/// "message" } }`, même convention que `BoardingDtos`.
abstract final class ParcelDtos {
  static Map<String, dynamic> _unwrap(Object? body) {
    if (body is! Map) return const <String, dynamic>{};
    final Object? data = body['data'];
    if (data is Map) return Map<String, dynamic>.from(data);
    return Map<String, dynamic>.from(body);
  }

  static Map<String, dynamic> _map(Object? value) => value is Map
      ? Map<String, dynamic>.from(value)
      : const <String, dynamic>{};

  static int _int(Object? value) => switch (value) {
    final int v => v,
    final num v => v.toInt(),
    final String v => int.tryParse(v) ?? 0,
    _ => 0,
  };

  static String _string(Object? value) => value is String ? value : '';

  static DateTime? _dateTime(Object? value) =>
      value is String ? DateTime.tryParse(value) : null;

  /// Parse le corps de `GET …/manifest` en [ParcelManifest]. Tolérant : un
  /// champ manquant retombe sur une valeur neutre plutôt que de lever, pour
  /// qu'une réponse partielle reste exploitable.
  static ParcelManifest manifest(Object? body) {
    final Map<String, dynamic> data = _unwrap(body);
    final Map<String, dynamic> departure = _map(data['departure']);
    final Map<String, dynamic> summary = _map(data['summary']);

    final List<ParcelStop> stops = (data['stops'] as List<dynamic>? ?? const [])
        .map(_stop)
        .toList(growable: false);
    final List<ManifestParcel> parcels =
        (data['parcels'] as List<dynamic>? ?? const [])
            .map(_parcel)
            .toList(growable: false);

    return ParcelManifest(
      departure: ParcelManifestDeparture(
        uuid: _string(departure['uuid']),
        lineCode: _string(departure['line_code']),
        lineName: _string(departure['line_name']),
        status: _string(departure['status']),
        busRegistration: departure['bus_registration'] as String?,
        departureDate: departure['departure_date'] as String?,
        departureTime: departure['departure_time'] as String?,
        originStop: departure['origin_stop'] as String?,
        destinationStop: departure['destination_stop'] as String?,
      ),
      stops: stops,
      summary: ParcelManifestSummary(
        parcels: _int(summary['parcels']),
        weightGrams: _int(summary['weight_grams']),
        loaded: _int(summary['loaded']),
        unloaded: _int(summary['unloaded']),
      ),
      parcels: parcels,
      version: data['version'] as String?,
      generatedAt: _dateTime(data['generated_at']),
    );
  }

  static ParcelStop _stop(Object? raw) {
    final Map<String, dynamic> row = _map(raw);
    return ParcelStop(
      sequence: _int(row['sequence']),
      uuid: _string(row['uuid']),
      name: _string(row['name']),
      city: row['city'] as String?,
    );
  }

  static ManifestParcel _parcel(Object? raw) {
    final Map<String, dynamic> row = _map(raw);
    return ManifestParcel(
      sequence: _int(row['sequence']),
      reference: _string(row['reference']),
      weightGrams: _int(row['weight_grams']),
      status: _string(row['status']),
      loadStopUuid: _string(row['load_stop_uuid']),
      loadStop: _string(row['load_stop']),
      unloadStopUuid: _string(row['unload_stop_uuid']),
      unloadStop: _string(row['unload_stop']),
      originStopUuid: row['origin_stop_uuid'] as String?,
      originStop: row['origin_stop'] as String?,
      destinationStopUuid: row['destination_stop_uuid'] as String?,
      destinationStop: row['destination_stop'] as String?,
      loadedAt: _dateTime(row['loaded_at']),
      unloadedAt: _dateTime(row['unloaded_at']),
      qrPayload: row['qr_payload'] as String?,
    );
  }

  /// `data.version` seule (sans retélécharger la liste), pour comparer la
  /// péremption d'un cache.
  static String? manifestVersion(Object? body) =>
      _unwrap(body)['version'] as String?;

  /// Statut colis d'une réponse de scan acceptée (`data.status`).
  static ParcelScanStatus scanStatus(Object? body) =>
      ParcelScanStatus.fromValue(_unwrap(body)['status'] as String?);

  /// Référence du colis renvoyée par le scan (`data.reference`).
  static String? scanReference(Object? body) =>
      _unwrap(body)['reference'] as String?;

  /// Code métier d'un refus de scan, dans `{ "error": { "code" } }`.
  static String? errorCode(Object? body) {
    if (body is! Map) return null;
    final Object? error = body['error'];
    if (error is! Map) return null;
    final Object? code = error['code'];
    return code is String ? code : null;
  }

  /// Message d'un refus de scan : `error.message` en priorité, sinon le
  /// `message` de premier niveau.
  static String? errorMessage(Object? body) {
    if (body is! Map) return null;
    final Object? error = body['error'];
    if (error is Map && error['message'] is String) {
      return error['message'] as String;
    }
    return body['message'] is String ? body['message'] as String : null;
  }
}
