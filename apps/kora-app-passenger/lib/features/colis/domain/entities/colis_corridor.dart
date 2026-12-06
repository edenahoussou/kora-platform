import 'package:equatable/equatable.dart';

/// Couche DOMAIN : un hub, tel que l'API Colis le nomme dans un corridor.
///
/// Le contrat porte désormais de quoi se rendre au comptoir : son
/// libellé, son adresse, son téléphone et ses horaires. Tous sont
/// **facultatifs** — l'exploitation les saisit hub par hub, et un hub
/// mal renseigné en rend simplement moins. Les écrans n'affichent donc
/// que ce qui arrive : une adresse inventée enverrait quelqu'un devant
/// une porte fermée.
class ColisHubRef extends Equatable {
  const ColisHubRef({
    required this.uuid,
    required this.city,
    required this.name,
    this.counterLabel,
    this.address,
    this.phone,
    this.hoursWeekday,
    this.hoursWeekend,
  });

  final String uuid;

  /// La ville desservie : c'est elle que le voyageur cherche d'abord.
  final String city;

  /// Le nom affiché du hub : le libellé de comptoir quand il existe,
  /// sinon le nom de l'arrêt. C'est le serveur qui arbitre, et c'est ce
  /// nom qui distingue deux hubs d'une même ville.
  final String name;

  /// Le libellé de comptoir brut, quand l'exploitation l'a saisi.
  final String? counterLabel;

  /// L'adresse où l'on se rend, telle qu'on la dirait à un taxi.
  final String? address;

  /// La ligne directe du guichet, pour appeler avant de se déplacer.
  final String? phone;

  /// Les heures d'ouverture, en semaine et le week-end.
  final String? hoursWeekday;
  final String? hoursWeekend;

  /// « Cotonou · Gare de Dantokpa », comme l'écrivent les maquettes.
  String get label => name.isEmpty || name == city ? city : '$city · $name';

  @override
  List<Object?> get props => [
    uuid,
    city,
    name,
    counterLabel,
    address,
    phone,
    hoursWeekday,
    hoursWeekend,
  ];
}

/// Couche DOMAIN : une liaison ouverte entre deux hubs.
///
/// **C'est le serveur qui décide ce qui est desservi.** Il ne publie que
/// les corridors actifs dont les deux hubs sont ouverts et non archivés,
/// puis retire ceux qu'aucun départ ne peut honorer. L'app n'a donc
/// aucune table de liaisons à tenir, et surtout aucune substitution de
/// hub à inventer : proposer une liaison que le serveur ignore ferait
/// venir quelqu'un au guichet pour rien.
///
/// Ce que le corridor **ne porte pas** : aucun prix — il vient de
/// `POST parcels/quote`, calculé sur le poids —, et aucun détail de hub
/// au-delà de la ville et du nom.
class ColisCorridor extends Equatable {
  const ColisCorridor({
    required this.uuid,
    required this.origin,
    required this.destination,
  });

  final String uuid;
  final ColisHubRef origin;
  final ColisHubRef destination;

  @override
  List<Object?> get props => [uuid, origin, destination];
}

/// Ce que l'app lit dans la liste des corridors, sans la parcourir à
/// chaque écran.
extension ColisCorridorList on List<ColisCorridor> {
  /// Les villes d'où l'on peut expédier, sans doublon et dans l'ordre du
  /// serveur.
  ///
  /// Une ville à deux hubs n'apparaît qu'une fois : le choix du hub vient
  /// après celui de la ville, comme sur les maquettes.
  List<String> get originCities {
    final cities = <String>[];
    for (final corridor in this) {
      if (!cities.contains(corridor.origin.city)) {
        cities.add(corridor.origin.city);
      }
    }
    return cities;
  }

  /// Les villes atteignables depuis [city].
  ///
  /// Dérivées des corridors, jamais d'un produit cartésien de villes :
  /// Cotonou dessert peut-être Parakou sans desservir Lomé, et c'est
  /// précisément ce que le corridor dit.
  List<String> destinationCitiesFrom(String city) {
    final cities = <String>[];
    for (final corridor in this) {
      if (corridor.origin.city != city) continue;
      if (!cities.contains(corridor.destination.city)) {
        cities.add(corridor.destination.city);
      }
    }
    return cities;
  }

  /// Les hubs de départ proposés dans [city].
  List<ColisHubRef> originHubsIn(String city) {
    final hubs = <ColisHubRef>[];
    for (final corridor in this) {
      if (corridor.origin.city != city) continue;
      if (!hubs.any((hub) => hub.uuid == corridor.origin.uuid)) {
        hubs.add(corridor.origin);
      }
    }
    return hubs;
  }

  /// Les hubs d'arrivée proposés dans [city], pour un départ depuis
  /// [from].
  ///
  /// Le départ compte : deux gares d'une même ville d'arrivée ne sont
  /// pas forcément desservies depuis le même point de départ.
  List<ColisHubRef> destinationHubsIn(String city, {required String from}) {
    final hubs = <ColisHubRef>[];
    for (final corridor in this) {
      if (corridor.destination.city != city) continue;
      if (from.isNotEmpty && corridor.origin.city != from) continue;
      if (!hubs.any((hub) => hub.uuid == corridor.destination.uuid)) {
        hubs.add(corridor.destination);
      }
    }
    return hubs;
  }

  /// Le corridor qui relie ces deux hubs, ou `null` s'il n'existe pas.
  ///
  /// C'est son `uuid` qu'attendent le devis et le pré-enregistrement :
  /// aucun des deux ne se contente d'un couple de villes.
  ColisCorridor? between(String originHubUuid, String destinationHubUuid) {
    for (final corridor in this) {
      if (corridor.origin.uuid == originHubUuid &&
          corridor.destination.uuid == destinationHubUuid) {
        return corridor;
      }
    }
    return null;
  }
}
