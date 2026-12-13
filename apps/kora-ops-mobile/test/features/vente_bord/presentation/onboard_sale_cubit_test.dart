import 'package:flutter_test/flutter_test.dart';
import 'package:kora_ops_mobile/core/errors/failures.dart';
import 'package:kora_ops_mobile/core/result/result.dart';
import 'package:kora_ops_mobile/features/vente_bord/domain/entities/onboard_fare.dart';
import 'package:kora_ops_mobile/features/vente_bord/domain/entities/onboard_sale.dart';
import 'package:kora_ops_mobile/features/vente_bord/domain/entities/onboard_seat.dart';
import 'package:kora_ops_mobile/features/vente_bord/domain/entities/onboard_segment.dart';
import 'package:kora_ops_mobile/features/vente_bord/domain/repositories/onboard_sale_repository.dart';
import 'package:kora_ops_mobile/features/vente_bord/presentation/cubit/onboard_sale_cubit.dart';
import 'package:mocktail/mocktail.dart';

class _MockRepository extends Mock implements OnboardSaleRepository {}

const OnboardStop cotonou = OnboardStop(
  uuid: 'stop-cotonou',
  name: 'Cotonou',
  order: 1,
  boardable: false,
  served: true,
);
const OnboardStop bohicon = OnboardStop(
  uuid: 'stop-bohicon',
  name: 'Bohicon',
  order: 2,
  boardable: true,
  served: false,
);
const OnboardStop parakou = OnboardStop(
  uuid: 'stop-parakou',
  name: 'Parakou',
  order: 3,
  boardable: false,
  served: false,
);

const OnboardSaleWindow openWindow = OnboardSaleWindow(
  sellable: true,
  stops: <OnboardStop>[cotonou, bohicon, parakou],
  currentStopUuid: 'stop-cotonou',
);

final OnboardFare fare = OnboardFare(
  quoteUuid: 'quote-1',
  amount: 5000,
  currency: 'XOF',
  expiresAt: DateTime.now().add(const Duration(minutes: 10)),
);

const OnboardHold hold = OnboardHold(
  reservationUuid: 'reservation-1',
  seatCode: '12A',
);

const OnboardTraveller traveller = OnboardTraveller(
  fullName: 'Awa Diallo',
  phone: '+22997000000',
  seatCode: '12A',
);

const OnboardPaymentOption cashOption = OnboardPaymentOption(
  code: 'cash',
  label: 'Espèces',
  enabled: true,
);

const OnboardTicket ticket = OnboardTicket(
  uuid: 'ticket-1',
  reference: 'KB-2026-0001',
  seatCode: '12A',
  travellerName: 'Awa Diallo',
  originName: 'Bohicon',
  destinationName: 'Parakou',
  amount: 5000,
  currency: 'XOF',
);

