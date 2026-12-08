/// Ce qu'on vérifie d'une réponse HTTP censée porter un PDF.
///
/// Les billets et les colis téléchargent tous deux un document officiel
/// généré par le backend : même contrôle d'entête, même lecture du nom
/// de fichier. La règle vit ici pour qu'un correctif sur l'un profite à
/// l'autre.
abstract final class PdfResponse {
  /// Un PDF commence par `%PDF-`.
  ///
  /// Un proxy, une page d'erreur HTML servie en 200 : sans cette
  /// vérification, le voyageur enregistrerait un fichier qui ne s'ouvre
  /// pas, et le croirait valable.
  static bool isPdf(List<int> bytes) =>
      bytes.length > 4 &&
      bytes[0] == 0x25 &&
      bytes[1] == 0x50 &&
      bytes[2] == 0x44 &&
      bytes[3] == 0x46 &&
      bytes[4] == 0x2D;

  /// Le nom de fichier d'un en-tête `Content-Disposition`.
  ///
  /// `filename*=UTF-8''…` (RFC 5987) l'emporte quand il est présent :
  /// c'est lui qui porte les accents. `filename="…"` sert de repli.
  static String? fileNameOf(String? header) {
    if (header == null || header.isEmpty) return null;

    final extended = RegExp(
      r"filename\*\s*=\s*[^']*'[^']*'([^;]+)",
      caseSensitive: false,
    ).firstMatch(header);
    if (extended != null) {
      try {
        final decoded = Uri.decodeComponent(extended.group(1)!.trim());
        if (decoded.isNotEmpty) return decoded;
      } on ArgumentError {
        // Encodage invalide : on retombe sur `filename=`.
      }
    }

    final plain = RegExp(
      r'filename\s*=\s*("([^"]*)"|[^;]+)',
      caseSensitive: false,
    ).firstMatch(header);
    final value = (plain?.group(2) ?? plain?.group(1))?.trim();

    return value == null || value.isEmpty ? null : value;
  }

  /// Le nom du serveur, gardé autant que possible, mais sans rien qui
  /// puisse désigner un autre dossier : ni séparateur, ni `..`, ni
  /// caractère refusé par Android ou iOS.
  static String safeFileName(String? raw, {required String fallback}) {
    final base = (raw ?? '').split(RegExp(r'[/\\]')).last.trim();
    final cleaned = base
        .replaceAll(RegExp(r'[\x00-\x1F<>:"|?*]'), '_')
        .replaceAll(RegExp(r'^\.+'), '');

    if (cleaned.isEmpty) return fallback;

    return cleaned.toLowerCase().endsWith('.pdf') ? cleaned : '$cleaned.pdf';
  }
}
