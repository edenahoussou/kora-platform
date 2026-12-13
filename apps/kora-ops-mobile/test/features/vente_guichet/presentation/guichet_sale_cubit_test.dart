import 'package:flutter_test/flutter_test.dart';
import 'package:kora_ops_mobile/core/errors/failures.dart';
import 'package:kora_ops_mobile/core/result/result.dart';
import 'package:kora_ops_mobile/features/vente_guichet/domain/entities/guichet_catalog.dart';
import 'package:kora_ops_mobile/features/vente_guichet/domain/entities/guichet_payment.dart';
import 'package:kora_ops_mobile/features/vente_guichet/domain/entities/guichet_sale_outcome.dart';
import 'package:kora_ops_mobile/features/vente_guichet/domain/entities/guichet_traveller.dart';
import 'package:kora_ops_mobile/features/vente_guichet/domain/entities/sale_seat.dart';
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

List<SaleSeat> fullBus() => <SaleSeat>[
  for (int row = 1; row <= 3; row++)
    for (int col = 0; col < 4; col++)
      SaleSeat(
        code: '$row${<String>['A', 'B', 'C', 'D'][col]}',
        available: row == 1,
        row: row,
        column: col + 1,
      ),
];

final GuichetBooking booking = GuichetBooking(
  reservationUuid: 'a1b2c3d4-0000-0000-0000-000000000000',
  reference: 'A1B2C3D4',
  totalAmount: 8000,
  currency: 'XOF',
  seatCodes: const <String>['1A'],
  expiresAt: DateTime(2026, 12, 10, 12, 15),
);

const GuichetPaymentOption momo = GuichetPaymentOption(
  method: 'mobile_money',
  provider: 'mtn_momo',
  label: 'MTN MoMo',
  networks: <GuichetNetwork>[
    GuichetNetwork(code: 'mtn_momo', label: 'MTN MoMo'),
  ],
);

