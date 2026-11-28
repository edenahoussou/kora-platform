// La lecture de la fiche App Store.
//
// Le jeu d'essai est la réponse réelle d'Apple pour
// `com.koraexpress.passenger`, réduite aux champs qu'on lit. Un jeu
// réécrit à la main ne vérifierait que la cohérence du code avec
// lui-même.

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:kora_app_passenger/core/update/release_catalog.dart';
import 'package:mocktail/mocktail.dart';

class _MockDio extends Mock implements Dio {}

void main() {
  late _MockDio dio;
  late AppStoreReleaseCatalog catalog;

  setUp(() {
    dio = _MockDio();
    catalog = AppStoreReleaseCatalog(
      bundleId: 'com.koraexpress.passenger',
      country: 'bj',
      client: dio,
    );
  });

  /// Fait répondre Apple avec [data].
  void stub(Object? data) {
    when(
      () => dio.get<dynamic>(
        any(),
        queryParameters: any(named: 'queryParameters'),
      ),
    ).thenAnswer(
      (_) async => Response<dynamic>(
        requestOptions: RequestOptions(path: 'lookup'),
        statusCode: 200,
        data: data,
      ),
    );
  }

  test('lit la version en ligne et l’adresse de la fiche', () async {
    stub(const {
      'resultCount': 1,
      'results': [
        {
          'version': '1.2.0',
          'trackId': 6814156848,
          'trackName': 'kora Express',
          'trackViewUrl':
              'https://apps.apple.com/bj/app/kora-express/id6814156848?uo=4',
        },
      ],
    });

    final release = await catalog.latest();

    expect(release?.version.toString(), '1.2.0');
    expect(release?.storeUrl, contains('id6814156848'));
  });

  test('interroge Apple avec le bundle et le pays', () async {
    stub(const {'resultCount': 0, 'results': <dynamic>[]});

    await catalog.latest();

    final captured = verify(
      () => dio.get<dynamic>(
        captureAny(),
        queryParameters: captureAny(named: 'queryParameters'),
      ),
    ).captured;

    expect(captured.first, contains('itunes.apple.com/lookup'));
    expect(captured.last, {
      'bundleId': 'com.koraexpress.passenger',
      'country': 'bj',
    });
  });

  test('une fiche introuvable ne dit rien', () async {
    // Application pas encore publiée, ou absente de ce pays : il n'y a
    // rien à annoncer, et surtout rien à reprocher au voyageur.
    stub(const {'resultCount': 0, 'results': <dynamic>[]});

    expect(await catalog.latest(), isNull);
  });

  test('une réponse illisible ne dit rien non plus', () async {
    for (final data in <Object?>[
      null,
      'maintenance',
      const {'results': 'rien'},
      const {
        'results': [
          {'trackViewUrl': 'https://apps.apple.com/…'},
        ],
      },
      const {
        'results': [
          {'version': 'bientôt', 'trackViewUrl': 'https://apps.apple.com/…'},
        ],
      },
      const {
        'results': [
          {'version': '1.2.0'},
        ],
      },
    ]) {
      stub(data);
      expect(await catalog.latest(), isNull, reason: '$data');
    }
  });

  test('un réseau coupé ne fait pas tomber le contrôle', () async {
    when(
      () => dio.get<dynamic>(
        any(),
        queryParameters: any(named: 'queryParameters'),
      ),
    ).thenThrow(
      DioException(
        requestOptions: RequestOptions(path: 'lookup'),
        type: DioExceptionType.connectionError,
      ),
    );

    expect(await catalog.latest(), isNull);
  });
}
