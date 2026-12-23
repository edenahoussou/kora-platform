part of 'parcels_cubit.dart';

enum ParcelsStatus { noDepart, loading, success, error }

/// État de l'écran « Colis en soute ». [manifest] est `null` tant qu'aucun
/// chargement n'a réussi (premier affichage, ou erreur avant tout cache).
class ParcelsState extends Equatable {
  const ParcelsState({
    this.status = ParcelsStatus.noDepart,
    this.manifest,
    this.pendingCount = 0,
    this.errorMessage,
  });

  final ParcelsStatus status;
  final ParcelManifest? manifest;

  /// Scans colis de ce départ encore en attente de synchronisation — badge
  /// informatif, alimenté par `ParcelRepository.pendingCount`.
  final int pendingCount;

  final String? errorMessage;

  /// Colis à charger (pas encore scannés au chargement), triés par séquence.
  List<ManifestParcel> get toLoad => _byState(ParcelLoadState.toLoad);

  /// Colis actuellement en soute (chargés, pas encore déchargés).
  List<ManifestParcel> get inHold => _byState(ParcelLoadState.inHold);

  /// Colis déjà déchargés à leur arrêt.
  List<ManifestParcel> get unloaded => _byState(ParcelLoadState.unloaded);

  List<ManifestParcel> _byState(ParcelLoadState loadState) {
    final List<ManifestParcel> list =
        (manifest?.parcels ?? const <ManifestParcel>[])
            .where((ManifestParcel p) => p.loadState == loadState)
            .toList()
          ..sort(
            (ManifestParcel a, ManifestParcel b) =>
                a.sequence.compareTo(b.sequence),
          );
    return list;
  }

  /// Manifeste servi depuis le cache local (réseau injoignable).
  bool get isFromCache => manifest?.isFromCache ?? false;

  /// Un manifeste est affichable (succès, ou erreur mais un cache a été
  /// servi lors d'un chargement précédent).
  bool get hasManifest => manifest != null;

  ParcelsState copyWith({
    ParcelsStatus? status,
    ParcelManifest? manifest,
    int? pendingCount,
    String? errorMessage,
  }) {
    return ParcelsState(
      status: status ?? this.status,
      manifest: manifest ?? this.manifest,
      pendingCount: pendingCount ?? this.pendingCount,
      // Passé directement (pas de `??`) : `null` efface le message au
      // chargement suivant, comme `ManifesteState`.
      errorMessage: errorMessage,
    );
  }

  @override
  List<Object?> get props => <Object?>[
    status,
    manifest,
    pendingCount,
    errorMessage,
  ];
}
