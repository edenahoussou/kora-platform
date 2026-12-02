import '../../../../core/network/api_json.dart';
import '../../domain/entities/colis_document.dart';

/// Couche DATA : un document rendu par `ParcelDocuments::render`.
///
/// L'étiquette porte un QR et une impression ESC/POS ; le reçu porte la
/// charge et son statut fiscal. On ne lit pas l'ESC/POS : il sert aux
/// imprimantes du guichet, pas à l'app du voyageur.
class ColisDocumentModel {
  const ColisDocumentModel(this._json);

  final Map<String, dynamic> _json;

  /// Le document, ou `null` s'il n'a ni genre ni référence.
  ColisDocument? toEntity() {
    final kind = ApiJson.string(_json['kind']);
    final reference = ApiJson.string(_json['reference']);
    if (kind.isEmpty || reference.isEmpty) return null;

    final charge = ApiJson.map(_json['charge']);

    return ColisDocument(
      kind: kind,
      reference: reference,
      receiptStatus: ApiJson.stringOrNull(_json['receipt_status']),
      fiscalStatus: ApiJson.stringOrNull(_json['fiscal_status']),
      net: ApiJson.intOrNull(charge['net']),
      tax: ApiJson.intOrNull(charge['tax']),
      total: ApiJson.intOrNull(charge['total']),
      currency: ApiJson.stringOrNull(_json['currency']),
      qrPayload: ApiJson.stringOrNull(_json['qr_payload']),
    );
  }
}
