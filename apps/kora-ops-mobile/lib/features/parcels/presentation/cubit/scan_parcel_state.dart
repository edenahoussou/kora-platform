part of 'scan_parcel_cubit.dart';

enum ScanParcelStatus {
  /// En attente d'un scan.
  idle,

  /// Lecteur ouvert / envoi en cours.
  scanning,

  /// Un résultat est disponible — [ScanParcelState.outcome],
  /// [ScanParcelState.refusalMessage] ou [ScanParcelState.errorMessage].
  result,
}

/// État de l'écran de scan colis. Exactement l'une des trois issues est
/// renseignée quand [status] vaut `result`.
class ScanParcelState extends Equatable {
  const ScanParcelState({
    this.status = ScanParcelStatus.idle,
    this.outcome,
    this.refusalMessage,
    this.errorMessage,
  });

  final ScanParcelStatus status;

  /// Résultat de l'enregistrement (serveur ou file hors ligne).
  final ParcelScanOutcome? outcome;

  /// QR refusé localement (billet / étranger), sans appel réseau.
  final String? refusalMessage;

  /// Échec du lecteur (matériel, caméra, annulation).
  final String? errorMessage;

  bool get isScanning => status == ScanParcelStatus.scanning;

  @override
  List<Object?> get props => <Object?>[
    status,
    outcome,
    refusalMessage,
    errorMessage,
  ];
}
