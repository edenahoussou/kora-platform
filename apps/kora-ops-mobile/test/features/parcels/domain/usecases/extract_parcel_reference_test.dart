import 'package:flutter_test/flutter_test.dart';
import 'package:kora_ops_mobile/features/parcels/domain/usecases/extract_parcel_reference.dart';

void main() {
  const ExtractParcelReference extract = ExtractParcelReference();

  test('référence seule', () {
    expect(extract('KC-20261222-38616'), 'KC-20261222-38616');
  });

  test('URL de suivi : extrait la référence sans ouvrir l\'URL', () {
    expect(
      extract(
        'https://staging.koraexpress.app/api/v1/parcels/tracking/'
        'KC-20261222-38616',
      ),
      'KC-20261222-38616',
    );
  });

  test('minuscules : normalisées en majuscules', () {
    expect(extract('kc-20261222-38616'), 'KC-20261222-38616');
  });

  test('QR de billet (charge signée base64url) : refusé', () {
    // Forme JWT-like du QR billet (base64url.base64url) — aucune référence
    // colis, donc null : refus sur place, sans réseau.
    expect(
      extract('eyJ2IjoyLCJ0IjoiQUIxMkNEIn0.c2lnbmF0dXJlX2VkMjU1MTk'),
      isNull,
    );
  });

  test('QR étranger / vide : refusé', () {
    expect(extract('https://example.com/promo'), isNull);
    expect(extract('   '), isNull);
    expect(extract('KC-123-456'), isNull);
  });
}
