import 'dart:math';

/// Une clé d'idempotence, au format UUID v4.
///
/// Le serveur exige cette clé sur le pré-enregistrement d'un colis et
/// sur les paiements : deux appels qui la portent ne créent qu'un seul
/// dossier. C'est ce qui protège du double appui et, surtout, de la
/// reprise après coupure — un `POST` parti sans que la réponse revienne
/// se rejoue sans créer de doublon.
///
/// Elle se génère **une fois par opération**, pas une fois par envoi
/// réseau : la régénérer à chaque tentative annulerait sa raison d'être.
String idempotencyKey([Random? random]) {
  final source = random ?? Random.secure();
  final bytes = List<int>.generate(16, (_) => source.nextInt(256));

  // Version 4, variante RFC 4122 : ce que le serveur valide par
  // `['required', 'uuid']`.
  bytes[6] = (bytes[6] & 0x0f) | 0x40;
  bytes[8] = (bytes[8] & 0x3f) | 0x80;

  final hex = [
    for (final byte in bytes) byte.toRadixString(16).padLeft(2, '0'),
  ].join();

  return '${hex.substring(0, 8)}-${hex.substring(8, 12)}-'
      '${hex.substring(12, 16)}-${hex.substring(16, 20)}-${hex.substring(20)}';
}
