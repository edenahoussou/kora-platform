/// Interface d'accès au scanner de code-barres/QR du terminal.
///
/// Deux implémentations : [MockBarcodeScanner] (données de test, utilisée
/// par défaut) et [P501BarcodeScanner] (SDK natif via MethodChannel) — voir
/// document.md § Adaptateurs P501 pour le mécanisme de switch.
abstract interface class BarcodeScanner {
  /// Légende affichée sous le viseur caméra par défaut (flux embarquement).
  static const String defaultCaption = 'Cadrez le QR code du billet';

  /// Déclenche un scan et retourne le contenu décodé.
  ///
  /// [caption] : légende affichée sous le viseur en mode caméra téléphone
  /// (ex. « Cadrez le QR code du bordereau » pour le scan colis) ; ignorée
  /// par le scanner matériel P501 et le mock.
  ///
  /// Lève une [ScannerException] (`core/exceptions`) si le scan échoue, est
  /// annulé par l'utilisateur, ou si le SDK matériel renvoie une erreur.
  Future<String> scan({String caption = defaultCaption});
}
