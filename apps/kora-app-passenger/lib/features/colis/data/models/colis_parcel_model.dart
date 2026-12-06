import '../../../../core/network/api_json.dart';
import '../../domain/entities/colis_parcel.dart';
import 'colis_quote_model.dart';

/// Couche DATA : un colis tel que `ParcelResource` le rend.
///
/// La ressource du serveur publie une cinquantaine de champs, dont la
/// moitié ne concerne que les guichetiers (`can_assign`, `can_manifest`,
/// `handoff`…). On ne lit que ce que le parcours passager affiche :
/// l'identité du dossier, son état, son poids et son montant.
class ColisParcelModel {
  const ColisParcelModel(this._json);

  final Map<String, dynamic> _json;

  /// Le colis, ou `null` si la réponse ne l'identifie pas.
  ColisParcel? toEntity() {
    final uuid = ApiJson.string(_json['uuid']);
    if (uuid.isEmpty) return null;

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
    );
  }
}
