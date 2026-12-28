import 'package:flutter_test/flutter_test.dart';
import 'package:kora_ops_mobile/core/errors/failures.dart';
import 'package:kora_ops_mobile/core/result/result.dart';
import 'package:kora_ops_mobile/features/mes_ventes/data/mes_ventes_repository.dart';
import 'package:kora_ops_mobile/features/mes_ventes/domain/entities/counter_sale.dart';
import 'package:kora_ops_mobile/features/mes_ventes/presentation/cubit/mes_ventes_cubit.dart';
import 'package:kora_ops_mobile/features/vente_guichet/domain/entities/guichet_sale_outcome.dart';
import 'package:kora_ops_mobile/features/vente_guichet/domain/repositories/guichet_sale_repository.dart';
import 'package:mocktail/mocktail.dart';
import 'package:shared_preferences/shared_preferences.dart';

class _MockGuichet extends Mock implements GuichetSaleRepository {}

final DateTime now = DateTime(2026, 12, 14, 10);

CounterSale sale(
  String uuid, {
  CounterSaleStatus status = CounterSaleStatus.paid,
  int amount = 6000,
  DateTime? soldAt,
}) => CounterSale(
  reservationUuid: uuid,
  reference: 'KG-$uuid',
  status: status,
  totalAmount: amount,
  currency: 'XOF',
  lineLabel: 'Cotonou → Malanville',
  departsAt: DateTime(2026, 12, 14, 13),
  soldAt: soldAt ?? now,
  seatCodes: const <String>['3A'],
  travellerNames: const <String>['Ada K'],
  payment: status.isCollected ? CounterSalePayment.cash : null,
);

