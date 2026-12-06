// La lecture des corridors Colis.
//
// Le jeu d'essai reprend la forme que `ParcelController::corridors`
// construit à la main : trois clés par corridor, et rien d'autre. Le
// serveur n'a pas de ressource dédiée pour cette réponse, donc tout ce
// qu'on lit ici est tout ce qui existe.

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:kora_app_passenger/core/constants/api_constants.dart';
import 'package:kora_app_passenger/core/error/failures.dart';
import 'package:kora_app_passenger/features/colis/data/datasources/colis_remote_data_source.dart';
import 'package:kora_app_passenger/features/colis/data/repositories/colis_repository_impl.dart';
import 'package:kora_app_passenger/features/colis/domain/entities/colis_corridor.dart';
import 'package:mocktail/mocktail.dart';

class _MockDio extends Mock implements Dio {}

/// Deux corridors depuis Cotonou, dont deux hubs dans la même ville.
const _response = {
  'data': [
    {
      'uuid': 'corridor-cotonou-parakou',
      'origin': {
        'uuid': 'hub-dantokpa',
        'city': 'Cotonou',
        'name': 'Gare de Dantokpa',
      },
      'destination': {
        'uuid': 'hub-parakou',
        'city': 'Parakou',
        'name': 'Gare routière',
      },
    },
    {
      'uuid': 'corridor-godomey-lome',
      'origin': {
        'uuid': 'hub-godomey',
        'city': 'Cotonou',
        'name': 'Gare de Godomey',
      },
      'destination': {
        'uuid': 'hub-lome',
        'city': 'Lomé',
        'name': 'Agence Poste',
      },
    },
  ],
};

