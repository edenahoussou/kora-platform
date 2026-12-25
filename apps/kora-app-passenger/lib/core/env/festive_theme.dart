/// Activation de l'habillage saisonnier « Fêtes de fin d'année » (MEZ-236,
/// concept « En route vers 2027 »).
///
/// Aujourd'hui l'activation est un **drapeau de build**, pour prévisualiser
/// la décoration sur l'appareil :
///
/// ```bash
/// flutter run -t lib/main_staging.dart --dart-define=FESTIVE_THEME=true
/// ```
///
/// La décision produit est un **réglage admin** saisonnier (cf. ticket) :
/// quand l'API l'exposera, [isActive] lira ce réglage (avec une plage de
/// dates) à la place — rien d'autre dans l'app n'a besoin de changer, les
/// écrans consomment déjà [isActive].
class FestiveTheme {
  const FestiveTheme._();

  /// `true` quand l'habillage festif doit s'afficher.
  ///
  /// TODO(MEZ-236): remplacer la lecture du `--dart-define` par le réglage
  /// admin saisonnier (drapeau + plage de dates) une fois l'endpoint publié.
  static const bool isActive = bool.fromEnvironment('FESTIVE_THEME');
}
