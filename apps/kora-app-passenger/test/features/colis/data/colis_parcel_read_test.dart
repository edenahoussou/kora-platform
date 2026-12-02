// La relecture d'un colis déposé : `GET parcels/{uuid}`.
//
// C'est la route qui rend la main après le guichet. Le jeu d'essai
// reprend la forme de `ParcelResource`, dont on ne lit qu'une poignée
// de champs : l'identité du dossier, son état, son poids et son devis.

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:kora_app_passenger/core/constants/api_constants.dart';
import 'package:kora_app_passenger/features/colis/data/datasources/colis_remote_data_source.dart';
import 'package:kora_app_passenger/features/colis/data/repositories/colis_repository_impl.dart';
import 'package:kora_app_passenger/features/colis/presentation/bloc/colis_draft_cubit.dart';
import 'package:mocktail/mocktail.dart';

class _MockDio extends Mock implements Dio {}

const _uuid = 'parcel-7f3a';

/// Un colis pesé au guichet : la balance a trouvé 400 g de plus que la
/// déclaration, et le serveur a arrêté le devis sur ce poids-là.
const _weighed = {
  'data': {
    'uuid': _uuid,
    'reference': null,
    'tracking_url': null,
    'status': 'weighed',
    'weight_grams': 5400,
    'declared_grams': 5000,
    'inspection_state': 'accepted',
    'expires_at': '2026-12-03T18:00:00+00:00',
    'quote': {
      'uuid': 'charge-1',
      'net': 1271,
      'tax': 229,
      'total': 1500,
      'currency': 'XOF',
    },
  },
};

/// Le même dossier avant le passage au guichet : aucun devis, et le
/// poids n'est encore que le déclaratif.
const _preregistered = {
  'data': {
    'uuid': _uuid,
    'status': 'preregistered',
    'weight_grams': 5000,
    'declared_grams': 5000,
    'inspection_state': 'pending_inspection',
    'expires_at': '2026-12-03T18:00:00+00:00',
    'quote': null,
  },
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
        requestOptions: RequestOptions(path: ApiConstants.parcel(_uuid)),
        statusCode: 200,
        data: data,
      ),
    );
  }

  group('lecture', () {
    test('interroge le colis par son identifiant', () async {
      stub(_preregistered);

      await remote.parcel(_uuid);

      final path = verify(() => dio.get<dynamic>(captureAny())).captured.single;
      expect(path, '/api/v1/parcels/$_uuid');
    });

    test('lit le poids constaté et le devis arrêté', () async {
      stub(_weighed);

      final parcel = await remote.parcel(_uuid);

      expect(parcel.isWeighed, isTrue);
      expect(parcel.weightGrams, 5400);
      expect(parcel.declaredGrams, 5000);
      expect(parcel.hasWeightGap, isTrue);
      expect(parcel.quote?.total, 1500);
      expect(parcel.quote?.net, 1271);
      expect(parcel.quote?.tax, 229);
    });

    test('un devis porté par un colis n’est jamais estimatif', () async {
      // `POST parcels/quote` marque `estimated`; le bloc d'un colis
      // pesé ne le porte pas, et son absence vaut « ferme ».
      stub(_weighed);

      expect((await remote.parcel(_uuid)).quote?.estimated, isFalse);
    });

    test('avant la pesée, ni devis ni état pesé', () async {
      stub(_preregistered);

      final parcel = await remote.parcel(_uuid);

      expect(parcel.isPreregistered, isTrue);
      expect(parcel.isWeighed, isFalse);
      expect(parcel.quote, isNull);
    });

    test('une balance qui confirme la déclaration a quand même pesé', () async {
      // L'état du serveur fait foi : comparer les deux poids dirait le
      // contraire, et le voyageur resterait bloqué sur « en attente ».
      stub(const {
        'data': {
          'uuid': _uuid,
          'status': 'weighed',
          'weight_grams': 5000,
          'declared_grams': 5000,
          'inspection_state': 'accepted',
          'quote': {'total': 1500, 'net': 1271, 'tax': 229},
        },
      });

      final parcel = await remote.parcel(_uuid);

      expect(parcel.isWeighed, isTrue);
      expect(parcel.hasWeightGap, isFalse);
    });

    test('une réponse sans identifiant est refusée', () async {
      stub(const {'data': <String, dynamic>{}});

      expect(() => remote.parcel(_uuid), throwsA(isA<FormatException>()));
    });

    test('une panne réseau devient un échec métier', () async {
      when(() => dio.get<dynamic>(any())).thenThrow(
        DioException(
          requestOptions: RequestOptions(path: ApiConstants.parcel(_uuid)),
          type: DioExceptionType.connectionTimeout,
        ),
      );

      expect((await repository.parcel(_uuid)).isLeft(), isTrue);
    });
  });

  group('reprise du brouillon', () {
    test('le brouillon reprend le poids et le montant du serveur', () async {
      stub(_weighed);
      final parcel = await remote.parcel(_uuid);
      final drafts = ColisDraftCubit();

      drafts.resume(parcel);

      expect(drafts.state.stage, ColisDraftStage.weighed);
      expect(drafts.state.parcelUuid, _uuid);
      expect(drafts.state.certifiedWeightKg, 5.4);
      // Le montant du serveur l'emporte sur la grille locale : c'est
      // lui qui sera encaissé.
      expect(drafts.state.total, 1500);
      expect(drafts.state.settledQuote?.tax, 229);
    });

    test('sans pesée, le brouillon reste au pré-enregistrement', () async {
      stub(_preregistered);
      final parcel = await remote.parcel(_uuid);
      final drafts = ColisDraftCubit();

      drafts.resume(parcel);

      expect(drafts.state.stage, ColisDraftStage.preregistered);
      expect(drafts.state.certifiedWeightKg, isNull);
      expect(drafts.state.settledQuote, isNull);
    });
  });
}
