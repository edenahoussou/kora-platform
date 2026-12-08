import '../../../../core/network/api_json.dart';
import '../../domain/entities/colis_parcel.dart';
import 'colis_quote_model.dart';
import 'colis_tracking_model.dart';

/// Couche DATA : un colis tel que `ParcelResource` le rend.
///
/// La ressource du serveur publie une cinquantaine de champs, dont la
/// moitié ne concerne que les guichetiers (`can_assign`, `can_manifest`,
/// `handoff`…). On ne lit que ce que le parcours passager affiche :
/// l'identité du dossier, son état, son poids, son montant, et de quoi
/// suivre l'acheminement — sens, ligne, arrivée estimée, comptoir de
/// retrait et jalons.
class ColisParcelModel {
  const ColisParcelModel(this._json);

  final Map<String, dynamic> _json;

  /// Le colis, ou `null` si la réponse ne l'identifie pas.
  ColisParcel? toEntity() {
    final uuid = ApiJson.string(_json['uuid']);
    if (uuid.isEmpty) return null;

    final destinationHub = ApiJson.map(_json['destination_hub']);
    final depositHub = ApiJson.map(_json['deposit_hub']);
    final declared =
        ApiJson.intOrNull(_json['declared_grams']) ??
        ApiJson.intOrNull(_json['weight_grams']) ??
        0;

    return ColisParcel(
      uuid: uuid,
      reference: ApiJson.stringOrNull(_json['reference']),
      trackingUrl: ApiJson.stringOrNull(_json['tracking_url']),
      status: ApiJson.string(_json['status'], 'preregistered'),
      weightGrams: ApiJson.intOrNull(_json['weight_grams']) ?? declared,
      declaredGrams: declared,
      inspectionState: ApiJson.string(
        _json['inspection_state'],
        'pending_inspection',
      ),
      origin: ApiJson.stringOrNull(_json['origin']),
      destination: ApiJson.stringOrNull(_json['destination']),
      senderName: ApiJson.stringOrNull(_json['sender_name']),
      recipientName: ApiJson.stringOrNull(_json['recipient_name']),
      quote: ColisQuoteModel(ApiJson.map(_json['quote'])).toEntity(),
      expiresAt: DateTime.tryParse(ApiJson.string(_json['expires_at'])),
      direction: ApiJson.stringOrNull(_json['direction']),
      lineName: ApiJson.stringOrNull(_json['line_name']),
      lastSeenCity: ApiJson.stringOrNull(_json['last_seen_city']),
      eta: DateTime.tryParse(ApiJson.string(_json['eta'])),
      trackingUpdatedAt: DateTime.tryParse(
        ApiJson.string(_json['tracking_updated_at']),
      ),
      withdrawBy: DateTime.tryParse(ApiJson.string(_json['withdraw_by'])),
      destinationHubName: ApiJson.stringOrNull(destinationHub['name']),
      destinationHubCity: ApiJson.stringOrNull(destinationHub['city']),
      depositHubName: ApiJson.stringOrNull(depositHub['name']),
      depositHubCity: ApiJson.stringOrNull(depositHub['city']),
      incidentOpen: _json['incident_open'] == true,
      // Vide sur la liste, garnie sur le détail : le serveur ne joint
      // les événements que là où ils sont attendus.
      timeline: ColisTrackingModel.timelineOf(_json['timeline']),
    );
  }
}
