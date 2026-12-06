// La référence lue dans un QR d'étiquette.
//
// La route publique de suivi n'accepte que `KC-AAAAMMJJ-NNNNN` ; tout
// le reste reçoit un 404. Le scanner doit donc trancher avant l'appel,
// sinon un QR étranger ressemble à une panne de réseau.

import 'package:flutter_test/flutter_test.dart';
import 'package:kora_app_passenger/features/colis/domain/entities/colis_reference.dart';

void main() {
  test('l’URL de suivi de l’étiquette rend sa référence', () {
    // C'est ce que `ParcelDocuments::render` met dans le QR : l'adresse
    // du suivi public, pas la référence nue.
    expect(
      ColisReference.fromScan(
        'https://staging.koraexpress.app/api/v1/parcels/tracking/'
        'KC-20261206-00042',
      ),
      'KC-20261206-00042',
    );
  });

  test('une référence dictée passe aussi, même mal cadrée', () {
    expect(
      ColisReference.fromScan('  kc-20261206-00042 '),
      'KC-20261206-00042',
    );
  });

  test('un lien de partage ne porte aucune référence', () {
    // Le jeton est opaque par construction : 48 caractères aléatoires
    // dont le serveur ne garde que le hash.
    expect(
      ColisReference.fromScan(
        'https://staging.koraexpress.app/api/v1/parcels/shared/'
        'AbCdEfGhIjKlMnOpQrStUvWxYz0123456789ABCDEFGHIJKL',
      ),
      isNull,
    );
  });

  test('un QR étranger est refusé plutôt que suivi', () {
    expect(ColisReference.fromScan('https://exemple.test/promo'), isNull);
    expect(ColisReference.fromScan(''), isNull);
    // Une forme approchante reste un refus : la route exige huit
    // chiffres puis cinq, et un code tronqué mènerait au colis d'un
    // autre ou à un 404 inexplicable.
    expect(ColisReference.fromScan('KC-2026126-0042'), isNull);
  });
}
