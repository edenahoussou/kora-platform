/// Sens d'un scan de colis en soute — miroir du champ `direction` du
/// contrat `POST /ops/parcels/departures/{uuid}/scan` (MEZ-234). Les noms
/// d'enum Dart correspondent exactement aux valeurs du contrat
/// (`.name` == valeur JSON), pas de table de correspondance à maintenir.
enum ParcelScanDirection {
  /// Chargement en soute à l'arrêt d'origine du tronçon.
  load,

  /// Déchargement à l'arrêt de destination du tronçon.
  unload;

  String get label => switch (this) {
    ParcelScanDirection.load => 'Chargement',
    ParcelScanDirection.unload => 'Déchargement',
  };

  static ParcelScanDirection fromValue(String? value) =>
      ParcelScanDirection.values.firstWhere(
        (ParcelScanDirection d) => d.name == value,
        orElse: () => ParcelScanDirection.load,
      );
}
