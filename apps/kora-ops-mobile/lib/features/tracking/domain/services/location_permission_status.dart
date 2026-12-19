/// Résultat d'une vérification/demande de permission de localisation —
/// abstraction au-dessus de `geolocator`'s `LocationPermission` (voir
/// `GeolocatorLocationProvider`), pour que le reste du code ne dépende
/// jamais du package directement (même principe que `BarcodeScanner`/
/// `ThermalPrinter` pour le matériel P501).
enum LocationPermissionStatus {
  /// Localisation précise autorisée « tout le temps ». N'est plus requise
  /// pour le suivi (voir [allowsTracking]) depuis le passage en service
  /// premier plan seul (décision 2026-12-19, publication Play Store) ;
  /// conservée car iOS/certains flux peuvent encore l'accorder.
  grantedAlways,

  /// Autorisée « pendant l'utilisation de l'application ». **Suffisant**
  /// pour démarrer le suivi : le service premier plan `location` continue
  /// à mesurer la position écran verrouillé / app en arrière-plan tant que
  /// le trajet est actif, sans `ACCESS_BACKGROUND_LOCATION`.
  grantedWhileInUse,

  denied,

  /// Android : refusée de façon permanente, la boîte de dialogue système
  /// ne se réaffichera plus — seul un passage par les réglages de l'app
  /// peut corriger (voir `TrackingAvailability.correctiveAction`).
  deniedForever;

  /// Le suivi peut démarrer dès que la localisation est accordée au moins
  /// « pendant l'utilisation » : le reste du trajet est couvert par le
  /// service premier plan, pas par une permission d'arrière-plan.
  bool get allowsTracking =>
      this == LocationPermissionStatus.grantedAlways ||
      this == LocationPermissionStatus.grantedWhileInUse;
}
