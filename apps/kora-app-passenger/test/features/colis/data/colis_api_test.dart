// Le reste du contrat Colis côté passager : liste, suivi public,
// paiement, documents, signalements et annulation.
//
// Les jeux d'essai reprennent la forme des ressources du serveur —
// `ParcelResource`, `ParcelPublicTrackingResource`, `PaymentResource` et
// `ParcelDocuments::render`. On ne lit que ce que les écrans affichent.

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:kora_app_passenger/features/colis/data/datasources/colis_remote_data_source.dart';
import 'package:kora_app_passenger/features/colis/data/repositories/colis_repository_impl.dart';
import 'package:kora_app_passenger/features/payment/domain/entities/payment_attempt.dart';
import 'package:mocktail/mocktail.dart';

class _MockDio extends Mock implements Dio {}

const _parcel = 'parcel-7f3a';
const _payment = 'payment-21c8';

Response<dynamic> _ok(Object? data, String path) => Response<dynamic>(
  requestOptions: RequestOptions(path: path),
  statusCode: 200,
  data: data,
);

void main() {
  late _MockDio dio;
  late ColisRemoteDataSourceImpl remote;
  late ColisRepositoryImpl repository;

  setUp(() {
    dio = _MockDio();
    remote = ColisRemoteDataSourceImpl(dio);
    repository = ColisRepositoryImpl(remote);
  });

  void stubGet(Object? data) {
    when(
      () => dio.get<dynamic>(
        any(),
        queryParameters: any(named: 'queryParameters'),
      ),
    ).thenAnswer(
      (invocation) async =>
          _ok(data, '${invocation.positionalArguments.first}'),
    );
    when(() => dio.get<dynamic>(any())).thenAnswer(
      (invocation) async =>
          _ok(data, '${invocation.positionalArguments.first}'),
    );
  }

  void stubPost(Object? data) {
    when(() => dio.post<dynamic>(any(), data: any(named: 'data'))).thenAnswer(
      (invocation) async =>
          _ok(data, '${invocation.positionalArguments.first}'),
    );
  }

  group('liste des envois', () {
    test('lit les colis du titulaire', () async {
      stubGet(const {
        'data': [
          {
            'uuid': 'p1',
            'status': 'in_transit',
            'weight_grams': 5400,
            'declared_grams': 5000,
            'inspection_state': 'accepted',
            'reference': 'KC-20261201-00001',
          },
          {
            'uuid': 'p2',
            'status': 'preregistered',
            'weight_grams': 2000,
            'declared_grams': 2000,
            'inspection_state': 'pending_inspection',
          },
        ],
      });

      final parcels = await remote.parcels();

      expect(parcels, hasLength(2));
      expect(parcels.first.reference, 'KC-20261201-00001');
      expect(parcels.last.isPreregistered, isTrue);
    });

    test('un colis sans identifiant est écarté', () async {
      stubGet(const {
        'data': [
          {'uuid': '', 'status': 'preregistered'},
          {'uuid': 'p2', 'status': 'preregistered'},
        ],
      });

      expect((await remote.parcels()).map((p) => p.uuid), ['p2']);
    });

    test('une liste vide est un succès, pas une panne', () async {
      stubGet(const {'data': <dynamic>[]});

      expect((await repository.parcels()).isRight(), isTrue);
    });
  });

  group('suivi public', () {
    const response = {
      'data': {
        'reference': 'KC-20261201-00001',
        'status': 'in_transit',
        'origin': 'Cotonou',
        'destination': 'Parakou',
        'weight_grams': 5400,
        'withdraw_by': null,
        'eta': '2026-12-01T18:30:00+01:00',
        'last_event_at': '2026-12-01T14:05:00+01:00',
        'timeline': [
          {
            'kind': 'registered',
            'observed_at': '2026-12-01T10:15:00+01:00',
            'city': 'Cotonou',
          },
          {
            'kind': 'in_transit',
            'observed_at': '2026-12-01T14:05:00+01:00',
            'city': 'Bohicon',
          },
        ],
      },
    };

    test('lit la frise et ses villes', () async {
      stubGet(response);

      final tracking = await remote.tracking('KC-20261201-00001');

      expect(tracking.origin, 'Cotonou');
      expect(tracking.timeline, hasLength(2));
      expect(tracking.timeline.last.city, 'Bohicon');
      expect(tracking.hasIncident, isFalse);
    });

    test('un incident bloquant se lit sans son détail', () async {
      stubGet(const {
        'data': {
          'reference': 'KC-20261201-00001',
          'status': 'incident',
          'timeline': <dynamic>[],
        },
      });

      expect((await remote.tracking('KC-20261201-00001')).hasIncident, isTrue);
    });

    test('un jalon sans horodatage est écarté', () async {
      // La frise se lit dans l'ordre du temps : une date absente la
      // romprait sans rien apprendre.
      stubGet(const {
        'data': {
          'reference': 'KC-1',
          'status': 'preregistered',
          'timeline': [
            {'kind': 'registered', 'observed_at': ''},
            {'kind': 'assigned', 'observed_at': '2026-12-01T10:00:00+01:00'},
          ],
        },
      });

      final tracking = await remote.tracking('KC-1');

      expect(tracking.timeline.map((event) => event.kind), ['assigned']);
    });

    test('la référence est mise en capitales avant l’appel', () async {
      stubGet(const {
        'data': {'reference': 'KC-1', 'status': 'preregistered'},
      });

      await repository.tracking('kc-20261201-00001');

      final path = verify(() => dio.get<dynamic>(captureAny())).captured.single;
      expect(path, contains('KC-20261201-00001'));
    });
  });

  group('paiement', () {
    test('lit le catalogue propre à cet envoi', () async {
      stubGet(const {
        'data': {
          'country': 'BJ',
          'currency': 'XOF',
          'methods': [
            {
              'code': 'mobile_money',
              'label': 'Mobile Money',
              'enabled': true,
              'providers': [
                {
                  'code': 'fedapay',
                  'label': 'FedaPay',
                  'countries': ['BJ'],
                },
              ],
            },
          ],
        },
      });

      final catalog = await remote.paymentMethods(_parcel);

      expect(catalog.country, 'BJ');
      expect(catalog.methods, hasLength(1));
    });

    test('le règlement porte le montant du serveur et sa clé', () async {
      stubPost(const {
        'data': {
          'uuid': _payment,
          'status': 'pending',
          'amount': 1500,
          'currency': 'XOF',
          'next_action': 'verify',
          'polling_interval_seconds': 10,
        },
      });

      final attempt = await remote.pay(
        parcelUuid: _parcel,
        method: 'mobile_money',
        amount: 1500,
        idempotencyKey: 'key-1',
        provider: 'fedapay',
        network: 'mtn_momo',
        payerPhone: '+229 97 00 00 11',
      );

      expect(attempt.status, PaymentAttemptStatus.pending);

      final sent = verify(
        () => dio.post<dynamic>(any(), data: captureAny(named: 'data')),
      ).captured.single;
      expect(sent, isA<Map<String, dynamic>>());
      final body = sent as Map<String, dynamic>;
      expect(body['amount'], 1500);
      expect(body['idempotency_key'], 'key-1');
      expect(body['mobile_money_network'], 'mtn_momo');
    });

    test('un paiement sans Wallet n’envoie pas de part Wallet', () async {
      // Le serveur distingue « pas de Wallet » de « zéro franc » : la
      // clé doit être absente, pas nulle.
      stubPost(const {
        'data': {'uuid': _payment, 'status': 'pending'},
      });

      await remote.pay(
        parcelUuid: _parcel,
        method: 'mobile_money',
        amount: 1500,
        idempotencyKey: 'key-1',
      );

      final body =
          verify(
                () => dio.post<dynamic>(any(), data: captureAny(named: 'data')),
              ).captured.single
              as Map<String, dynamic>;
      expect(body.containsKey('wallet_amount'), isFalse);
      expect(body.containsKey('provider'), isFalse);
    });

    test('la relecture n’interroge pas le prestataire', () async {
      stubGet(const {
        'data': {'uuid': _payment, 'status': 'confirmed'},
      });

      final attempt = await remote.paymentStatus(
        parcelUuid: _parcel,
        paymentUuid: _payment,
      );

      expect(attempt.status, PaymentAttemptStatus.confirmed);
      final path = verify(() => dio.get<dynamic>(captureAny())).captured.single;
      expect(path, '/api/v1/parcels/$_parcel/payments/$_payment');
    });

    test('la vérification transmet l’identifiant du widget', () async {
      stubPost(const {
        'data': {'uuid': _payment, 'status': 'confirmed'},
      });

      await remote.verifyPayment(
        parcelUuid: _parcel,
        paymentUuid: _payment,
        transactionId: 'TRX-77',
      );

      final body =
          verify(
                () => dio.post<dynamic>(any(), data: captureAny(named: 'data')),
              ).captured.single
              as Map<String, dynamic>;
      expect(body['transaction_id'], 'TRX-77');
    });
  });

  group('documents', () {
    test('lit le reçu et son statut fiscal', () async {
      stubGet(const {
        'data': {
          'kind': 'receipt',
          'reference': 'KC-20261201-00001',
          'receipt_status': 'certified',
          'fiscal_status': 'confirmed',
          'currency': 'XOF',
          'charge': {'net': 1271, 'tax': 229, 'total': 1500},
        },
      });

      final document = await remote.document(_parcel, kind: 'receipt');

      expect(document.isCertified, isTrue);
      expect(document.total, 1500);
      expect(document.tax, 229);
    });

    test('un reçu provisoire se lit comme tel', () async {
      stubGet(const {
        'data': {
          'kind': 'receipt',
          'reference': 'KC-1',
          'receipt_status': 'provisional',
        },
      });

      expect(
        (await remote.document(_parcel, kind: 'receipt')).isCertified,
        isFalse,
      );
    });

    test('un document illisible est refusé', () async {
      stubGet(const {'data': <String, dynamic>{}});

      expect(
        () => remote.document(_parcel, kind: 'receipt'),
        throwsA(isA<FormatException>()),
      );
    });
  });

  group('signalement', () {
    test('rend le dossier ouvert par le serveur', () async {
      stubPost(const {
        'data': {'uuid': 'incident-91', 'blocking': false},
      });

      final uuid = await remote.reportIncident(
        parcelUuid: _parcel,
        kind: 'damage',
        description: 'Colis ouvert à l’arrivée',
        idempotencyKey: 'key-2',
      );

      expect(uuid, 'incident-91');
    });

    test('une réponse sans dossier est refusée', () async {
      // L'app n'invente plus de numéro : un `#INC-…` composé localement
      // ne désignait rien chez personne.
      stubPost(const {
        'data': {'blocking': false},
      });

      expect(
        () => remote.reportIncident(
          parcelUuid: _parcel,
          kind: 'loss',
          description: 'Jamais arrivé',
        ),
        throwsA(isA<FormatException>()),
      );
    });
  });

  group('annulation', () {
    test('rend le colis dans son nouvel état', () async {
      stubPost(const {
        'data': {
          'uuid': _parcel,
          'status': 'cancelled',
          'weight_grams': 3000,
          'declared_grams': 3000,
          'inspection_state': 'pending_inspection',
        },
      });

      expect((await remote.cancel(_parcel)).status, 'cancelled');
    });

    test('un refus du serveur devient un échec métier', () async {
      when(() => dio.post<dynamic>(any(), data: any(named: 'data'))).thenThrow(
        DioException(
          requestOptions: RequestOptions(path: '/cancel'),
          response: Response<dynamic>(
            requestOptions: RequestOptions(path: '/cancel'),
            statusCode: 409,
          ),
          type: DioExceptionType.badResponse,
        ),
      );

      expect((await repository.cancel(_parcel)).isLeft(), isTrue);
    });
  });
}