void main() {
  late _MockRepository repository;

  /// Clés tirées dans l'ordre, pour pouvoir affirmer laquelle a servi.
  late List<String> keysHandedOut;

  OnboardSaleCubit buildCubit() {
    keysHandedOut = <String>[];
    int next = 0;

    return OnboardSaleCubit(
      repository,
      departureUuid: 'departure-1',
      newUuid: () {
        final String key = 'key-${++next}';
        keysHandedOut.add(key);

        return key;
      },
    );
  }

  /// Amène le cubit jusqu'à la place retenue, toutes étapes réussies.
  Future<OnboardSaleCubit> cubitAtSettlement() async {
    final OnboardSaleCubit cubit = buildCubit();
    await cubit.open();
    cubit.chooseOrigin(bohicon);
    cubit.chooseDestination(parakou);
    await cubit.loadSeats();
    cubit.toggleSeat('12A');
    cubit.goToTraveller();
    await cubit.submitTravellers(<OnboardTraveller>[traveller]);
    await cubit.holdSeat();

    return cubit;
  }

  setUpAll(() {
    registerFallbackValue(fare);
    registerFallbackValue(<OnboardTraveller>[traveller]);
    registerFallbackValue(cashOption);
  });

  setUp(() {
    repository = _MockRepository();

    when(() => repository.saleWindow(any())).thenAnswer(
      (_) async => const Result<OnboardSaleWindow>.success(openWindow),
    );
    when(
      () => repository.seats(
        departureUuid: any(named: 'departureUuid'),
        originStopUuid: any(named: 'originStopUuid'),
        destinationStopUuid: any(named: 'destinationStopUuid'),
      ),
    ).thenAnswer(
      (_) async => const Result<List<OnboardSeat>>.success(<OnboardSeat>[
        OnboardSeat(code: '12A', available: true),
      ]),
    );
    when(
      () => repository.quote(
        departureUuid: any(named: 'departureUuid'),
        originStopUuid: any(named: 'originStopUuid'),
        destinationStopUuid: any(named: 'destinationStopUuid'),
        passengers: any(named: 'passengers'),
      ),
    ).thenAnswer((_) async => Result<OnboardFare>.success(fare));
    when(
      () => repository.hold(
        departureUuid: any(named: 'departureUuid'),
        fare: any(named: 'fare'),
        originStopUuid: any(named: 'originStopUuid'),
        destinationStopUuid: any(named: 'destinationStopUuid'),
        travellers: any(named: 'travellers'),
        idempotencyKey: any(named: 'idempotencyKey'),
      ),
    ).thenAnswer((_) async => const Result<OnboardHold>.success(hold));
    when(() => repository.paymentOptions(any())).thenAnswer(
      (_) async => const Result<List<OnboardPaymentOption>>.success(
        <OnboardPaymentOption>[cashOption],
      ),
    );
    when(
      () => repository.tickets(
        departureUuid: any(named: 'departureUuid'),
        reservationUuid: any(named: 'reservationUuid'),
      ),
    ).thenAnswer(
      (_) async =>
          const Result<List<OnboardTicket>>.success(<OnboardTicket>[ticket]),
    );
  });

  group('ce que le serveur autorise', () {
    test('un départ que le serveur refuse ne laisse rien vendre', () async {
      when(() => repository.saleWindow(any())).thenAnswer(
        (_) async => const Result<OnboardSaleWindow>.success(
          OnboardSaleWindow(
            sellable: false,
            stops: <OnboardStop>[],
            reason: 'not_assigned',
          ),
        ),
      );

      final OnboardSaleCubit cubit = buildCubit();
      await cubit.open();

      expect(cubit.state.step, OnboardSaleStep.blocked);
      expect(cubit.state.blockedReason, 'Ce départ ne vous est pas affecté.');
    });

    test(
      'une fenêtre ouverte mais sans arrêt de montée reste fermée',
      () async {
        // Vente déclarée possible, mais plus aucun arrêt où monter : il
        // n'y a rien à vendre, et le dire vaut mieux qu'un écran vide.
        when(() => repository.saleWindow(any())).thenAnswer(
          (_) async => const Result<OnboardSaleWindow>.success(
            OnboardSaleWindow(
              sellable: true,
              stops: <OnboardStop>[cotonou, parakou],
            ),
          ),
        );

        final OnboardSaleCubit cubit = buildCubit();
        await cubit.open();

        expect(cubit.state.step, OnboardSaleStep.blocked);
      },
    );

    test('on ne descend jamais avant d’être monté', () async {
      final OnboardSaleCubit cubit = buildCubit();
      await cubit.open();
      cubit.chooseOrigin(bohicon);

      final List<OnboardStop> destinations = cubit.state.window
          .destinationsAfter(bohicon);

      expect(destinations.map((OnboardStop stop) => stop.uuid), <String>[
        'stop-parakou',
      ]);
    });

    test('changer de montée oublie la place et le tarif', () async {
      final OnboardSaleCubit cubit = buildCubit();
      await cubit.open();
      cubit.chooseOrigin(bohicon);
      cubit.chooseDestination(parakou);
      await cubit.loadSeats();
      cubit.toggleSeat('12A');

      cubit.chooseOrigin(bohicon);

      expect(cubit.state.destination, isNull);
      expect(cubit.state.selectedSeatCodes, isEmpty);
      expect(cubit.state.fare, isNull);
    });
  });

  group('nombre de places', () {
    setUp(() {
      when(
        () => repository.seats(
          departureUuid: any(named: 'departureUuid'),
          originStopUuid: any(named: 'originStopUuid'),
          destinationStopUuid: any(named: 'destinationStopUuid'),
        ),
      ).thenAnswer(
        (_) async => const Result<List<OnboardSeat>>.success(<OnboardSeat>[
          OnboardSeat(code: '12A', available: true),
          OnboardSeat(code: '12B', available: true),
          OnboardSeat(code: '12C', available: true),
        ]),
      );
    });

    Future<OnboardSaleCubit> cubitAtSeats(int count) async {
      final OnboardSaleCubit cubit = buildCubit();
      await cubit.open();
      cubit.chooseOrigin(bohicon);
      cubit.chooseDestination(parakou);
      cubit.setSeatCount(count);
      await cubit.loadSeats();

      return cubit;
    }

    test('on ne choisit pas plus de sièges que de places demandées', () async {
      final OnboardSaleCubit cubit = await cubitAtSeats(2);
      cubit.toggleSeat('12A');
      cubit.toggleSeat('12B');
      cubit.toggleSeat('12C');

      expect(cubit.state.selectedSeatCodes, <String>{'12A', '12B'});
      expect(cubit.state.hasAllSeats, isTrue);
    });

    test('retoucher un siège choisi le libère', () async {
      final OnboardSaleCubit cubit = await cubitAtSeats(2);
      cubit.toggleSeat('12A');
      cubit.toggleSeat('12A');

      expect(cubit.state.selectedSeatCodes, isEmpty);
    });

    test(
      'pas de saisie voyageur tant que toutes les places ne sont pas choisies',
      () async {
        final OnboardSaleCubit cubit = await cubitAtSeats(2);
        cubit.toggleSeat('12A');
        cubit.goToTraveller();

        expect(cubit.state.step, OnboardSaleStep.seat);
      },
    );

    test('réduire le nombre de places oublie les sièges en trop', () async {
      final OnboardSaleCubit cubit = await cubitAtSeats(3);
      cubit.toggleSeat('12A');
      cubit.toggleSeat('12B');
      cubit.toggleSeat('12C');

      cubit.setSeatCount(1);

      expect(cubit.state.seatCount, 1);
      expect(cubit.state.selectedSeatCodes, <String>{'12A'});
    });

    test('un voyageur par place, tous envoyés au hold', () async {
      final OnboardSaleCubit cubit = await cubitAtSeats(2);
      cubit.toggleSeat('12A');
      cubit.toggleSeat('12B');
      cubit.goToTraveller();

      // Un voyageur de moins que de places : on ne demande pas de tarif.
      await cubit.submitTravellers(<OnboardTraveller>[traveller]);
      expect(cubit.state.step, OnboardSaleStep.traveller);

      const OnboardTraveller second = OnboardTraveller(
        fullName: 'Koffi Mensah',
        phone: '+22996000000',
        seatCode: '12B',
      );
      await cubit.submitTravellers(<OnboardTraveller>[traveller, second]);
      await cubit.holdSeat();

      final List<OnboardTraveller> sent =
          verify(
                () => repository.hold(
                  departureUuid: any(named: 'departureUuid'),
                  fare: any(named: 'fare'),
                  originStopUuid: any(named: 'originStopUuid'),
                  destinationStopUuid: any(named: 'destinationStopUuid'),
                  travellers: captureAny(named: 'travellers'),
                  idempotencyKey: any(named: 'idempotencyKey'),
                ),
              ).captured.single
              as List<OnboardTraveller>;

      expect(sent, <OnboardTraveller>[traveller, second]);
      expect(cubit.state.step, OnboardSaleStep.settlement);
    });
  });

  group('une vente, une clé', () {
    test('la même clé sert au hold et à l’encaissement', () async {
      when(
        () => repository.settle(
          departureUuid: any(named: 'departureUuid'),
          reservationUuid: any(named: 'reservationUuid'),
          option: any(named: 'option'),
          idempotencyKey: any(named: 'idempotencyKey'),
          amountReceived: any(named: 'amountReceived'),
          payerPhone: any(named: 'payerPhone'),
          mobileMoneyNetwork: any(named: 'mobileMoneyNetwork'),
          providerReference: any(named: 'providerReference'),
        ),
      ).thenAnswer(
        (_) async => const Result<OnboardSettlement>.success(
          OnboardSettlement(status: OnboardSettlementStatus.confirmed),
        ),
      );

      final OnboardSaleCubit cubit = await cubitAtSettlement();
      await cubit.settle(option: cashOption);

      // Une seule clé tirée pour toute la vente.
      expect(keysHandedOut, <String>['key-1']);

      final String holdKey =
          verify(
                () => repository.hold(
                  departureUuid: any(named: 'departureUuid'),
                  fare: any(named: 'fare'),
                  originStopUuid: any(named: 'originStopUuid'),
                  destinationStopUuid: any(named: 'destinationStopUuid'),
                  travellers: any(named: 'travellers'),
                  idempotencyKey: captureAny(named: 'idempotencyKey'),
                ),
              ).captured.single
              as String;

      final String settleKey =
          verify(
                () => repository.settle(
                  departureUuid: any(named: 'departureUuid'),
                  reservationUuid: any(named: 'reservationUuid'),
                  option: any(named: 'option'),
                  idempotencyKey: captureAny(named: 'idempotencyKey'),
                  amountReceived: any(named: 'amountReceived'),
                  payerPhone: any(named: 'payerPhone'),
                  mobileMoneyNetwork: any(named: 'mobileMoneyNetwork'),
                  providerReference: any(named: 'providerReference'),
                ),
              ).captured.single
              as String;

      expect(settleKey, holdKey);
    });

    test('un hold rejoué après échec garde la clé du premier essai', () async {
      // Premier essai refusé par le réseau, second accepté : côté
      // serveur, les deux doivent retomber sur la même réservation.
      final List<String> keysSeen = <String>[];
      bool first = true;
      when(
        () => repository.hold(
          departureUuid: any(named: 'departureUuid'),
          fare: any(named: 'fare'),
          originStopUuid: any(named: 'originStopUuid'),
          destinationStopUuid: any(named: 'destinationStopUuid'),
          travellers: any(named: 'travellers'),
          idempotencyKey: any(named: 'idempotencyKey'),
        ),
      ).thenAnswer((Invocation call) async {
        keysSeen.add(call.namedArguments[#idempotencyKey] as String);
        if (first) {
          first = false;

          return const Result<OnboardHold>.failure(NetworkFailure());
        }

        return const Result<OnboardHold>.success(hold);
      });

      final OnboardSaleCubit cubit = buildCubit();
      await cubit.open();
      cubit.chooseOrigin(bohicon);
      cubit.chooseDestination(parakou);
      await cubit.loadSeats();
      cubit.toggleSeat('12A');
      cubit.goToTraveller();
      await cubit.submitTravellers(<OnboardTraveller>[traveller]);

      await cubit.holdSeat();
      await cubit.holdSeat();

      expect(keysSeen, <String>['key-1', 'key-1']);
      expect(keysHandedOut, <String>['key-1']);
    });

    test('une vente neuve tire une nouvelle clé', () async {
      final OnboardSaleCubit cubit = await cubitAtSettlement();
      cubit.reset();

      await cubit.open();
      cubit.chooseOrigin(bohicon);
      cubit.chooseDestination(parakou);
      await cubit.loadSeats();
      cubit.toggleSeat('12A');
      cubit.goToTraveller();
      await cubit.submitTravellers(<OnboardTraveller>[traveller]);
      await cubit.holdSeat();

      expect(keysHandedOut, <String>['key-1', 'key-2']);
    });
  });

  group('rien n’est acquis sans le serveur', () {
    test('un encaissement en attente n’émet aucun billet', () async {
      when(
        () => repository.settle(
          departureUuid: any(named: 'departureUuid'),
          reservationUuid: any(named: 'reservationUuid'),
          option: any(named: 'option'),
          idempotencyKey: any(named: 'idempotencyKey'),
          amountReceived: any(named: 'amountReceived'),
          payerPhone: any(named: 'payerPhone'),
          mobileMoneyNetwork: any(named: 'mobileMoneyNetwork'),
          providerReference: any(named: 'providerReference'),
        ),
      ).thenAnswer(
        (_) async => const Result<OnboardSettlement>.success(
          OnboardSettlement(
            status: OnboardSettlementStatus.pending,
            paymentUuid: 'payment-1',
            pollingIntervalSeconds: 60,
          ),
        ),
      );

      final OnboardSaleCubit cubit = await cubitAtSettlement();
      await cubit.settle(option: cashOption);

      expect(cubit.state.step, OnboardSaleStep.settlement);
      expect(cubit.state.tickets, isEmpty);
      expect(cubit.state.isSaleComplete, isFalse);
      verifyNever(
        () => repository.tickets(
          departureUuid: any(named: 'departureUuid'),
          reservationUuid: any(named: 'reservationUuid'),
        ),
      );

      await cubit.close();
    });

    test('un statut inconnu vaut attente, jamais confirmation', () async {
      when(
        () => repository.settle(
          departureUuid: any(named: 'departureUuid'),
          reservationUuid: any(named: 'reservationUuid'),
          option: any(named: 'option'),
          idempotencyKey: any(named: 'idempotencyKey'),
          amountReceived: any(named: 'amountReceived'),
          payerPhone: any(named: 'payerPhone'),
          mobileMoneyNetwork: any(named: 'mobileMoneyNetwork'),
          providerReference: any(named: 'providerReference'),
        ),
      ).thenAnswer(
        (_) async => const Result<OnboardSettlement>.success(
          OnboardSettlement(
            status: OnboardSettlementStatus.pending,
            paymentUuid: 'payment-1',
            pollingIntervalSeconds: 60,
          ),
        ),
      );

      final OnboardSaleCubit cubit = await cubitAtSettlement();
      await cubit.settle(option: cashOption);

      expect(cubit.state.isSaleComplete, isFalse);

      await cubit.close();
    });

    test('un encaissement refusé le dit, sans billet', () async {
      when(
        () => repository.settle(
          departureUuid: any(named: 'departureUuid'),
          reservationUuid: any(named: 'reservationUuid'),
          option: any(named: 'option'),
          idempotencyKey: any(named: 'idempotencyKey'),
          amountReceived: any(named: 'amountReceived'),
          payerPhone: any(named: 'payerPhone'),
          mobileMoneyNetwork: any(named: 'mobileMoneyNetwork'),
          providerReference: any(named: 'providerReference'),
        ),
      ).thenAnswer(
        (_) async => const Result<OnboardSettlement>.success(
          OnboardSettlement(
            status: OnboardSettlementStatus.failed,
            message: 'Solde insuffisant.',
          ),
        ),
      );

      final OnboardSaleCubit cubit = await cubitAtSettlement();
      await cubit.settle(option: cashOption);

      expect(cubit.state.step, OnboardSaleStep.settlement);
      expect(cubit.state.tickets, isEmpty);
      expect(cubit.state.errorMessage, 'Solde insuffisant.');
    });

    test(
      'confirmé mais billet pas encore émis : on attend, on n’annonce pas',
      () async {
        when(
          () => repository.settle(
            departureUuid: any(named: 'departureUuid'),
            reservationUuid: any(named: 'reservationUuid'),
            option: any(named: 'option'),
            idempotencyKey: any(named: 'idempotencyKey'),
            amountReceived: any(named: 'amountReceived'),
            payerPhone: any(named: 'payerPhone'),
            mobileMoneyNetwork: any(named: 'mobileMoneyNetwork'),
            providerReference: any(named: 'providerReference'),
          ),
        ).thenAnswer(
          (_) async => const Result<OnboardSettlement>.success(
            OnboardSettlement(status: OnboardSettlementStatus.confirmed),
          ),
        );
        when(
          () => repository.tickets(
            departureUuid: any(named: 'departureUuid'),
            reservationUuid: any(named: 'reservationUuid'),
          ),
        ).thenAnswer(
          (_) async =>
              const Result<List<OnboardTicket>>.success(<OnboardTicket>[]),
        );

        final OnboardSaleCubit cubit = await cubitAtSettlement();
        await cubit.settle(option: cashOption);

        expect(cubit.state.step, OnboardSaleStep.settlement);
        expect(cubit.state.isSaleComplete, isFalse);
      },
    );

    test('confirmé et billet reçu : la vente est complète', () async {
      when(
        () => repository.settle(
          departureUuid: any(named: 'departureUuid'),
          reservationUuid: any(named: 'reservationUuid'),
          option: any(named: 'option'),
          idempotencyKey: any(named: 'idempotencyKey'),
          amountReceived: any(named: 'amountReceived'),
          payerPhone: any(named: 'payerPhone'),
          mobileMoneyNetwork: any(named: 'mobileMoneyNetwork'),
          providerReference: any(named: 'providerReference'),
        ),
      ).thenAnswer(
        (_) async => const Result<OnboardSettlement>.success(
          OnboardSettlement(status: OnboardSettlementStatus.confirmed),
        ),
      );

      final OnboardSaleCubit cubit = await cubitAtSettlement();
      await cubit.settle(option: cashOption);

      expect(cubit.state.step, OnboardSaleStep.issued);
      expect(cubit.state.tickets.single.reference, 'KB-2026-0001');
      expect(cubit.state.isSaleComplete, isTrue);
    });

    test('un tarif périmé ne retient aucune place', () async {
      when(
        () => repository.quote(
          departureUuid: any(named: 'departureUuid'),
          originStopUuid: any(named: 'originStopUuid'),
          destinationStopUuid: any(named: 'destinationStopUuid'),
          passengers: any(named: 'passengers'),
        ),
      ).thenAnswer(
        (_) async => Result<OnboardFare>.success(
          OnboardFare(
            quoteUuid: 'quote-old',
            amount: 5000,
            currency: 'XOF',
            expiresAt: DateTime.now().subtract(const Duration(minutes: 1)),
          ),
        ),
      );

      final OnboardSaleCubit cubit = buildCubit();
      await cubit.open();
      cubit.chooseOrigin(bohicon);
      cubit.chooseDestination(parakou);
      await cubit.loadSeats();
      cubit.toggleSeat('12A');
      cubit.goToTraveller();
      await cubit.submitTravellers(<OnboardTraveller>[traveller]);

      await cubit.holdSeat();

      verifyNever(
        () => repository.hold(
          departureUuid: any(named: 'departureUuid'),
          fare: any(named: 'fare'),
          originStopUuid: any(named: 'originStopUuid'),
          destinationStopUuid: any(named: 'destinationStopUuid'),
          travellers: any(named: 'travellers'),
          idempotencyKey: any(named: 'idempotencyKey'),
        ),
      );
      expect(cubit.state.fare, isNull);
    });

    test('depuis l’encaissement, le retour ne lâche pas la place', () async {
      final OnboardSaleCubit cubit = await cubitAtSettlement();
      expect(cubit.state.step, OnboardSaleStep.settlement);

      cubit.back();

      expect(cubit.state.step, OnboardSaleStep.settlement);
      expect(cubit.state.hold, isNotNull);
    });
  });
}