void main() {
  late _MockGuichet guichet;
  late SharedPreferences preferences;
  String? agent;
  late MesVentesRepository repository;

  setUp(() async {
    SharedPreferences.setMockInitialValues(<String, Object>{});
    preferences = await SharedPreferences.getInstance();
    guichet = _MockGuichet();
    agent = 'agent-a';
    repository = MesVentesRepository(
      preferences: preferences,
      guichet: guichet,
      currentUser: () => agent,
      now: () => now,
    );
  });

  test('une vente notée puis payée ne fait qu’une ligne', () async {
    await repository.record(
      sale('r1', status: CounterSaleStatus.awaitingPayment),
    );
    await repository.record(sale('r1'));

    final List<CounterSale> sales = repository.sales();
    expect(sales, hasLength(1));
    expect(sales.single.status, CounterSaleStatus.paid);
  });

  test('chaque agent ne voit que ses ventes', () async {
    await repository.record(sale('a1'));
    agent = 'agent-b';
    expect(repository.sales(), isEmpty);
    await repository.record(sale('b1', amount: 8500));
    expect(repository.sales().single.reservationUuid, 'b1');

    agent = null;
    expect(repository.sales(), isEmpty, reason: 'déconnecté');

    agent = 'agent-a';
    expect(repository.sales().single.reservationUuid, 'a1');
  });

  test('bilan du jour : payées seulement, les jours passés à part', () async {
    await repository.record(sale('p1'));
    await repository.record(sale('p2', amount: 8500));
    await repository.record(
      sale('w1', status: CounterSaleStatus.awaitingPayment),
    );
    await repository.record(
      sale('old', soldAt: now.subtract(const Duration(days: 1))),
    );

    final CounterSalesSummary today = repository.today();
    expect(today.count, 2);
    expect(today.collected, 14500);
    expect(today.awaiting, 1);
  });

  test('les statuts ouverts se relisent sur le serveur', () async {
    await repository.record(
      sale('w1', status: CounterSaleStatus.awaitingPayment),
    );
    await repository.record(
      sale('w2', status: CounterSaleStatus.awaitingPayment),
    );
    await repository.record(sale('p1'));
    when(
      () => guichet.reservationStatus('w1'),
    ).thenAnswer((_) async => const Result<String?>.success('ticketed'));
    when(
      () => guichet.reservationStatus('w2'),
    ).thenAnswer((_) async => const Result<String?>.success('expired'));

    expect(await repository.refreshStatuses(), isTrue);

    final Map<String, CounterSaleStatus> statuses = <String, CounterSaleStatus>{
      for (final CounterSale s in repository.sales())
        s.reservationUuid: s.status,
    };
    expect(statuses['w1'], CounterSaleStatus.paid);
    expect(statuses['w2'], CounterSaleStatus.expired);
    verifyNever(() => guichet.reservationStatus('p1'));
  });

  test('hors ligne : les derniers statuts connus restent', () async {
    await repository.record(
      sale('w1', status: CounterSaleStatus.awaitingPayment),
    );
    when(() => guichet.reservationStatus('w1')).thenAnswer(
      (_) async => const Result<String?>.failure(NetworkFailure('Coupé')),
    );

    expect(await repository.refreshStatuses(), isFalse);
    expect(repository.sales().single.status, CounterSaleStatus.awaitingPayment);
  });

  test('statuts serveur ramenés aux statuts de vente', () {
    expect(
      CounterSaleStatus.fromReservation('held'),
      CounterSaleStatus.awaitingPayment,
    );
    expect(CounterSaleStatus.fromReservation('paid'), CounterSaleStatus.paid);
    expect(
      CounterSaleStatus.fromReservation('boarded'),
      CounterSaleStatus.boarded,
    );
    expect(
      CounterSaleStatus.fromReservation('cancelled'),
      CounterSaleStatus.cancelled,
    );
    expect(
      CounterSaleStatus.fromReservation('unavailable'),
      CounterSaleStatus.expired,
    );
    expect(CounterSaleStatus.fromReservation('inconnu'), isNull);
  });

  test('l’écran filtre par onglet et compte chaque onglet', () async {
    await repository.record(sale('p1'));
    await repository.record(
      sale('w1', status: CounterSaleStatus.awaitingPayment),
    );
    await repository.record(sale('c1', status: CounterSaleStatus.cancelled));
    when(
      () => guichet.reservationStatus(any()),
    ).thenAnswer((_) async => const Result<String?>.success('held'));

    final MesVentesCubit cubit = MesVentesCubit(repository);
    await cubit.load();

    // Les ventes « en attente de paiement » (w1) ne sont pas affichées :
    // seules les ventes encaissées et annulées/expirées restent.
    expect(cubit.state.sales, hasLength(2));
    expect(cubit.state.countFor(MesVentesFilter.paid), 1);
    expect(cubit.state.countFor(MesVentesFilter.cancelled), 1);
    expect(cubit.state.offline, isFalse);

    cubit.select(MesVentesFilter.cancelled);
    expect(cubit.state.visible.single.reservationUuid, 'c1');

    // Une vente notée ailleurs (le guichet) apparaît sans recharger.
    await repository.record(sale('p2'));
    await Future<void>.delayed(Duration.zero);
    expect(cubit.state.sales, hasLength(3));
    await cubit.close();
  });

  test('aller-retour et paiement survivent à l’enregistrement', () {
    final CounterSale roundTrip = CounterSale(
      reservationUuid: 'rt',
      reference: 'KG-RT',
      status: CounterSaleStatus.paid,
      totalAmount: 12000,
      currency: 'XOF',
      lineLabel: 'Cotonou → Bohicon',
      departsAt: DateTime(2026, 12, 14, 6),
      soldAt: now,
      seatCodes: const <String>['3C'],
      travellerNames: const <String>['Ada K'],
      payment: CounterSalePayment.counterMobileMoney,
      paymentDetail: 'MTN MoMo agence',
      paidAt: now,
      returnLineLabel: 'Bohicon → Cotonou',
      returnDepartsAt: DateTime(2026, 12, 15, 2),
      returnSeatCodes: const <String>['4D'],
    );

    expect(CounterSale.fromJson(roundTrip.toJson()), roundTrip);
  });

  test('recherche par voyageur, référence ou code billet', () async {
    await repository.record(sale('p1'));
    await repository.record(
      CounterSale(
        reservationUuid: 'p2',
        reference: 'KG-ZX81',
        status: CounterSaleStatus.paid,
        totalAmount: 5000,
        currency: 'XOF',
        lineLabel: 'Cotonou → Bohicon',
        departsAt: DateTime(2026, 12, 14, 14),
        soldAt: now,
        travellerNames: const <String>['Kévine Nassara'],
      ),
    );
    when(() => guichet.tickets('p2')).thenAnswer(
      (_) async => const Result<List<GuichetTicket>>.success(<GuichetTicket>[
        GuichetTicket(
          uuid: 't1',
          shortCode: 'K7F3A2',
          qrCode: 'qr',
          passengerName: 'Kévine Nassara',
          seatCode: '2A',
        ),
      ]),
    );
    // Les billets relus laissent leurs codes sur la vente.
    await repository.tickets('p2');

    final MesVentesCubit cubit = MesVentesCubit(repository);
    await cubit.load();

    cubit.search('kevine');
    expect(cubit.state.visible.single.reservationUuid, 'p2');
    cubit.search('NASSARA');
    expect(cubit.state.visible.single.reservationUuid, 'p2');
    cubit.search('kg-zx 81');
    expect(cubit.state.visible.single.reservationUuid, 'p2');
    cubit.search('k7f3a2');
    expect(cubit.state.visible.single.reservationUuid, 'p2');
    expect(cubit.state.countFor(MesVentesFilter.all), 1);
    cubit.search('inconnu');
    expect(cubit.state.visible, isEmpty);
    cubit.search('');
    expect(cubit.state.visible, hasLength(2));
    await cubit.close();
  });
}
