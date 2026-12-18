import 'package:equatable/equatable.dart';

/// Couche DOMAIN — vente guichet : une ville desservie par le réseau.
///
/// L'agent (ici le convoyeur agissant comme un guichet) compose n'importe
/// quel trajet : il choisit une ville de départ et une ville d'arrivée,
/// exactement comme sur l'accueil de l'app passager. La recherche se fait
/// au **nom de la ville** — le serveur explore ensuite les points d'arrêt.
class GuichetCity extends Equatable {
  const GuichetCity({
    required this.uuid,
    required this.name,
    this.region,
    this.country = 'BJ',
  });

  final String uuid;
  final String name;

  /// Précision affichée sous le nom quand deux villes se ressemblent
  /// (ex. « Dassa-Zoumè »). Facultative.
  final String? region;

  /// Code pays ISO 3166-1 alpha-2 (`BJ`, `TG`, `NE`…). Sert à détecter un
  /// trajet international : au-delà d'une frontière, le formulaire voyageur
  /// exige la pièce d'identité (cf. app passager).
  final String country;

  @override
  List<Object?> get props => <Object?>[uuid, name, region, country];
}

/// Ce que l'agent cherche : un trajet, un jour — et, pour un
/// aller-retour, le jour du retour.
class GuichetSearchCriteria extends Equatable {
  const GuichetSearchCriteria({
    this.origin,
    this.destination,
    this.date,
    this.roundTrip = false,
    this.returnDate,
  });

  final GuichetCity? origin;
  final GuichetCity? destination;
  final DateTime? date;

  /// Aller-retour : le retour part de [destination] vers [origin].
  final bool roundTrip;

  /// Jour du retour. Ignoré sur un aller simple.
  final DateTime? returnDate;

  /// Prête à lancer la recherche : deux villes distinctes, une date et,
  /// pour un aller-retour, un retour qui ne précède pas l'aller.
  bool get isComplete =>
      origin != null &&
      destination != null &&
      origin!.uuid != destination!.uuid &&
      date != null &&
      (!roundTrip || (returnDate != null && !returnDate!.isBefore(date!)));

  GuichetSearchCriteria copyWith({
    GuichetCity? origin,
    GuichetCity? destination,
    DateTime? date,
    bool? roundTrip,
    DateTime? returnDate,
    bool clearOrigin = false,
    bool clearDestination = false,
  }) {
    return GuichetSearchCriteria(
      origin: clearOrigin ? null : (origin ?? this.origin),
      destination: clearDestination ? null : (destination ?? this.destination),
      date: date ?? this.date,
      roundTrip: roundTrip ?? this.roundTrip,
      returnDate: returnDate ?? this.returnDate,
    );
  }

  @override
  List<Object?> get props => <Object?>[
    origin,
    destination,
    date,
    roundTrip,
    returnDate,
  ];
}

/// Les départs trouvés : l'aller, et le retour sur un aller-retour (vide
/// sur un aller simple).
class GuichetDepartureSearch extends Equatable {
  const GuichetDepartureSearch({
    required this.outbound,
    this.inbound = const <GuichetDeparture>[],
  });

  final List<GuichetDeparture> outbound;
  final List<GuichetDeparture> inbound;

  @override
  List<Object?> get props => <Object?>[outbound, inbound];
}

/// Un départ précis trouvé pour le trajet cherché — ce que l'agent vend.
///
/// Les décisions restent au serveur : prix, places restantes, et les
/// identifiants d'arrêts ([originStopUuid]/[destinationStopUuid]) dont la
/// suite du parcours (plan de salle, devis, réservation) a besoin.
class GuichetDeparture extends Equatable {
  const GuichetDeparture({
    required this.uuid,
    required this.lineLabel,
    required this.comfortLabel,
    required this.departsAt,
    required this.originName,
    required this.destinationName,
    required this.originStopUuid,
    required this.destinationStopUuid,
    required this.priceAmount,
    required this.currency,
    required this.seatsTotal,
    required this.seatsAvailable,
    this.arrivesAt,
    this.originCountry = 'BJ',
    this.destinationCountry = 'BJ',
  });

  final String uuid;
  final String lineLabel;

  /// Gamme de bus, affichée dans le badge doré (ex. « KORA Confort »).
  final String comfortLabel;

  final DateTime departsAt;
  final DateTime? arrivesAt;

  final String originName;
  final String destinationName;
  final String originStopUuid;
  final String destinationStopUuid;

  final int priceAmount;
  final String currency;
  final int seatsTotal;
  final int seatsAvailable;

  /// Pays ISO des deux extrémités du trajet retenu.
  final String originCountry;
  final String destinationCountry;

  bool get isSoldOut => seatsAvailable <= 0;

  /// Le trajet franchit une frontière : le formulaire voyageur bascule en
  /// mode international (pièce d'identité, nationalité, naissance).
  bool get isInternational => originCountry != destinationCountry;

  @override
  List<Object?> get props => <Object?>[
    uuid,
    lineLabel,
    comfortLabel,
    departsAt,
    arrivesAt,
    originName,
    destinationName,
    originStopUuid,
    destinationStopUuid,
    priceAmount,
    currency,
    seatsTotal,
    seatsAvailable,
    originCountry,
    destinationCountry,
  ];
}
