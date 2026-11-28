// La lecture de la fiche App Store.
//
// Le jeu d'essai est la réponse réelle d'Apple pour
// `com.koraexpress.passenger`, réduite aux champs qu'on lit. Un jeu
// réécrit à la main ne vérifierait que la cohérence du code avec
// lui-même.

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:kora_app_passenger/core/update/app_version.dart';
import 'package:kora_app_passenger/core/update/release_catalog.dart';
import 'package:mocktail/mocktail.dart';

class _MockDio extends Mock implements Dio {}

void main() {
  /// La version installée part au serveur ; la fiche Apple, elle,
  /// l'ignore — la boutique ne compare rien, elle annonce.
  final installed = AppVersion.tryParse('1.0.0+19')!;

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

    final release = await catalog.latest(installed);

    expect(release?.version.toString(), '1.2.0');
    expect(release?.storeUrl, contains('id6814156848'));
  });

  test('interroge Apple avec le bundle et le pays', () async {
    stub(const {'resultCount': 0, 'results': <dynamic>[]});

    await catalog.latest(installed);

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

    expect(await catalog.latest(installed), isNull);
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
      expect(await catalog.latest(installed), isNull, reason: '$data');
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

    expect(await catalog.latest(installed), isNull);
  });

  group('release confirmée côté KORA', () {
    late KoraReleaseCatalog kora;

    setUp(() {
      kora = KoraReleaseCatalog(
        dio,
        platform: 'ios',
        environment: 'production',
      );
    });

    test('lit la version, la fiche et le caractère obligatoire', () async {
      stub(const {
        'data': {
          'status': 'update_available',
          'update_available': true,
          'mandatory': true,
          'latest_version': '1.4.0',
          'latest_build': 42,
          'latest_full_version': '1.4.0+42',
          'store_url':
              'https://apps.apple.com/bj/app/kora-express/id6814156848',
        },
      });

      final release = await kora.latest(installed);

      expect(release?.version.toString(), '1.4.0+42');
      expect(release?.mandatory, isTrue);
      expect(release?.storeUrl, contains('id6814156848'));
    });

    test(
      'envoie la plateforme, l’environnement et la version installée',
      () async {
        stub(const {'data': null});

        await kora.latest(installed);

        final captured = verify(
          () => dio.get<dynamic>(
            captureAny(),
            queryParameters: captureAny(named: 'queryParameters'),
          ),
        ).captured;

        expect(captured.first, contains('/apps/passenger_mobile/update'));
        expect(captured.last, {
          'platform': 'ios',
          'environment': 'production',
          'version': '1.0.0',
          'build': 19,
        });
      },
    );

    test('aucune release confirmée : rien à proposer', () async {
      // `data: null` tant qu'un humain n'a pas confirmé la release.
      stub(const {'data': null});

      expect(await kora.latest(installed), isNull);
    });

    test('une app à jour ne se voit rien proposer', () async {
      // Le serveur a déjà comparé : on ne refait pas son calcul.
      stub(const {
        'data': {
          'status': 'up_to_date',
          'update_available': false,
          'mandatory': false,
          'latest_full_version': '1.0.0+19',
          'store_url':
              'https://apps.apple.com/bj/app/kora-express/id6814156848',
        },
      });

      expect(await kora.latest(installed), isNull);
    });

    test('une mise à jour se propose sans être imposée par défaut', () async {
      // En l'absence du drapeau, on n'impose rien : une version
      // s'annonce, elle ne se réclame pas.
      stub(const {
        'data': {
          'update_available': true,
          'latest_full_version': '1.4.0+42',
          'store_url':
              'https://apps.apple.com/bj/app/kora-express/id6814156848',
        },
      });

      expect((await kora.latest(installed))?.mandatory, isFalse);
    });
  });

  group('enchaînement des catalogues', () {
    test('la première réponse l’emporte', () async {
      // KORA fait foi : sa réponse passe devant celle de la boutique,
      // parce qu'elle seule sait imposer une version.
      final chain = FirstAnswerReleaseCatalog([
        _FixedCatalog(
          StoreRelease(
            version: AppVersion.tryParse('1.4.0')!,
            storeUrl: 'https://kora',
            mandatory: true,
          ),
        ),
        _FixedCatalog(
          StoreRelease(
            version: AppVersion.tryParse('1.2.0')!,
            storeUrl: 'https://apple',
          ),
        ),
      ]);

      final release = await chain.latest(installed);

      expect(release?.storeUrl, 'https://kora');
      expect(release?.mandatory, isTrue);
    });

    test('un catalogue muet laisse la main au suivant', () async {
      // Serveur injoignable, ou pas encore de release confirmée : la
      // fiche de la boutique prend le relais.
      final chain = FirstAnswerReleaseCatalog([
        const _FixedCatalog(null),
        _FixedCatalog(
          StoreRelease(
            version: AppVersion.tryParse('1.2.0')!,
            storeUrl: 'https://apple',
          ),
        ),
      ]);

      expect((await chain.latest(installed))?.storeUrl, 'https://apple');
    });

    test('tous muets : rien à proposer', () async {
      const chain = FirstAnswerReleaseCatalog([
        _FixedCatalog(null),
        _FixedCatalog(null),
      ]);

      expect(await chain.latest(installed), isNull);
    });
  });
}

/// Un catalogue qui rend toujours la même chose.
class _FixedCatalog implements ReleaseCatalog {
  const _FixedCatalog(this.release);

  final StoreRelease? release;

  @override
  Future<StoreRelease?> latest(AppVersion installed) async => release;
}
