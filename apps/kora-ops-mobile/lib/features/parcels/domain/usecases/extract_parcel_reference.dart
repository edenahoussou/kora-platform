/// Extrait la référence colis `KC-AAAAMMJJ-NNNNN` d'une charge QR scannée,
/// **sans jamais ouvrir l'URL** (MEZ-234). Le bordereau encode souvent une
/// URL de suivi (`https://…/parcels/tracking/KC-20261222-38616`) ; seule la
/// référence en est tirée.
///
/// Renvoie `null` si la charge ne contient pas de référence colis valide :
/// c'est le cas d'un **QR de billet** (charge signée `base64url.base64url`,
/// voir `TicketQrVerifier`) ou d'un QR étranger — refusés sur place, sans
/// aucun appel réseau.
class ExtractParcelReference {
  const ExtractParcelReference();

  /// `KC-` suivi de 8 chiffres (date) et 5 chiffres (séquence). Ancré sur des
  /// frontières de « mot » pour ne pas capturer un fragment plus long.
  static final RegExp _pattern = RegExp(r'\bKC-[0-9]{8}-[0-9]{5}\b');

  /// La première référence colis trouvée dans [rawPayload], en majuscules,
  /// ou `null` si aucune.
  String? call(String rawPayload) {
    final String trimmed = rawPayload.trim();
    if (trimmed.isEmpty) return null;
    final RegExpMatch? match = _pattern.firstMatch(trimmed.toUpperCase());
    return match?.group(0);
  }
}
