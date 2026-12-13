import 'package:flutter_test/flutter_test.dart';
import 'package:kora_ops_mobile/features/vente_bord/data/models/onboard_sale_dtos.dart';
import 'package:kora_ops_mobile/features/vente_bord/domain/entities/onboard_fare.dart';
import 'package:kora_ops_mobile/features/vente_bord/domain/entities/onboard_sale.dart';
import 'package:kora_ops_mobile/features/vente_bord/domain/entities/onboard_seat.dart';
import 'package:kora_ops_mobile/features/vente_bord/domain/entities/onboard_segment.dart';

void main() {
  group('la fenêtre de vente se ferme au moindre doute', () {
    test('une réponse vide ne laisse rien vendre', () {
      final OnboardSaleWindow window = OnboardSaleDtos.saleWindow(null);

      expect(window.sellable, isFalse);
      expect(window.stops, isEmpty);
    });

    test('un `sellable` absent ferme la vente', () {
      // Le défaut doit refuser, jamais autoriser : un serveur plus
      // ancien, ou un champ renommé, ne doit pas ouvrir la vente par
      // accident.
      final OnboardSaleWindow window = OnboardSaleDtos.saleWindow(
        <String, dynamic>{
          'data': <String, dynamic>{
            'stops': <dynamic>[
              <String, dynamic>{
                'uuid': 'a',
                'name': 'Bohicon',
                'order': 2,
                'boardable': true,
              },
            ],
          },
        },
      );

      expect(window.sellable, isFalse);
    });

    test('un arrêt sans `boardable` n’est pas une montée possible', () {
      final OnboardSaleWindow window = OnboardSaleDtos.saleWindow(
        <String, dynamic>{
          'data': <String, dynamic>{
            'sellable': true,
            'stops': <dynamic>[
              <String, dynamic>{'uuid': 'a', 'name': 'Cotonou', 'order': 1},
              <String, dynamic>{
                'uuid': 'b',
                'name': 'Bohicon',
                'order': 2,
                'boardable': true,
              },
            ],
          },
        },
      );

      expect(window.sellable, isTrue);
      expect(
        window.boardableStops.map((OnboardStop stop) => stop.uuid),
        <String>['b'],
      );
    });

    test('les arrêts sont remis dans l’ordre du trajet', () {
      final OnboardSaleWindow window = OnboardSaleDtos.saleWindow(
        <String, dynamic>{
          'data': <String, dynamic>{
            'sellable': true,
            'stops': <dynamic>[
              <String, dynamic>{'uuid': 'c', 'name': 'Parakou', 'order': 3},
              <String, dynamic>{'uuid': 'a', 'name': 'Cotonou', 'order': 1},
              <String, dynamic>{'uuid': 'b', 'name': 'Bohicon', 'order': 2},
            ],
          },
        },
      );

      expect(window.stops.map((OnboardStop stop) => stop.uuid), <String>[
        'a',
        'b',
        'c',
      ]);
    });

    test('un arrêt sans uuid est ignoré, sans faire tomber la lecture', () {
      final OnboardSaleWindow window = OnboardSaleDtos.saleWindow(
        <String, dynamic>{
          'data': <String, dynamic>{
            'sellable': true,
            'stops': <dynamic>[
              <String, dynamic>{'name': 'Sans identifiant', 'order': 1},
              <String, dynamic>{
                'uuid': 'b',
                'name': 'Bohicon',
                'order': 2,
                'boardable': true,
              },
            ],
          },
        },
      );

      expect(window.stops.length, 1);
    });
  });

  group('les places', () {
    test('seul un siège explicitement vendable l’est', () {
      final List<OnboardSeat> seats = OnboardSaleDtos.seats(<String, dynamic>{
        'data': <String, dynamic>{
          'seats': <dynamic>[
            <String, dynamic>{'code': '1A', 'available': true},
            <String, dynamic>{'code': '1B'},
            <String, dynamic>{'code': '1C', 'available': false},
          ],
        },
      });

      expect(seats.length, 3);
      expect(
        seats.where((OnboardSeat seat) => seat.available).map((s) => s.code),
        <String>['1A'],
      );
    });

    test('le contrat voyageur est lu aussi', () {
      // `sellable` + `availability_status`, forme renvoyée par
      // `BusDepartureController::seats`.
      final List<OnboardSeat> seats = OnboardSaleDtos.seats(<String, dynamic>{
        'data': <String, dynamic>{
          'seats': <dynamic>[
            <String, dynamic>{
              'code': '2A',
              'sellable': true,
              'availability_status': 'available',
            },
            <String, dynamic>{
              'code': '2B',
              'sellable': true,
              'availability_status': 'occupied',
            },
          ],
        },
      });

      expect(
        seats.where((OnboardSeat seat) => seat.available).map((s) => s.code),
        <String>['2A'],
      );
    });
  });

  group('le tarif', () {
    test('sans montant, pas de tarif', () {
      expect(
        OnboardSaleDtos.fare(<String, dynamic>{
          'data': <String, dynamic>{'uuid': 'q-1'},
        }),
        isNull,
      );
    });

    test('le XOF est la devise par défaut', () {
      final OnboardFare? fare = OnboardSaleDtos.fare(<String, dynamic>{
        'data': <String, dynamic>{'uuid': 'q-1', 'amount': 5000},
      });

      expect(fare?.currency, 'XOF');
      expect(fare?.amount, 5000);
      expect(fare?.totalFor(2), 10000);
    });

    test('le total figé par le serveur prime sur le calcul local', () {
      final OnboardFare? fare = OnboardSaleDtos.fare(<String, dynamic>{
        'data': <String, dynamic>{
          'uuid': 'q-1',
          'amount': 4500,
          'total_amount': 9000,
          'passenger_count': 2,
        },
      });

      expect(fare?.amount, 4500);
      expect(fare?.totalFor(2), 9000);
    });
  });

  group('l’encaissement', () {
    test('un statut inconnu vaut attente', () {
      // La règle qui protège le convoyeur : tout ce qui n'est pas
      // explicitement confirmé reste une attente.
      final OnboardSettlement settlement = OnboardSaleDtos.settlement(
        <String, dynamic>{
          'data': <String, dynamic>{'status': 'quelque_chose_de_nouveau'},
        },
      );

      expect(settlement.status, OnboardSettlementStatus.pending);
      expect(settlement.isConfirmed, isFalse);
    });

    test('une réponse vide vaut attente', () {
      expect(
        OnboardSaleDtos.settlement(null).status,
        OnboardSettlementStatus.pending,
      );
    });

    test('`confirmed` confirme', () {
      final OnboardSettlement settlement = OnboardSaleDtos.settlement(
        <String, dynamic>{
          'data': <String, dynamic>{'status': 'confirmed', 'uuid': 'payment-1'},
        },
      );

      expect(settlement.isConfirmed, isTrue);
      expect(settlement.paymentUuid, 'payment-1');
    });

    test('un refus se lit comme un échec', () {
      for (final String status in <String>[
        'failed',
        'refused',
        'cancelled',
        'expired',
      ]) {
        expect(
          OnboardSaleDtos.settlement(<String, dynamic>{
            'data': <String, dynamic>{'status': status},
          }).status,
          OnboardSettlementStatus.failed,
          reason: status,
        );
      }
    });
  });

  group('le catalogue des modes', () {
    test('un mode désactivé n’est pas proposé', () {
      final List<OnboardPaymentOption> options = OnboardSaleDtos.paymentOptions(
        <String, dynamic>{
          'data': <String, dynamic>{
            'methods': <dynamic>[
              <String, dynamic>{
                'code': 'cash',
                'label': 'Espèces',
                'enabled': false,
              },
              <String, dynamic>{
                'code': 'wallet',
                'label': 'Wallet',
                'enabled': true,
              },
            ],
          },
        },
      );

      expect(options.map((OnboardPaymentOption o) => o.code), <String>[
        'wallet',
      ]);
    });

    test(
      'un mode à plusieurs fournisseurs donne une option par fournisseur',
      () {
        final List<OnboardPaymentOption> options =
            OnboardSaleDtos.paymentOptions(<String, dynamic>{
              'data': <String, dynamic>{
                'methods': <dynamic>[
                  <String, dynamic>{
                    'code': 'mobile_money',
                    'label': 'Mobile Money',
                    'enabled': true,
                    'requires': <dynamic>['phone', 'mobile_money_network'],
                    'providers': <dynamic>[
                      <String, dynamic>{
                        'code': 'mtn_momo',
                        'label': 'MTN MoMo',
                        'enabled': true,
                      },
                      <String, dynamic>{
                        'code': 'fedapay',
                        'label': 'FedaPay',
                        'enabled': false,
                      },
                    ],
                  },
                ],
              },
            });

        expect(options.length, 1);
        expect(options.single.provider, 'mtn_momo');
        expect(options.single.label, 'MTN MoMo');
        // Les exigences de la méthode retombent sur le fournisseur qui n'en
        // déclare pas : l'écran saura qu'il faut un téléphone.
        expect(options.single.needsPhone, isTrue);
        expect(options.single.needsNetwork, isTrue);
      },
    );

    test('un catalogue vide ne propose rien', () {
      expect(OnboardSaleDtos.paymentOptions(null), isEmpty);
    });
  });

  group('les billets', () {
    test('`data` en liste directe se lit', () {
      final List<OnboardTicket> tickets = OnboardSaleDtos.tickets(
        <String, dynamic>{
          'data': <dynamic>[
            <String, dynamic>{
              'uuid': 't-1',
              'reference': 'KB-1',
              'seat_code': '12A',
              'passenger_name': 'Awa Diallo',
              'amount': 5000,
              'segment': <String, dynamic>{
                'origin': 'Bohicon',
                'destination': 'Parakou',
              },
            },
          ],
        },
      );

      expect(tickets.single.reference, 'KB-1');
      expect(tickets.single.originName, 'Bohicon');
    });

    test('un billet sans référence est écarté', () {
      // Imprimer un billet sans référence serait imprimer un papier
      // qu'aucun contrôle ne pourrait rattacher à une vente.
      final List<OnboardTicket> tickets = OnboardSaleDtos.tickets(
        <String, dynamic>{
          'data': <dynamic>[
            <String, dynamic>{'uuid': 't-1'},
          ],
        },
      );

      expect(tickets, isEmpty);
    });

    test('une absence de billet est une liste vide, pas une erreur', () {
      expect(OnboardSaleDtos.tickets(null), isEmpty);
    });
  });

  group('le voyageur envoyé au hold', () {
    test('liaison intérieure : ni champ frontière vide, ni null', () {
      final Map<String, dynamic> json = OnboardSaleDtos.passengerJson(
        const OnboardTraveller(
          fullName: 'Awa Diallo',
          firstName: 'Awa',
          lastName: 'Diallo',
          phone: '+229 0197000000',
          seatCode: '12A',
        ),
      );

      expect(json, <String, dynamic>{
        'seat_code': '12A',
        'full_name': 'Awa Diallo',
        'first_name': 'Awa',
        'last_name': 'Diallo',
        'phone': '+229 0197000000',
        'yellow_fever_vaccinated': false,
      });
    });

    test('ligne internationale : tout le manifeste frontière part', () {
      final Map<String, dynamic> json = OnboardSaleDtos.passengerJson(
        OnboardTraveller(
          fullName: 'Koffi Mensah',
          firstName: 'Koffi',
          lastName: 'Mensah',
          phone: '+228 90000000',
          seatCode: '3B',
          email: 'koffi@example.com',
          documentType: TravelDocumentType.passport,
          documentNumber: 'TG123456',
          nationality: 'TG',
          birthDate: DateTime(1990, 3, 7, 15, 30),
          yellowFeverVaccinated: true,
        ),
      );

      expect(json['email'], 'koffi@example.com');
      expect(json['document_type'], 'passport');
      expect(json['document_number'], 'TG123456');
      expect(json['nationality'], 'TG');
      // Une date seule : le serveur refuse un ISO complet.
      expect(json['birth_date'], '1990-03-07');
      expect(json['yellow_fever_vaccinated'], isTrue);
    });
  });
}
