import 'package:flutter_test/flutter_test.dart';
import 'package:kora_ops_mobile/core/errors/failures.dart';
import 'package:kora_ops_mobile/core/result/result.dart';
import 'package:kora_ops_mobile/features/vente_bord/domain/entities/onboard_seat.dart';
import 'package:kora_ops_mobile/features/vente_guichet/domain/entities/guichet_catalog.dart';
import 'package:kora_ops_mobile/features/vente_guichet/domain/entities/guichet_sale_outcome.dart';
import 'package:kora_ops_mobile/features/vente_guichet/domain/entities/guichet_traveller.dart';
import 'package:kora_ops_mobile/features/vente_guichet/domain/repositories/guichet_sale_repository.dart';
import 'package:kora_ops_mobile/features/vente_guichet/presentation/cubit/guichet_sale_cubit.dart';
import 'package:mocktail/mocktail.dart';

class _MockRepository extends Mock implements GuichetSaleRepository {}

class _FakeCriteria extends Fake implements GuichetSearchCriteria {}

class _FakeDeparture extends Fake implements GuichetDeparture {}

GuichetTraveller traveller(String seat) => GuichetTraveller(
      firstName: 'Ada',
      lastName: 'K',
      phone: '+229 0190000000',
      seatCode: seat,
    );

const GuichetCity cotonou = GuichetCity(uuid: 'city-cotonou', name: 'Cotonou');
const GuichetCity parakou = GuichetCity(uuid: 'city-parakou', name: 'Parakou');

final GuichetSearchCriteria completeCriteria = GuichetSearchCriteria(
  origin: cotonou,
  destination: parakou,
  date: DateTime(2026, 12, 10),
);

GuichetDeparture departure({int free = 10}) => GuichetDeparture(
      uuid: 'dep-1',
      lineLabel: 'Cotonou → Parakou',
      comfortLabel: 'KORA Confort',
      departsAt: DateTime(2026, 12, 10, 13),
      originName: 'Cotonou',
      destinationName: 'Parakou',
      originStopUuid: 'stop-cotonou',
      destinationStopUuid: 'stop-parakou',
      priceAmount: 8500,
      currency: 'XOF',
      seatsTotal: 56,
      seatsAvailable: free,
    );

List<OnboardSeat> fullBus() => <OnboardSeat>[
      for (int row = 1; row <= 3; row++)
        for (int col = 0; col < 4; col++)
          OnboardSeat(
            code: '$row${<String>['A', 'B', 'C', 'D'][col]}',
            available: row == 1,
            row: row,
            column: col + 1,
          ),
    ];

