import '../../../../core/network/api_json.dart';
import '../../domain/entities/colis_corridor.dart';

/// Couche DATA : un corridor tel que `GET parcels/corridors` le rend.
///
/// ```json
/// {
///   "uuid": "…",
///   "origin": {
///     "uuid": "…", "city": "Cotonou", "name": "Guichet Dantokpa",
///     "counter_label": "Guichet Dantokpa",
///     "address": "Rue 12.045, Dantokpa",
///     "phone": "+229 97 00 00 01",
///     "hours": { "weekday": "08h00 – 19h00", "weekend": "09h00 – 14h00" }
///   },
///   "destination": { … }
/// }
/// ```
///
/// Tout ce qui suit `name` est **facultatif** : le serveur le rend nul
/// tant que l'exploitation n'a pas renseigné le hub, et retombe sur les
/// coordonnées du point partenaire quand il y en a un.
class ColisCorridorModel {
  const ColisCorridorModel(this._json);

  final Map<String, dynamic> _json;

  /// Le corridor correspondant, ou `null` quand la réponse ne permet pas
  /// de l'identifier.
  ///
  /// Un corridor sans `uuid`, ou dont un hub n'en a pas, ne mène nulle
  /// part : ni le devis ni le pré-enregistrement ne l'accepteraient. On
  /// l'écarte ici plutôt que de le laisser échouer deux écrans plus
  /// loin, une fois le poids saisi.
  ColisCorridor? toEntity() {
    final uuid = ApiJson.string(_json['uuid']);
    final origin = _hubOf(ApiJson.map(_json['origin']));
    final destination = _hubOf(ApiJson.map(_json['destination']));

    if (uuid.isEmpty || origin == null || destination == null) return null;

    return ColisCorridor(uuid: uuid, origin: origin, destination: destination);
  }

  static ColisHubRef? _hubOf(Map<String, dynamic> json) {
    final uuid = ApiJson.string(json['uuid']);
    final city = ApiJson.string(json['city']);
    if (uuid.isEmpty || city.isEmpty) return null;

    final hours = ApiJson.map(json['hours']);

    return ColisHubRef(
      uuid: uuid,
      city: city,
      // Le nom peut manquer sur un hub mal renseigné : la ville suffit
      // alors à le désigner, plutôt que d'afficher « Cotonou · ».
      name: ApiJson.string(json['name']),
      counterLabel: ApiJson.stringOrNull(json['counter_label']),
      address: ApiJson.stringOrNull(json['address']),
      phone: ApiJson.stringOrNull(json['phone']),
      hoursWeekday: ApiJson.stringOrNull(hours['weekday']),
      hoursWeekend: ApiJson.stringOrNull(hours['weekend']),
    );
  }
}