void main() {
  late _MockDio dio;
  late ColisRemoteDataSourceImpl remote;
  late ColisRepositoryImpl repository;

  setUp(() {
    dio = _MockDio();
    remote = ColisRemoteDataSourceImpl(dio);
    repository = ColisRepositoryImpl(remote);
  });

  void stub(Object? data) {
    when(() => dio.get<dynamic>(any())).thenAnswer(
      (_) async => Response<dynamic>(
        requestOptions: RequestOptions(path: ApiConstants.parcelCorridors),
        statusCode: 200,
        data: data,
      ),
    );
  }

  group('lecture', () {
    test('lit les corridors et leurs deux hubs', () async {
      stub(_response);

      final corridors = await remote.corridors();

      expect(corridors, hasLength(2));
      expect(corridors.first.uuid, 'corridor-cotonou-parakou');
      expect(corridors.first.origin.city, 'Cotonou');
      expect(corridors.first.origin.name, 'Gare de Dantokpa');
      expect(corridors.first.destination.city, 'Parakou');
    });

    test('interroge la route publique des corridors', () async {
      stub(const {'data': <dynamic>[]});

      await remote.corridors();

      final path = verify(() => dio.get<dynamic>(captureAny())).captured.single;
      expect(path, ApiConstants.parcelCorridors);
    });

    test('un corridor sans identifiant est écarté', () async {
      // Ni le devis ni le pré-enregistrement n'accepteraient son `uuid`
      // vide : mieux vaut l'écarter ici que d'échouer deux écrans plus
      // loin, une fois le poids saisi.
      stub(const {
        'data': [
          {
            'uuid': '',
            'origin': {'uuid': 'hub-a', 'city': 'Cotonou', 'name': 'A'},
            'destination': {'uuid': 'hub-b', 'city': 'Lomé', 'name': 'B'},
          },
          {
            'uuid': 'corridor-valide',
            'origin': {'uuid': 'hub-a', 'city': 'Cotonou', 'name': 'A'},
            'destination': {'uuid': 'hub-b', 'city': 'Lomé', 'name': 'B'},
          },
        ],
      });

      final corridors = await remote.corridors();

      expect(corridors.map((corridor) => corridor.uuid), ['corridor-valide']);
    });

    test('un hub sans ville est écarté avec son corridor', () async {
      stub(const {
        'data': [
          {
            'uuid': 'corridor-sans-ville',
            'origin': {'uuid': 'hub-a', 'city': '', 'name': 'A'},
            'destination': {'uuid': 'hub-b', 'city': 'Lomé', 'name': 'B'},
          },
        ],
      });

      expect(await remote.corridors(), isEmpty);
    });

    test('un hub sans nom garde sa ville pour libellé', () async {
      stub(const {
        'data': [
          {
            'uuid': 'corridor-sans-nom',
            'origin': {'uuid': 'hub-a', 'city': 'Cotonou', 'name': ''},
            'destination': {'uuid': 'hub-b', 'city': 'Lomé', 'name': 'B'},
          },
        ],
      });

      final corridor = (await remote.corridors()).single;

      // « Cotonou · » n'apprendrait rien et se lirait comme un bug.
      expect(corridor.origin.label, 'Cotonou');
      expect(corridor.destination.label, 'Lomé · B');
    });

    test('un réseau vide ne lève pas', () async {
      // C'est l'état de staging aujourd'hui : la route répond, sans
      // aucun corridor ouvert.
      stub(const {'data': <dynamic>[]});

      expect(await remote.corridors(), isEmpty);
    });
  });

  group('ce que le domaine en déduit', () {
    test('les villes de départ, sans doublon', () async {
      stub(_response);
      final corridors = await remote.corridors();

      // Cotonou porte deux hubs : elle n'apparaît qu'une fois.
      expect(corridors.originCities, ['Cotonou']);
    });

    test('les destinations viennent des corridors, pas des villes', () async {
      // Un produit cartésien des villes inventerait des liaisons que le
      // serveur ne dessert pas.
      stub(_response);
      final corridors = await remote.corridors();

      expect(corridors.destinationCitiesFrom('Cotonou'), ['Parakou', 'Lomé']);
      expect(corridors.destinationCitiesFrom('Parakou'), isEmpty);
    });

    test('les hubs de départ d’une ville', () async {
      stub(_response);
      final corridors = await remote.corridors();

      expect(corridors.originHubsIn('Cotonou').map((hub) => hub.name), [
        'Gare de Dantokpa',
        'Gare de Godomey',
      ]);
    });

    test(
      'le corridor entre deux hubs porte l’uuid attendu par le devis',
      () async {
        stub(_response);
        final corridors = await remote.corridors();

        expect(
          corridors.between('hub-dantokpa', 'hub-parakou')?.uuid,
          'corridor-cotonou-parakou',
        );
        // Deux hubs qu'aucun corridor ne relie : rien, et surtout pas une
        // substitution de hub.
        expect(corridors.between('hub-dantokpa', 'hub-lome'), isNull);
      },
    );
  });

  group('échecs', () {
    test('une coupure réseau devient une NetworkFailure', () async {
      when(() => dio.get<dynamic>(any())).thenThrow(
        DioException(
          requestOptions: RequestOptions(path: ApiConstants.parcelCorridors),
          type: DioExceptionType.connectionError,
        ),
      );

      final result = await repository.corridors();

      expect(
        result.fold((failure) => failure, (_) => null),
        isA<NetworkFailure>(),
      );
    });

    test('une panne serveur devient une ServerFailure', () async {
      when(() => dio.get<dynamic>(any())).thenThrow(
        DioException(
          requestOptions: RequestOptions(path: ApiConstants.parcelCorridors),
          // Sans ce type, Dio range l'erreur dans `unknown`, que le
          // mapper traite — à juste titre — comme une panne réseau.
          type: DioExceptionType.badResponse,
          response: Response<dynamic>(
            requestOptions: RequestOptions(path: ApiConstants.parcelCorridors),
            statusCode: 503,
          ),
        ),
      );

      final result = await repository.corridors();

      expect(
        result.fold((failure) => failure, (_) => null),
        isA<ServerFailure>(),
      );
    });

    test('le dépôt rend les corridors quand tout va bien', () async {
      stub(_response);

      final result = await repository.corridors();

      expect(result.fold((_) => null, (corridors) => corridors.length), 2);
    });
  });

  group('coordonnées du comptoir', () {
    test('lit le libellé, l’adresse, le téléphone et les horaires', () async {
      stub(const {
        'data': [
          {
            'uuid': 'corridor-1',
            'origin': {
              'uuid': 'hub-dantokpa',
              'city': 'Cotonou',
              'name': 'Guichet Dantokpa',
              'counter_label': 'Guichet Dantokpa',
              'address': 'Rue 12.045, Dantokpa',
              'phone': '+229 97 00 00 01',
              'hours': {'weekday': '08h00 – 19h00', 'weekend': '09h00 – 14h00'},
            },
            'destination': {
              'uuid': 'hub-parakou',
              'city': 'Parakou',
              'name': 'Gare centrale',
            },
          },
        ],
      });

      final origin = (await remote.corridors()).single.origin;

      expect(origin.counterLabel, 'Guichet Dantokpa');
      expect(origin.address, 'Rue 12.045, Dantokpa');
      expect(origin.phone, '+229 97 00 00 01');
      expect(origin.hoursWeekday, '08h00 – 19h00');
      expect(origin.hoursWeekend, '09h00 – 14h00');
    });

    test('un hub non renseigné ne rend aucune coordonnée', () async {
      // Tous ces champs sont facultatifs : le serveur les rend nuls
      // tant que l'exploitation n'a pas saisi le hub. L'écran doit
      // alors masquer ses blocs, pas afficher du vide.
      stub(const {
        'data': [
          {
            'uuid': 'corridor-1',
            'origin': {
              'uuid': 'hub-a',
              'city': 'Cotonou',
              'name': 'Cotonou',
              'counter_label': null,
              'address': null,
              'phone': null,
              'hours': {'weekday': null, 'weekend': null},
            },
            'destination': {
              'uuid': 'hub-b',
              'city': 'Parakou',
              'name': 'Parakou',
            },
          },
        ],
      });

      final origin = (await remote.corridors()).single.origin;

      expect(origin.counterLabel, isNull);
      expect(origin.address, isNull);
      expect(origin.phone, isNull);
      expect(origin.hoursWeekday, isNull);
      // Le libellé retombe sur la seule ville quand le nom la répète.
      expect(origin.label, 'Cotonou');
    });
  });
}