void main() {
  setUpAll(() {
    registerFallbackValue(_FakeCriteria());
    registerFallbackValue(_FakeDeparture());
    registerFallbackValue(<GuichetTraveller>[]);
    registerFallbackValue(GuichetSaleKind.sold);
  });

  late _MockRepository repository;

  setUp(() {
    repository = _MockRepository();
  });

  GuichetSaleCubit build({int seatCount = 1}) => GuichetSaleCubit(
        repository,
        criteria: completeCriteria,
        seatCount: seatCount,
      );

  test('le critère n\'est complet qu\'avec deux villes distinctes et une date',
      () {
    expect(
      const GuichetSearchCriteria(origin: cotonou, destination: parakou)
          .isComplete,
      isFalse,
    );
    expect(completeCriteria.isComplete, isTrue);
  });

  test('open() cherche les départs du trajet composé', () async {
    when(() => repository.searchDepartures(any())).thenAnswer(
      (_) async =>
          Result<List<GuichetDeparture>>.success(<GuichetDeparture>[departure()]),
    );

    final GuichetSaleCubit cubit = build();
    await cubit.open();

    expect(cubit.state.step, GuichetSaleStep.departures);
    expect(cubit.state.departures, hasLength(1));
    expect(cubit.state.hasSearched, isTrue);
    await cubit.close();
  });

  test('chooseDeparture montre le détail (avant le siège)', () async {
    final GuichetSaleCubit cubit = build();
    cubit.chooseDeparture(departure());

    expect(cubit.state.step, GuichetSaleStep.detail);
    expect(cubit.state.departure, isNotNull);
    await cubit.close();
  });

  test('un départ complet ne se choisit pas', () async {
    final GuichetSaleCubit cubit = build();
    cubit.chooseDeparture(departure(free: 0));

    expect(cubit.state.step, GuichetSaleStep.departures);
    await cubit.close();
  });

  test('loadSeats charge le plan et passe à l\'étape place', () async {
    when(() => repository.seats(any())).thenAnswer(
      (_) async => Result<List<OnboardSeat>>.success(fullBus()),
    );

    final GuichetSaleCubit cubit = build();
    cubit.chooseDeparture(departure());
    await cubit.loadSeats();

    expect(cubit.state.step, GuichetSaleStep.seat);
    expect(cubit.state.seats, isNotEmpty);
    await cubit.close();
  });

  test('toggleSeat ne dépasse pas le nombre de voyageurs (groupe)', () async {
    final GuichetSaleCubit cubit = build(seatCount: 2);
    cubit
      ..toggleSeat('1A')
      ..toggleSeat('1B')
      ..toggleSeat('1C'); // ignoré : déjà 2 choisis
    expect(cubit.state.selectedSeatCodes, <String>{'1A', '1B'});
    expect(cubit.state.hasAllSeats, isTrue);
    await cubit.close();
  });

  test('toggleSeat remplace le choix quand on ne vend qu\'une place',
      () async {
    final GuichetSaleCubit cubit = build();
    cubit
      ..toggleSeat('1A')
      ..toggleSeat('1B'); // remplace 1A
    expect(cubit.state.selectedSeatCodes, <String>{'1B'});
    await cubit.close();
  });

  test('toTraveller passe à la saisie voyageur quand les places sont prises',
      () async {
    final GuichetSaleCubit cubit = build(seatCount: 2);
    cubit
      ..chooseDeparture(departure())
      ..toggleSeat('1A')
      ..toggleSeat('1B')
      ..toTraveller();
    expect(cubit.state.step, GuichetSaleStep.traveller);
    await cubit.close();
  });

  test('submitTravellers fige les voyageurs et passe au tarif', () async {
    final GuichetSaleCubit cubit = build(seatCount: 2);
    cubit
      ..chooseDeparture(departure())
      ..toggleSeat('1A')
      ..toggleSeat('1B')
      ..toTraveller()
      ..submitTravellers(<GuichetTraveller>[traveller('1A'), traveller('1B')]);
    expect(cubit.state.step, GuichetSaleStep.fare);
    expect(cubit.state.travellers, hasLength(2));
    await cubit.close();
  });

  test('settle(sold) émet le billet via le serveur', () async {
    when(() => repository.settle(
          departure: any(named: 'departure'),
          travellers: any(named: 'travellers'),
          kind: any(named: 'kind'),
        )).thenAnswer(
      (_) async => Result<GuichetSaleOutcome>.success(
        GuichetSaleOutcome(
          reference: 'KG-ABC123',
          kind: GuichetSaleKind.sold,
          totalAmount: 8500,
          currency: 'XOF',
          seatCodes: const <String>['1A'],
          lineLabel: 'Cotonou → Parakou',
          departsAt: DateTime(2026, 12, 10, 13),
          issuedAt: DateTime(2026, 12, 10, 9),
        ),
      ),
    );

    final GuichetSaleCubit cubit = build();
    cubit
      ..chooseDeparture(departure())
      ..toggleSeat('1A')
      ..toTraveller()
      ..submitTravellers(<GuichetTraveller>[traveller('1A')]);
    await cubit.settle(GuichetSaleKind.sold);

    expect(cubit.state.step, GuichetSaleStep.issued);
    expect(cubit.state.outcome?.reference, 'KG-ABC123');
    expect(cubit.state.busy, GuichetSaleBusy.none);
    await cubit.close();
  });

  test('settle en échec reste au tarif avec le message', () async {
    when(() => repository.settle(
          departure: any(named: 'departure'),
          travellers: any(named: 'travellers'),
          kind: any(named: 'kind'),
        )).thenAnswer(
      (_) async => const Result<GuichetSaleOutcome>.failure(
        ServerFailure('Paiement refusé'),
      ),
    );

    final GuichetSaleCubit cubit = build();
    cubit
      ..chooseDeparture(departure())
      ..toggleSeat('1A')
      ..toTraveller()
      ..submitTravellers(<GuichetTraveller>[traveller('1A')]);
    await cubit.settle(GuichetSaleKind.reserved);

    expect(cubit.state.step, GuichetSaleStep.fare);
    expect(cubit.state.errorMessage, 'Paiement refusé');
    await cubit.close();
  });

  test('searchDepartures remonte l\'échec du serveur', () async {
    when(() => repository.searchDepartures(any())).thenAnswer(
      (_) async => const Result<List<GuichetDeparture>>.failure(
        ServerFailure('Réseau indisponible'),
      ),
    );

    final GuichetSaleCubit cubit = build();
    await cubit.searchDepartures();

    expect(cubit.state.errorMessage, 'Réseau indisponible');
    await cubit.close();
  });
}
