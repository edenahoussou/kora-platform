import '../../../../core/network/api_json.dart';
import '../../domain/entities/colis_tracking.dart';

/// Couche DATA : le suivi rendu par `ParcelPublicTrackingResource`.
///
/// ```json
/// { "reference": "KC-20261119-95262", "status": "in_transit",
///   "origin": "Cotonou", "destination": "Parakou", "weight_grams": 5000,
///   "withdraw_by": null, "eta": "…", "last_event_at": "…",
///   "timeline": [{"kind":"registered","observed_at":"…","city":"Cotonou"}] }
/// ```
class ColisTrackingModel {
  const ColisTrackingModel(this._json);

  final Map<String, dynamic> _json;

  /// Le suivi, ou `null` si la réponse ne porte pas de référence.
  ///
  /// Sans référence il n'y a rien à suivre : le serveur répond 404 pour
  /// une référence inconnue, et un payload sans référence serait une
  /// réponse qu'on ne sait pas lire.
  ColisTracking? toEntity() {
    final reference = ApiJson.string(_json['reference']);
    if (reference.isEmpty) return null;

    return ColisTracking(
      reference: reference,
      status: ApiJson.string(_json['status'], 'preregistered'),
      origin: ApiJson.stringOrNull(_json['origin']),
      destination: ApiJson.stringOrNull(_json['destination']),
      weightGrams: ApiJson.intOrNull(_json['weight_grams']),
      withdrawBy: DateTime.tryParse(ApiJson.string(_json['withdraw_by'])),
      eta: DateTime.tryParse(ApiJson.string(_json['eta'])),
      lastEventAt: DateTime.tryParse(ApiJson.string(_json['last_event_at'])),
      timeline: timelineOf(_json['timeline']),
    );
  }

  /// Les jalons d'une charge utile `timeline`.
  ///
  /// Partagé avec le détail d'un colis : `ParcelResource` publie la même
  /// forme que la route publique, et deux lectures divergentes du même
  /// contrat finiraient par ne plus afficher la même frise.
  static List<ColisTrackingEvent> timelineOf(Object? payload) => [
    for (final event in ApiJson.list(payload)) ?eventOf(event),
  ];

  /// Un jalon sans horodatage lisible est écarté : la frise se lit dans
  /// l'ordre du temps, et une date absente le romprait.
  static ColisTrackingEvent? eventOf(Map<String, dynamic> json) {
    final observedAt = DateTime.tryParse(ApiJson.string(json['observed_at']));
    final kind = ApiJson.string(json['kind']);
    if (observedAt == null || kind.isEmpty) return null;

    return ColisTrackingEvent(
      kind: kind,
      observedAt: observedAt,
      city: ApiJson.stringOrNull(json['city']),
    );
  }
}
