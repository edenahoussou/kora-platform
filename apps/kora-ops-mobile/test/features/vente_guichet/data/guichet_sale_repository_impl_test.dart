import 'package:flutter_test/flutter_test.dart';
import 'package:kora_ops_mobile/core/result/result.dart';
import 'package:kora_ops_mobile/features/vente_guichet/data/datasources/guichet_sale_remote_datasource.dart';
import 'package:kora_ops_mobile/features/vente_guichet/data/repositories/guichet_sale_repository_impl.dart';
import 'package:kora_ops_mobile/features/vente_guichet/domain/entities/guichet_catalog.dart';
import 'package:kora_ops_mobile/features/vente_guichet/domain/entities/guichet_payment.dart';
import 'package:kora_ops_mobile/features/vente_guichet/domain/entities/guichet_sale_outcome.dart';
import 'package:kora_ops_mobile/features/vente_guichet/domain/entities/guichet_traveller.dart';
import 'package:kora_ops_mobile/features/vente_guichet/domain/entities/sale_seat.dart';
import 'package:mocktail/mocktail.dart';

class _MockRemote extends Mock implements GuichetSaleRemoteDataSource {}

GuichetDeparture _departure(String uuid) => GuichetDeparture(
  uuid: uuid,
  lineLabel: 'Cotonou → Lomé',
  comfortLabel: 'Classique',
  departsAt: DateTime(2026, 12, 20, 7),
  originName: 'Cotonou',
  destinationName: 'Lomé',
  originStopUuid: 'o-$uuid',
  destinationStopUuid: 'd-$uuid',
  priceAmount: 6000,
  currency: 'XOF',
  seatsTotal: 50,
  seatsAvailable: 40,
);

GuichetBooking _booking(String uuid, int amount) => GuichetBooking(
  reservationUuid: uuid,
  reference: uuid.toUpperCase(),
  totalAmount: amount,
  currency: 'XOF',
  seatCodes: const <String>['1A'],
);

GuichetTicket _ticket(String uuid) => GuichetTicket(
  uuid: uuid,
  shortCode: uuid,
  qrCode: 'qr',
  passengerName: 'Ada K',
  seatCode: '1A',
);

