/// Statut d'un colis renvoyé par le serveur après un scan accepté — champ
/// `status` de la réponse `POST /ops/parcels/departures/{uuid}/scan` et des
/// résultats de lot (MEZ-234). Valeurs du contrat :
///
/// - `loaded` : chargé en soute, bus pas encore parti ;
/// - `in_transit` : bus parti ou à une correspondance ;
/// - `arrived` : arrivé à l'arrêt final ;
/// - `return_arrived` : arrivé à l'arrêt final d'un retour.
///
/// `fromValue` retombe sur [unknown] pour toute valeur non prévue, sans
/// jamais lever — un statut inconnu s'affiche tel quel plutôt que de casser
/// la lecture d'une réponse par ailleurs valide.
enum ParcelScanStatus {
  loaded,
  inTransit,
  arrived,
  returnArrived,
  unknown;

  bool get isConclusive => this != ParcelScanStatus.unknown;

  String get label => switch (this) {
    ParcelScanStatus.loaded => 'Chargé',
    ParcelScanStatus.inTransit => 'En transit',
    ParcelScanStatus.arrived => 'Arrivé',
    ParcelScanStatus.returnArrived => 'Retour arrivé',
    ParcelScanStatus.unknown => 'Statut inconnu',
  };

  static ParcelScanStatus fromValue(String? value) => switch (value) {
    'loaded' => ParcelScanStatus.loaded,
    'in_transit' => ParcelScanStatus.inTransit,
    'arrived' => ParcelScanStatus.arrived,
    'return_arrived' => ParcelScanStatus.returnArrived,
    _ => ParcelScanStatus.unknown,
  };
}
