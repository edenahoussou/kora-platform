/// La référence logistique d'un colis, telle que le serveur la forme.
///
/// `KC-AAAAMMJJ-NNNNN`, et la route publique de suivi n'accepte que
/// cette forme exacte (`where('reference', 'KC-[0-9]{8}-[0-9]{5}')`).
/// Tout ce qui s'en écarte reçoit un 404 : mieux vaut le dire avant
/// l'appel que de laisser croire à une panne de réseau.
abstract final class ColisReference {
  /// La forme exigée par la route publique.
  static final RegExp pattern = RegExp(r'KC-\d{8}-\d{5}');

  /// La référence trouvée dans ce que la caméra a lu, ou `null`.
  ///
  /// Le QR d'une étiquette porte **l'URL de suivi public**, pas la
  /// référence nue : `…/api/v1/parcels/tracking/KC-20261206-00042`. Une
  /// référence recopiée à la main arrive nue, et parfois en minuscules
  /// ou entourée d'espaces. Les deux doivent marcher — un voyageur au
  /// guichet ne sait pas, et n'a pas à savoir, ce que son QR contient.
  ///
  /// Un lien de partage (`…/parcels/shared/<jeton>`) ne porte aucune
  /// référence : il est volontairement opaque, et rend `null`.
  static String? fromScan(String raw) {
    final match = pattern.firstMatch(raw.trim().toUpperCase());

    return match?.group(0);
  }
}