void main() {
  late _MockRemote remote;
  late GuichetSaleRepositoryImpl repository;
  final GuichetDeparture outbound = _departure('dep-a');
  final GuichetDeparture inbound = _departure('dep-r');
  const GuichetTraveller ada = GuichetTraveller(
    firstName: 'Ada',
    lastName: 'K',
    phone: '+22990000000',
    seatCode: '1A',
  );

  setUpAll(() {
    registerFallbackValue(outbound);
    registerFallbackValue(
      const CashCounterPayment(receivedAmount: 0, payerName: ''),
    );
  });

  setUp(() {
    remote = _MockRemote();
    repository = GuichetSaleRepositoryImpl(remote);
    when(() => remote.seats(any())).thenAnswer(
      (_) async => (
        seats: const <SaleSeat>[SaleSeat(code: '1A', available: true)],
        uuidByCode: <String, String>{'1A': 'seat-1a'},
      ),
    );
    when(
      () => remote.quote(any(), passengers: any(named: 'passengers')),
    ).thenAnswer(
      (Invocation i) async =>
          'q-${(i.positionalArguments.first as GuichetDeparture).uuid}',
    );
    when(
      () => remote.hold(
        departure: any(named: 'departure'),
        quoteUuid: any(named: 'quoteUuid'),
        seatUuids: any(named: 'seatUuids'),
        idempotencyKey: any(named: 'idempotencyKey'),
        payerPhone: any(named: 'payerPhone'),
        payerName: any(named: 'payerName'),
      ),
    ).thenAnswer((Invocation i) async {
      final GuichetDeparture d =
          i.namedArguments[#departure] as GuichetDeparture;

      return _booking('res-${d.uuid}', d.uuid == 'dep-a' ? 6000 : 5500);
    });
    when(
      () => remote.savePassengers(
        departure: any(named: 'departure'),
        reservationUuid: any(named: 'reservationUuid'),
        passengers: any(named: 'passengers'),
      ),
    ).thenAnswer((_) async => null);
  });

  test(
    'un aller-retour : deux réservations, une vente au total cumulé',
    () async {
      final Result<GuichetBooking> result = await repository.book(
        departure: outbound,
        travellers: const <GuichetTraveller>[ada],
        idempotencyKey: 'k1',
        returnDeparture: inbound,
        returnSeatCodes: const <String>['1A'],
      );

      final GuichetBooking booking = result.when(
        onSuccess: (GuichetBooking b) => b,
        onFailure: (_) => fail('réservation refusée'),
      );
      expect(booking.reservationUuid, 'res-dep-a');
      expect(booking.totalAmount, 11500);
      expect(
        booking.legs.map((GuichetBookingLeg l) => l.reservationUuid),
        <String>['res-dep-a', 'res-dep-r'],
      );
      verify(
        () => remote.hold(
          departure: inbound,
          quoteUuid: 'q-dep-r',
          seatUuids: <String>['seat-1a'],
          idempotencyKey: 'k1-retour',
          payerPhone: any(named: 'payerPhone'),
          payerName: any(named: 'payerName'),
        ),
      ).called(1);
    },
  );

  test(
    'espèces : chaque trajet reçoit son prix, le dernier la monnaie',
    () async {
      await repository.book(
        departure: outbound,
        travellers: const <GuichetTraveller>[ada],
        idempotencyKey: 'k1',
        returnDeparture: inbound,
        returnSeatCodes: const <String>['1A'],
      );
      when(
        () => remote.payAtCounter(
          departureUuid: any(named: 'departureUuid'),
          reservationUuid: any(named: 'reservationUuid'),
          amount: any(named: 'amount'),
          payment: any(named: 'payment'),
          idempotencyKey: any(named: 'idempotencyKey'),
          cashReceived: any(named: 'cashReceived'),
        ),
      ).thenAnswer(
        (_) async => const GuichetPayment(
          uuid: 'p',
          status: GuichetPaymentStatus.confirmed,
        ),
      );

      final Result<GuichetPayment> paid = await repository.payAtCounter(
        reservationUuid: 'res-dep-a',
        amount: 11500,
        payment: const CashCounterPayment(
          receivedAmount: 12000,
          payerName: 'Ada K',
        ),
        idempotencyKey: 'pay',
      );

      expect(paid.isSuccess, isTrue);
      verify(
        () => remote.payAtCounter(
          departureUuid: 'dep-a',
          reservationUuid: 'res-dep-a',
          amount: 6000,
          payment: any(named: 'payment'),
          idempotencyKey: 'pay',
          cashReceived: 6000,
        ),
      ).called(1);
      verify(
        () => remote.payAtCounter(
          departureUuid: 'dep-r',
          reservationUuid: 'res-dep-r',
          amount: 5500,
          payment: any(named: 'payment'),
          idempotencyKey: 'pay-1',
          cashReceived: 6000,
        ),
      ).called(1);
    },
  );

  test(
    'les billets de l’aller et du retour, ou rien tant qu’il en manque',
    () async {
      await repository.book(
        departure: outbound,
        travellers: const <GuichetTraveller>[ada],
        idempotencyKey: 'k1',
        returnDeparture: inbound,
        returnSeatCodes: const <String>['1A'],
      );
      when(
        () => remote.tickets('res-dep-a'),
      ).thenAnswer((_) async => <GuichetTicket>[_ticket('A')]);
      when(
        () => remote.tickets('res-dep-r'),
      ).thenAnswer((_) async => <GuichetTicket>[]);

      final Result<List<GuichetTicket>> pending = await repository.tickets(
        'res-dep-a',
      );
      expect(
        pending.when(
          onSuccess: (List<GuichetTicket> t) => t.length,
          onFailure: (_) => -1,
        ),
        0,
      );

      when(
        () => remote.tickets('res-dep-r'),
      ).thenAnswer((_) async => <GuichetTicket>[_ticket('R')]);
      final Result<List<GuichetTicket>> issued = await repository.tickets(
        'res-dep-a',
      );
      expect(
        issued.when(
          onSuccess: (List<GuichetTicket> t) =>
              t.map((GuichetTicket x) => x.uuid).toList(),
          onFailure: (_) => <String>[],
        ),
        <String>['A', 'R'],
      );
    },
  );

  test(
    'une vente inconnue (app relancée) ne s’encaisse pas à l’aveugle',
    () async {
      final Result<GuichetPayment> paid = await repository.payAtCounter(
        reservationUuid: 'inconnue',
        amount: 6000,
        payment: const CashCounterPayment(
          receivedAmount: 6000,
          payerName: 'Ada K',
        ),
        idempotencyKey: 'pay',
      );

      expect(paid.isFailure, isTrue);
    },
  );
}
