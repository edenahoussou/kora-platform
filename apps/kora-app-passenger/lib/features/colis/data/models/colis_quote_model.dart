import '../../../../core/network/api_json.dart';
import '../../domain/entities/colis_quote.dart';

/// Couche DATA : le devis rendu par `POST parcels/quote`, et le bloc
/// `quote` que porte un colis.
///
/// ```json
/// { "estimated": true, "weight_grams": 5000, "total": 1500,
///   "net": 1271, "tax": 229, "currency": "XOF" }
/// ```
class ColisQuoteModel {
  const ColisQuoteModel(this._json);

  final Map<String, dynamic> _json;

  /// Le devis, ou `null` si le serveur n'a pas chiffré.
  ///
  /// Un devis sans total n'a rien à afficher : mieux vaut l'absence de
  /// prix qu'un zéro, qu'un écran lirait comme la gratuité.
  ColisQuote? toEntity() {
    final total = ApiJson.intOrNull(_json['total']);
    if (total == null) return null;

    final net = ApiJson.intOrNull(_json['net']) ?? total;

    return ColisQuote(
      total: total,
      net: net,
      tax: ApiJson.intOrNull(_json['tax']) ?? total - net,
      currency: ApiJson.string(_json['currency'], 'XOF'),
      weightGrams: ApiJson.intOrNull(_json['weight_grams']) ?? 0,
      // Le serveur ne marque `estimated` que sur le devis d'avant-dépôt.
      // Le bloc porté par un colis pesé ne le porte pas : son absence
      // vaut donc « ferme ».
      estimated: _json['estimated'] == true,
    );
  }
}