void main() {
  setUpAll(() {
    registerFallbackValue(_FakeCriteria());
    registerFallbackValue(_FakeDeparture());
    registerFallbackValue(<GuichetTraveller>[]);
    registerFallbackValue(<String>[]);
    registerFallbackValue(momo);
  });

  late _MockRepository repository;

  setUp(() {
    repository = _MockRepository();
    when(
      () => repository.seats(any()),
    ).thenAnswer((_) async => Result<List<SaleSeat>>.success(fullBus()));
    when(() => repository.tickets(any())).thenAnswer(
      (_) async => const Result<List<GuichetTicket>>.success(<GuichetTicket>[
        GuichetTicket(
          uuid: 't-1',
          shortCode: 'K7F3A2',
          qrCode: 'payload.signature',
          passengerName: 'Ada K',
          seatCode: '1A',
        ),
      ]),
    );
  });

  int keys = 0;

  GuichetSaleCubit build({int seatCount = 1}) => GuichetSaleCubit(
    repository,
    criteria: completeCriteria,
    seatCount: seatCount,
    newUuid: () => 'key-${++keys}',
    pollInterval: const Duration(milliseconds: 1),
  );

  void stubBook(Result<GuichetBooking> result) {
    when(
      () => repository.book(
        departure: any(named: 'departure'),
        travellers: any(named: 'travellers'),
        idempotencyKey: any(named: 'idempotencyKey'),
      ),
    ).thenAnswer((_) async => result);
  }

  void stubPay(Result<GuichetPayment> result) {
    when(
      () => repository.pay(
        reservationUuid: any(named: 'reservationUuid'),
        option: any(named: 'option'),
        phone: any(named: 'phone'),
        idempotencyKey: any(named: 'idempotencyKey'),
        network: any(named: 'network'),
      ),
    ).thenAnswer((_) async => result);
  }

  Future<GuichetSaleCubit> atTraveller() async {
    final GuichetSaleCubit cubit = build();
    await cubit.chooseDeparture(departure());
    cubit
      ..toggleSeat('1A')
      ..toTraveller();

    return cubit;
  }

  void stubPaymentOptions() {
    when(() => repository.paymentOptions()).thenAnswer(
      (_) async => const Result<List<GuichetPaymentOption>>.success(
        <GuichetPaymentOption>[momo],
      ),
    );
  }

  test(
    'le critère n\'est complet qu\'avec deux villes distinctes et une date',
    () {
      expect(
        const GuichetSearchCriteria(
          origin: cotonou,
          destination: parakou,
        ).isComplete,
        isFalse,
      );
      expect(completeCriteria.isComplete, isTrue);
    },
  );

  test('open() cherche les départs du trajet composé', () async {
    when(
      () => repository.searchDepartures(
        any(),
        passengers: any(named: 'passengers'),
      ),
    ).thenAnswer(
      (_) async => Result<GuichetDepartureSearch>.success(
        GuichetDepartureSearch(outbound: <GuichetDeparture>[departure()]),
      ),
    );

    final GuichetSaleCubit cubit = build();
    await cubit.open();

    expect(cubit.state.step, GuichetSaleStep.departures);
    expect(cubit.state.departures, hasLength(1));
    expect(cubit.state.hasSearched, isTrue);
    await cubit.close();
  });

  test('chooseDeparture ouvre directement le plan de salle', () async {
    final GuichetSaleCubit cubit = build();
    await cubit.chooseDeparture(departure());

    expect(cubit.state.step, GuichetSaleStep.seat);
    expect(cubit.state.departure, isNotNull);
    expect(cubit.state.seats, isNotEmpty);
    await cubit.close();
  });

  test('un départ complet ne se choisit pas', () async {
    final GuichetSaleCubit cubit = build();
    await cubit.chooseDeparture(departure(free: 0));

    expect(cubit.state.step, GuichetSaleStep.departures);
    await cubit.close();
  });

  test('loadSeats charge le plan et passe à l\'étape place', () async {
    when(
      () => repository.seats(any()),
    ).thenAnswer((_) async => Result<List<SaleSeat>>.success(fullBus()));

    final GuichetSaleCubit cubit = build();
    await cubit.chooseDeparture(departure());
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

  test('toggleSeat remplace le choix quand on ne vend qu\'une place', () async {
    final GuichetSaleCubit cubit = build();
    cubit
      ..toggleSeat('1A')
      ..toggleSeat('1B'); // remplace 1A
    expect(cubit.state.selectedSeatCodes, <String>{'1B'});
    await cubit.close();
  });

  test(
    'toTraveller passe à la saisie voyageur quand les places sont prises',
    () async {
      final GuichetSaleCubit cubit = build(seatCount: 2);
      await cubit.chooseDeparture(departure());
      cubit
        ..toggleSeat('1A')
        ..toggleSeat('1B')
        ..toTraveller();
      expect(cubit.state.step, GuichetSaleStep.traveller);
      await cubit.close();
    },
  );

  test(
    'enregistrer les voyageurs réserve les places puis ouvre le paiement',
    () async {
      stubBook(Result<GuichetBooking>.success(booking));
      stubPaymentOptions();

      final GuichetSaleCubit cubit = await atTraveller();
      await cubit.submitTravellers(<GuichetTraveller>[traveller('1A')]);

      expect(cubit.state.step, GuichetSaleStep.settlement);
      expect(cubit.state.booking?.reference, 'A1B2C3D4');
      expect(cubit.state.travellers, hasLength(1));
      expect(cubit.state.paymentOptions, <GuichetPaymentOption>[momo]);
      await cubit.close();
    },
  );

  test(
    'réservation en échec : reste sur les voyageurs, le nouvel essai rejoue la même clé',
    () async {
      stubBook(
        const Result<GuichetBooking>.failure(
          ValidationFailure('Place déjà prise'),
        ),
      );

      final GuichetSaleCubit cubit = await atTraveller();
      await cubit.submitTravellers(<GuichetTraveller>[traveller('1A')]);
      await cubit.submitTravellers(<GuichetTraveller>[traveller('1A')]);

      expect(cubit.state.step, GuichetSaleStep.traveller);
      expect(cubit.state.errorMessage, 'Place déjà prise');
      final List<dynamic> usedKeys = verify(
        () => repository.book(
          departure: any(named: 'departure'),
          travellers: any(named: 'travellers'),
          idempotencyKey: captureAny(named: 'idempotencyKey'),
        ),
      ).captured;
      expect(usedKeys, hasLength(2));
      expect(usedKeys[0], usedKeys[1]);
      await cubit.close();
    },
  );

  test('voyageurs modifiés : nouvelle clé de réservation', () async {
    stubBook(const Result<GuichetBooking>.failure(ValidationFailure('Refusé')));

    final GuichetSaleCubit cubit = await atTraveller();
    await cubit.submitTravellers(<GuichetTraveller>[traveller('1A')]);
    await cubit.submitTravellers(<GuichetTraveller>[
      const GuichetTraveller(
        firstName: 'Awa',
        lastName: 'D',
        phone: '+229 0190000001',
        seatCode: '1A',
      ),
    ]);

    final List<dynamic> usedKeys = verify(
      () => repository.book(
        departure: any(named: 'departure'),
        travellers: any(named: 'travellers'),
        idempotencyKey: captureAny(named: 'idempotencyKey'),
      ),
    ).captured;
    expect(usedKeys[0], isNot(usedKeys[1]));
    await cubit.close();
  });

  test('retour depuis le paiement vers les voyageurs', () async {
    stubBook(Result<GuichetBooking>.success(booking));
    stubPaymentOptions();

    final GuichetSaleCubit cubit = await atTraveller();
    await cubit.submitTravellers(<GuichetTraveller>[traveller('1A')]);
    cubit.back();

    expect(cubit.state.step, GuichetSaleStep.traveller);
    await cubit.close();
  });

  test(
    'payer : billets affichés seulement une fois le paiement confirmé',
    () async {
      stubBook(Result<GuichetBooking>.success(booking));
      stubPaymentOptions();
      stubPay(
        const Result<GuichetPayment>.success(
          GuichetPayment(uuid: 'pay-1', status: GuichetPaymentStatus.pending),
        ),
      );
      when(() => repository.verifyPayment('pay-1')).thenAnswer(
        (_) async => const Result<GuichetPayment>.success(
          GuichetPayment(uuid: 'pay-1', status: GuichetPaymentStatus.confirmed),
        ),
      );

      final GuichetSaleCubit cubit = await atTraveller();
      await cubit.submitTravellers(<GuichetTraveller>[traveller('1A')]);

      await cubit.pay(option: momo, phone: '+2290190000000');
      // En attente : rien n'est annoncé payé.
      expect(cubit.state.payment?.isPending, isTrue);
      expect(cubit.state.outcome, isNull);

      await Future<void>.delayed(const Duration(milliseconds: 30));

      expect(cubit.state.step, GuichetSaleStep.issued);
      expect(cubit.state.outcome?.totalAmount, 8000);
      expect(cubit.state.outcome?.reservationUuid, booking.reservationUuid);
      expect(cubit.state.outcome?.tickets.single.shortCode, 'K7F3A2');
      await cubit.close();
    },
  );

  test(
    'paiement refusé : message, et le nouvel essai ouvre une nouvelle demande',
    () async {
      stubBook(Result<GuichetBooking>.success(booking));
      stubPaymentOptions();
      stubPay(
        const Result<GuichetPayment>.success(
          GuichetPayment(
            uuid: 'pay-1',
            status: GuichetPaymentStatus.failed,
            message: 'Solde insuffisant',
          ),
        ),
      );

      final GuichetSaleCubit cubit = await atTraveller();
      await cubit.submitTravellers(<GuichetTraveller>[traveller('1A')]);
      await cubit.pay(option: momo, phone: '+2290190000000');

      expect(cubit.state.step, GuichetSaleStep.settlement);
      expect(cubit.state.errorMessage, 'Solde insuffisant');
      expect(cubit.state.payment, isNull);

      await cubit.pay(option: momo, phone: '+2290190000000');
      final List<dynamic> usedKeys = verify(
        () => repository.pay(
          reservationUuid: any(named: 'reservationUuid'),
          option: any(named: 'option'),
          phone: any(named: 'phone'),
          idempotencyKey: captureAny(named: 'idempotencyKey'),
          network: any(named: 'network'),
        ),
      ).captured;
      expect(usedKeys[0], isNot(usedKeys[1]));
      // La réservation, elle, n'est faite qu'une fois.
      verify(
        () => repository.book(
          departure: any(named: 'departure'),
          travellers: any(named: 'travellers'),
          idempotencyKey: any(named: 'idempotencyKey'),
        ),
      ).called(1);
      await cubit.close();
    },
  );

  test('nouvelle vente : repart de la liste des départs', () async {
    when(
      () => repository.searchDepartures(
        any(),
        passengers: any(named: 'passengers'),
      ),
    ).thenAnswer(
      (_) async => Result<GuichetDepartureSearch>.success(
        GuichetDepartureSearch(outbound: <GuichetDeparture>[departure()]),
      ),
    );

    final GuichetSaleCubit cubit = await atTraveller();
    await cubit.restart();

    expect(cubit.state.step, GuichetSaleStep.departures);
    expect(cubit.state.departure, isNull);
    expect(cubit.state.selectedSeatCodes, isEmpty);
    expect(cubit.state.departures, hasLength(1));
    await cubit.close();
  });

  test('searchDepartures remonte l\'échec du serveur', () async {
    when(
      () => repository.searchDepartures(
        any(),
        passengers: any(named: 'passengers'),
      ),
    ).thenAnswer(
      (_) async => const Result<GuichetDepartureSearch>.failure(
        ServerFailure('Réseau indisponible'),
      ),
    );

    final GuichetSaleCubit cubit = build();
    await cubit.searchDepartures();

    expect(cubit.state.errorMessage, 'Réseau indisponible');
    await cubit.close();
  });

  group('aller-retour', () {
    final GuichetSearchCriteria roundCriteria = GuichetSearchCriteria(
      origin: cotonou,
      destination: parakou,
      date: DateTime(2026, 12, 10),
      roundTrip: true,
      returnDate: DateTime(2026, 12, 14),
    );

    GuichetDeparture back({int free = 10}) => GuichetDeparture(
      uuid: 'dep-back',
      lineLabel: 'Parakou → Cotonou',
      comfortLabel: 'KORA Confort',
      departsAt: DateTime(2026, 12, 14, 8),
      originName: 'Parakou',
      destinationName: 'Cotonou',
      originStopUuid: 'stop-parakou',
      destinationStopUuid: 'stop-cotonou',
      priceAmount: 8500,
      currency: 'XOF',
      seatsTotal: 56,
      seatsAvailable: free,
    );

    GuichetSaleCubit buildRound() => GuichetSaleCubit(
      repository,
      criteria: roundCriteria,
      newUuid: () => 'key-${++keys}',
      pollInterval: const Duration(milliseconds: 1),
    );

    setUp(() {
      when(
        () => repository.searchDepartures(
          any(),
          passengers: any(named: 'passengers'),
        ),
      ).thenAnswer(
        (_) async => Result<GuichetDepartureSearch>.success(
          GuichetDepartureSearch(
            outbound: <GuichetDeparture>[departure()],
            inbound: <GuichetDeparture>[back()],
          ),
        ),
      );
    });

    test('le retour ne peut pas précéder l\'aller', () {
      expect(roundCriteria.isComplete, isTrue);
      expect(
        roundCriteria.copyWith(returnDate: DateTime(2026, 12, 9)).isComplete,
        isFalse,
      );
      expect(
        GuichetSearchCriteria(
          origin: cotonou,
          destination: parakou,
          date: DateTime(2026, 12, 10),
          roundTrip: true,
        ).isComplete,
        isFalse,
      );
    });

    test('l\'aller choisi, on passe au départ retour', () async {
      final GuichetSaleCubit cubit = buildRound();
      await cubit.searchDepartures();
      expect(cubit.state.departures, <GuichetDeparture>[departure()]);
      expect(cubit.state.returnDepartures, <GuichetDeparture>[back()]);

      await cubit.chooseDeparture(departure());
      cubit
        ..toggleSeat('1A')
        ..toTraveller();

      expect(cubit.state.step, GuichetSaleStep.departures);
      expect(cubit.state.leg, GuichetLeg.inbound);
      expect(cubit.state.legDepartures, <GuichetDeparture>[back()]);

      // Retour arrière : le plan de l'aller, avec la place déjà choisie.
      cubit.back();
      expect(cubit.state.step, GuichetSaleStep.seat);
      expect(cubit.state.leg, GuichetLeg.outbound);
      expect(cubit.state.selectedSeatCodes, <String>{'1A'});
      await cubit.close();
    });

    test(
      'une seule réservation porte l\'aller et le retour, siège par siège',
      () async {
        stubBook(Result<GuichetBooking>.success(booking));
        stubPaymentOptions();
        when(
          () => repository.book(
            departure: any(named: 'departure'),
            travellers: any(named: 'travellers'),
            idempotencyKey: any(named: 'idempotencyKey'),
            returnDeparture: any(named: 'returnDeparture'),
            returnSeatCodes: any(named: 'returnSeatCodes'),
          ),
        ).thenAnswer((_) async => Result<GuichetBooking>.success(booking));

        final GuichetSaleCubit cubit = buildRound();
        await cubit.searchDepartures();
        await cubit.chooseDeparture(departure());
        cubit
          ..toggleSeat('1A')
          ..toTraveller();
        await cubit.chooseDeparture(back());
        expect(cubit.state.returnDeparture, back());
        expect(cubit.state.departure, departure());

        cubit
          ..toggleSeat('1B')
          ..toTraveller();
        expect(cubit.state.step, GuichetSaleStep.traveller);

        // Depuis la saisie, on revient au plan du retour.
        cubit.back();
        expect(cubit.state.step, GuichetSaleStep.seat);
        expect(cubit.state.leg, GuichetLeg.inbound);
        cubit.toTraveller();

        await cubit.submitTravellers(<GuichetTraveller>[traveller('1A')]);

        verify(
          () => repository.book(
            departure: departure(),
            travellers: <GuichetTraveller>[traveller('1A')],
            idempotencyKey: any(named: 'idempotencyKey'),
            returnDeparture: back(),
            returnSeatCodes: <String>['1B'],
          ),
        ).called(1);
        expect(cubit.state.step, GuichetSaleStep.settlement);
        await cubit.close();
      },
    );

    test('sans place au retour, aucune réservation ne part', () async {
      stubBook(Result<GuichetBooking>.success(booking));
      final GuichetSaleCubit cubit = buildRound();
      await cubit.searchDepartures();
      await cubit.chooseDeparture(departure());
      cubit.toggleSeat('1A');

      await cubit.submitTravellers(<GuichetTraveller>[traveller('1A')]);

      verifyNever(
        () => repository.book(
          departure: any(named: 'departure'),
          travellers: any(named: 'travellers'),
          idempotencyKey: any(named: 'idempotencyKey'),
          returnDeparture: any(named: 'returnDeparture'),
          returnSeatCodes: any(named: 'returnSeatCodes'),
        ),
      );
      await cubit.close();
    });
  });
}
