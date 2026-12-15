import 'package:flutter_test/flutter_test.dart';
import 'package:kora_ops_mobile/features/caisse_convoyeur/data/conductor_cash_repository.dart';
import 'package:kora_ops_mobile/features/caisse_convoyeur/domain/conductor_cash.dart';

void main() {
  test('lit le rapport de trésorerie du convoyeur', () {
    final ConductorCash cash = ConductorCashDtos.report(<String, dynamic>{
      'data': <String, dynamic>{
        'agency': <String, dynamic>{'name': 'Agence Cotonou'},
        'currency': 'XOF',
        'sales': <String, dynamic>{
          'count': 3,
          'momo_declared': 5000,
          'by_departure': <Map<String, dynamic>>[
            <String, dynamic>{
              'line_code': 'COT-LOM',
              'departure_date': '2026-12-15',
              'departure_time': '07:00',
              'sales_count': 2,
              'cash_collected': 12000,
              'outstanding_amount': 8000,
            },
          ],
        },
        'cash': <String, dynamic>{
          'collected': 12000,
          'remitted_confirmed': 0,
          'declared_pending': 4000,
          'due_to_agency': 12000,
          'available_to_declare': 8000,
        },
        'remittances': <Map<String, dynamic>>[
          <String, dynamic>{
            'uuid': 'r1',
            'amount': 4000,
            'status': 'declared',
            'status_label': 'Déclarée',
            'awaiting': <String>['conductor', 'receiver'],
            'declared_by': <String, dynamic>{'name': 'Chef Cotonou'},
            'declared_at': '2026-12-15T10:00:00Z',
          },
          <String, dynamic>{
            'uuid': 'r0',
            'amount': 2000,
            'status': 'declared',
            'status_label': 'Déclarée',
            'awaiting': <String>['receiver'],
          },
        ],
      },
    });

    expect(cash.agencyName, 'Agence Cotonou');
    expect(cash.dueToAgency, 12000);
    expect(cash.declaredPending, 4000);
    expect(cash.momoDeclared, 5000);
    expect(cash.departures.single.outstanding, 8000);
    // Seule la remise que le convoyeur n'a pas encore confirmée l'attend.
    expect(cash.awaitingMe.map((ConductorRemittance r) => r.uuid), <String>[
      'r1',
    ]);
    expect(cash.awaitingMe.single.declaredBy, 'Chef Cotonou');
  });

  test('réponse vide : rien de dû', () {
    final ConductorCash cash = ConductorCashDtos.report(<String, dynamic>{
      'data': <String, dynamic>{},
    });

    expect(cash.dueToAgency, 0);
    expect(cash.remittances, isEmpty);
  });
}
