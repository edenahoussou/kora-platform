import 'package:equatable/equatable.dart';

/// Place d'un colis dans le flux « Colis en soute » du départ, dérivée des
/// horodatages serveur `loaded_at`/`unloaded_at` (MEZ-234) — jamais d'un
/// statut recopié en local.
enum ParcelLoadState {
  /// Pas encore chargé : à scanner au chargement.
  toLoad,

  /// Chargé en soute, pas encore déchargé.
  inHold,

  /// Déchargé à destination.
  unloaded,
}

/// Un colis tel que listé dans le manifeste colis d'un départ — miroir d'un
/// élément de `data.parcels[]` du contrat `GET /ops/parcels/departures/
/// {uuid}/manifest` (MEZ-234). La réponse ne porte volontairement aucun
/// nom, téléphone ni code de retrait.
///
/// `loadStop*`/`unloadStop*` sont les arrêts de chargement/déchargement sur
/// **ce** départ (à utiliser pour les consignes et le scan) ;
/// `originStop*`/`destinationStop*` décrivent le trajet complet du colis,
/// différent en cas de correspondance.
class ManifestParcel extends Equatable {
  const ManifestParcel({
    required this.sequence,
    required this.reference,
    required this.weightGrams,
    required this.status,
    required this.loadStopUuid,
    required this.loadStop,
    required this.unloadStopUuid,
    required this.unloadStop,
    this.originStopUuid,
    this.originStop,
    this.destinationStopUuid,
    this.destinationStop,
    this.loadedAt,
    this.unloadedAt,
    this.qrPayload,
  });

  final int sequence;
  final String reference;
  final int weightGrams;

  /// Statut métier du colis renvoyé par le serveur (`assigned`, `loaded`…),
  /// conservé tel quel : la classification d'écran repose sur
  /// [loadState], pas sur cette chaîne.
  final String status;

  final String loadStopUuid;
  final String loadStop;
  final String unloadStopUuid;
  final String unloadStop;
  final String? originStopUuid;
  final String? originStop;
  final String? destinationStopUuid;
  final String? destinationStop;
  final DateTime? loadedAt;
  final DateTime? unloadedAt;

  /// Charge utile du QR du bordereau (souvent l'URL de suivi). Jamais
  /// ouverte : seule la référence `KC-...` en est extraite (MEZ-234).
  final String? qrPayload;

  ParcelLoadState get loadState {
    if (unloadedAt != null) return ParcelLoadState.unloaded;
    if (loadedAt != null) return ParcelLoadState.inHold;
    return ParcelLoadState.toLoad;
  }

  /// Arrêt de chargement à afficher : [loadStop] quand le manifeste le porte,
  /// sinon l'origine du trajet ([originStop]) — certains manifestes ne
  /// renseignent que l'origine/la destination, pas les arrêts de ce départ.
  String get displayLoadStop =>
      loadStop.isNotEmpty ? loadStop : (originStop ?? '');

  /// Arrêt de déchargement à afficher : [unloadStop], sinon la destination du
  /// trajet ([destinationStop]).
  String get displayUnloadStop =>
      unloadStop.isNotEmpty ? unloadStop : (destinationStop ?? '');

  @override
  List<Object?> get props => <Object?>[
    sequence,
    reference,
    weightGrams,
    status,
    loadStopUuid,
    loadStop,
    unloadStopUuid,
    unloadStop,
    originStopUuid,
    originStop,
    destinationStopUuid,
    destinationStop,
    loadedAt,
    unloadedAt,
    qrPayload,
  ];
}

/// Un arrêt du départ (séquence, identifiant, nom, ville) — élément de
/// `data.stops[]`.
class ParcelStop extends Equatable {
  const ParcelStop({
    required this.sequence,
    required this.uuid,
    required this.name,
    this.city,
  });

  final int sequence;
  final String uuid;
  final String name;
  final String? city;

  @override
  List<Object?> get props => <Object?>[sequence, uuid, name, city];
}

/// Compteurs d'en-tête du manifeste colis — `data.summary`.
class ParcelManifestSummary extends Equatable {
  const ParcelManifestSummary({
    required this.parcels,
    required this.weightGrams,
    required this.loaded,
    required this.unloaded,
  });

  final int parcels;
  final int weightGrams;
  final int loaded;
  final int unloaded;

  @override
  List<Object?> get props => <Object?>[parcels, weightGrams, loaded, unloaded];
}

/// En-tête départ du manifeste colis — `data.departure`.
class ParcelManifestDeparture extends Equatable {
  const ParcelManifestDeparture({
    required this.uuid,
    required this.lineCode,
    required this.lineName,
    required this.status,
    this.busRegistration,
    this.departureDate,
    this.departureTime,
    this.originStop,
    this.destinationStop,
  });

  final String uuid;
  final String lineCode;
  final String lineName;
  final String status;
  final String? busRegistration;
  final String? departureDate;
  final String? departureTime;
  final String? originStop;
  final String? destinationStop;

  @override
  List<Object?> get props => <Object?>[
    uuid,
    lineCode,
    lineName,
    status,
    busRegistration,
    departureDate,
    departureTime,
    originStop,
    destinationStop,
  ];
}

/// Manifeste colis complet d'un départ : en-tête, arrêts, compteurs et
/// liste des colis. `version` est la version renvoyée par le serveur
/// (`data.version`), conservée pour le cache et un futur contrôle de
/// péremption. [fetchedAt] est l'instant du dernier chargement réussi
/// (`null` quand l'objet vient d'être construit depuis le réseau).
class ParcelManifest extends Equatable {
  const ParcelManifest({
    required this.departure,
    required this.stops,
    required this.summary,
    required this.parcels,
    this.version,
    this.generatedAt,
    this.fetchedAt,
    this.isFromCache = false,
  });

  final ParcelManifestDeparture departure;
  final List<ParcelStop> stops;
  final ParcelManifestSummary summary;
  final List<ManifestParcel> parcels;
  final String? version;
  final DateTime? generatedAt;
  final DateTime? fetchedAt;

  /// `true` si ce manifeste a été servi depuis le cache local (réseau
  /// injoignable) — l'écran l'affiche comme « données hors ligne ». Mis à
  /// `false` après chaque chargement en ligne réussi (voir
  /// `ParcelRepositoryImpl.loadManifest`).
  final bool isFromCache;

  ParcelManifest copyWith({DateTime? fetchedAt, bool? isFromCache}) =>
      ParcelManifest(
        departure: departure,
        stops: stops,
        summary: summary,
        parcels: parcels,
        version: version,
        generatedAt: generatedAt,
        fetchedAt: fetchedAt ?? this.fetchedAt,
        isFromCache: isFromCache ?? this.isFromCache,
      );

  @override
  List<Object?> get props => <Object?>[
    departure,
    stops,
    summary,
    parcels,
    version,
    generatedAt,
    fetchedAt,
    isFromCache,
  ];
}
