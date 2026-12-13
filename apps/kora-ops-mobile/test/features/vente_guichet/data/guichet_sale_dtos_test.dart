import 'package:flutter_test/flutter_test.dart';
import 'package:kora_ops_mobile/features/vente_guichet/data/models/guichet_sale_dtos.dart';
import 'package:kora_ops_mobile/features/vente_guichet/domain/entities/guichet_catalog.dart';
import 'package:kora_ops_mobile/features/vente_guichet/domain/entities/guichet_payment.dart';
import 'package:kora_ops_mobile/features/vente_guichet/domain/entities/guichet_sale_outcome.dart';
import 'package:kora_ops_mobile/features/vente_guichet/domain/entities/guichet_traveller.dart';

/// Formes de réponse de l'API passager (`ItineraryController`,
/// `ReservationResource`, `PaymentManager::catalog`, `PaymentResource`).
void main() {
  group('les villes', () {
    test('une entrée par ville, triée, sans ville sans arrêt', () {
      final List<GuichetCity> cities = GuichetSaleDtos.cities(<String, dynamic>{
        'data': <Map<String, dynamic>>[
          <String, dynamic>{
            'city': 'Parakou',
            'country': 'BJ',
            'stops_count': 1,
          },
          <String, dynamic>{
            'city': 'Cotonou',
            'country': 'bj',
            'stops_count': 2,
          },
          <String, dynamic>{
            'city': 'Fantôme',
            'country': 'BJ',
            'stops_count': 0,
          },
        ],
      });

      expect(cities.map((GuichetCity c) => c.name), <String>[
        'Cotonou',
        'Parakou',
      ]);
      expect(cities.first.country, 'BJ');
    });
  });

  group('les départs', () {
    Map<String, dynamic> leg({String uuid = 'dep-1'}) => <String, dynamic>{
      'leg_order': 1,
      'departure_uuid': uuid,
      'line': <String, dynamic>{'name': 'Cotonou - Lomé'},
      'bus': <String, dynamic>{'seat_count': 56},
      'origin_stop': <String, dynamic>{
        'uuid': 'stop-a',
        'name': 'Gare de Jonquet',
        'city': 'Cotonou',
        'country': 'BJ',
      },
      'destination_stop': <String, dynamic>{
        'uuid': 'stop-b',
        'name': 'Lomé',
        'city': 'Lomé',
        'country': 'TG',
      },
      'amount': 9000,
      'available_seats_count': 12,
      'service_class_name': 'Confort',
      'departure_at': '2026-12-11T07:00:00+00:00',
      'arrival_at': '2026-12-11T12:00:00+00:00',
    };

    test('un départ direct se lit, une correspondance est écartée', () {
      final List<GuichetDeparture> departures = GuichetSaleDtos.departures(
        <String, dynamic>{
          'data': <Map<String, dynamic>>[
            <String, dynamic>{
              'currency': 'XOF',
              'legs': <Object>[leg()],
            },
            <String, dynamic>{
              'currency': 'XOF',
              'legs': <Object>[leg(uuid: 'x'), leg(uuid: 'y')],
            },
          ],
        },
      );

      expect(departures, hasLength(1));
      final GuichetDeparture d = departures.single;
      expect(d.uuid, 'dep-1');
      expect(d.originStopUuid, 'stop-a');
      expect(d.originName, 'Cotonou · Gare de Jonquet');
      expect(d.destinationName, 'Lomé');
      expect(d.priceAmount, 9000);
      expect(d.seatsAvailable, 12);
      expect(d.comfortLabel, 'Confort');
      expect(d.isInternational, isTrue);
    });

    test('un aller-retour se lit sous `outbound` et `inbound`', () {
      final GuichetDepartureSearch search = GuichetSaleDtos.departureSearch(
        <String, dynamic>{
          'outbound': <Map<String, dynamic>>[
            <String, dynamic>{
              'currency': 'XOF',
              'legs': <Object>[leg()],
            },
          ],
          'inbound': <Map<String, dynamic>>[
            <String, dynamic>{
              'currency': 'XOF',
              'legs': <Object>[leg(uuid: 'dep-back')],
            },
          ],
        },
        roundTrip: true,
      );

      expect(search.outbound.single.uuid, 'dep-1');
      expect(search.inbound.single.uuid, 'dep-back');
    });

    test('un aller simple ne lit que `data`, sans retour', () {
      final GuichetDepartureSearch search = GuichetSaleDtos.departureSearch(
        <String, dynamic>{
          'data': <Map<String, dynamic>>[
            <String, dynamic>{
              'currency': 'XOF',
              'legs': <Object>[leg()],
            },
          ],
        },
        roundTrip: false,
      );

      expect(search.outbound, hasLength(1));
      expect(search.inbound, isEmpty);
    });
  });

  test(
    'le plan de salle : invendable ou occupé = fermé, et les UUID par code',
    () {
      final result = GuichetSaleDtos.seats(<String, dynamic>{
        'data': <Map<String, dynamic>>[
          <String, dynamic>{
            'uuid': 'u-1a',
            'code': '1A',
            'sellable': true,
            'availability_status': 'available',
          },
          <String, dynamic>{
            'uuid': 'u-1b',
            'code': '1B',
            'sellable': true,
            'availability_status': 'reserved',
          },
          <String, dynamic>{
            'uuid': 'u-1c',
            'code': '1C',
            'sellable': false,
            'availability_status': 'available',
          },
        ],
        'grid': null,
      });

      expect(
        result.seats.where((s) => s.available).map((s) => s.code),
        <String>['1A'],
      );
      expect(result.seats.first.row, 1);
      expect(result.seats.first.column, 1);
      expect(result.uuidByCode['1B'], 'u-1b');
    },
  );

  test('la réservation : montant du serveur, sièges, référence courte', () {
    final GuichetBooking? booking = GuichetSaleDtos.booking(<String, dynamic>{
      'data': <String, dynamic>{
        'uuid': 'a1b2c3d4-e5f6-0000-0000-000000000000',
        'total_amount': 17000,
        'currency': 'XOF',
        'expires_at': '2026-12-10T12:15:00+00:00',
        'segments': <Map<String, dynamic>>[
          <String, dynamic>{'seat_code': '1A'},
          <String, dynamic>{'seat_code': '1B'},
        ],
      },
    });

    expect(booking?.reference, 'A1B2C3D4');
    expect(booking?.totalAmount, 17000);
    expect(booking?.seatCodes, <String>['1A', '1B']);
    expect(booking?.expiresAt, isNotNull);
  });

  test('le voyageur envoyé porte son siège et pas de champ vide', () {
    final Map<String, dynamic> json = GuichetSaleDtos.passengerJson(
      const GuichetTraveller(
        firstName: 'Awa',
        lastName: 'Diallo',
        phone: '+2290190000000',
        seatCode: '1A',
        email: '',
      ),
      seatUuid: 'u-1a',
    );

    expect(json['seat_uuid'], 'u-1a');
    expect(json.containsKey('email'), isFalse);
    expect(json.containsKey('document_type'), isFalse);
  });

  test('les moyens : seulement le Mobile Money à valider sur le téléphone', () {
    final List<GuichetPaymentOption> options = GuichetSaleDtos.paymentOptions(
      <String, dynamic>{
        'data': <String, dynamic>{
          'methods': <Map<String, dynamic>>[
            <String, dynamic>{
              'code': 'mobile_money',
              'enabled': true,
              'providers': <Map<String, dynamic>>[
                <String, dynamic>{
                  'code': 'mtn_momo',
                  'label': 'MTN MoMo',
                  'requires': <String>['phone', 'mobile_money_network'],
                  'interaction': 'push',
                  'network_options': <Map<String, dynamic>>[
                    <String, dynamic>{'code': 'mtn_momo', 'label': 'MTN MoMo'},
                  ],
                },
                <String, dynamic>{
                  'code': 'kkiapay',
                  'label': 'KKiaPay',
                  'requires': <String>[],
                  'interaction': 'sdk_widget',
                },
              ],
            },
            <String, dynamic>{
              'code': 'card',
              'enabled': true,
              'providers': <Map<String, dynamic>>[
                <String, dynamic>{'code': 'stripe', 'interaction': 'redirect'},
              ],
            },
          ],
        },
      },
    );

    expect(options.map((GuichetPaymentOption o) => o.provider), <String>[
      'mtn_momo',
    ]);
    expect(options.single.needsPhone, isTrue);
    expect(options.single.networks.single.code, 'mtn_momo');
  });

  test(
    'le paiement : seul « confirmed » vaut payé, le reste attend ou échoue',
    () {
      GuichetPaymentStatus statusOf(String status) =>
          GuichetSaleDtos.payment(<String, dynamic>{
            'data': <String, dynamic>{'uuid': 'p', 'status': status},
          })!.status;

      expect(statusOf('confirmed'), GuichetPaymentStatus.confirmed);
      expect(statusOf('pending'), GuichetPaymentStatus.pending);
      expect(statusOf('quelque_chose'), GuichetPaymentStatus.pending);
      expect(statusOf('cancelled'), GuichetPaymentStatus.failed);
      expect(
        GuichetSaleDtos.payment(<String, dynamic>{
          'data': <String, dynamic>{
            'uuid': 'p',
            'status': 'failed',
            'failure': <String, dynamic>{'message': 'Solde insuffisant'},
          },
        })!.message,
        'Solde insuffisant',
      );
    },
  );

  test('les billets : nom du voyageur, siège du premier tronçon, QR', () {
    final List<GuichetTicket> tickets = GuichetSaleDtos.tickets(
      <String, dynamic>{
        'data': <dynamic>[
          <String, dynamic>{
            'uuid': 't-1',
            'short_code': 'K7F3A2',
            'qr_code': 'payload.signature',
            'passenger': <String, dynamic>{
              'first_name': 'Aïcha',
              'last_name': 'HOUNKPÈ',
            },
            'segments': <dynamic>[
              <String, dynamic>{'seat_code': '5A'},
              <String, dynamic>{'seat_code': '7C'},
            ],
          },
          <String, dynamic>{'short_code': 'sans uuid, ignoré'},
        ],
      },
    );

    expect(tickets, hasLength(1));
    expect(tickets.single.passengerName, 'Aïcha HOUNKPÈ');
    expect(tickets.single.seatCode, '5A');
    expect(tickets.single.shortCode, 'K7F3A2');
    expect(tickets.single.qrCode, 'payload.signature');
  });
}
