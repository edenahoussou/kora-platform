// Le compte sans numéro de téléphone, refusé par le serveur au devis comme
// au blocage (422 `payer_phone_required`).
//
// Réduit à un `ValidationFailure` générique, ce refus ne mènerait nulle
// part : l'écran ne saurait pas qu'il faut compléter le profil. Le dépôt
// le relève donc en `PayerPhoneRequiredFailure`, sur les deux points
// d'entrée, pour que le récapitulatif propose d'aller ajouter le numéro.

import 'package:dartz/dartz.dart';
import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:kora_app_passenger/core/error/failures.dart';
import 'package:kora_app_passenger/features/booking/data/datasources/booking_cache_local_data_source.dart';
import 'package:kora_app_passenger/features/booking/data/datasources/reservation_remote_data_source.dart';
import 'package:kora_app_passenger/features/booking/data/repositories/reservation_repository_impl.dart';
import 'package:kora_app_passenger/features/booking/domain/entities/city.dart';
import 'package:kora_app_passenger/features/booking/domain/entities/departure.dart';
import 'package:kora_app_passenger/features/booking/domain/entities/group_payer.dart';
import 'package:kora_app_passenger/features/booking/domain/entities/group_quote.dart';
import 'package:kora_app_passenger/features/booking/domain/entities/itinerary.dart';
import 'package:kora_app_passenger/features/booking/domain/entities/journey.dart';
import 'package:kora_app_passenger/features/booking/domain/entities/line.dart';
import 'package:kora_app_passenger/features/booking/domain/entities/price.dart';
import 'package:kora_app_passenger/features/booking/domain/entities/seat.dart';
import 'package:mocktail/mocktail.dart';
import 'package:shared_preferences/shared_preferences.dart';

class _MockDio extends Mock implements Dio {}

void main() {
  late _MockDio dio;
  late ReservationRepositoryImpl repository;

  final departure = Departure(
    id: '56f674c2-7795-4427-9839-ff5de7345ade',
    line: const Line(
      id: 'l-1',
      code: 'L1',
      origin: City(id: 'Cotonou', name: 'Cotonou', code: 'COT'),
      destination: City(id: 'Abidjan', name: 'Abidjan', code: 'ABI'),
      duration: Duration(minutes: 1110),
      distanceKm: 0,
    ),
    departsAt: DateTime(2026, 9, 9, 7),
    comfort: BusComfort.confort,
    price: const Price(31600),
    seatsTotal: 55,
    seatsAvailable: 32,
    originStopId: 'd27a305c-4a4b-405c-9ba6-0371e69024dd',
    destinationStopId: '6b0c1666-6eaa-4b67-a216-df1667ae6be1',
  );

  const quote = GroupQuote(
    id: 'e0f1a2b3-4c5d-6e7f-8091-a2b3c4d5e6f7',
    subtotal: Price(31600),
    total: Price(31600),
    passengerCount: 1,
  );

  const message =
      'Ajoutez un numéro de téléphone à votre profil avant de continuer '
      'l’achat.';

  /// Le 422 que pose le gestionnaire global pour toute validation qui
  /// échoue sur `payer.phone`.
  DioException phoneRequired({
    bool withCode = true,
    bool withErrorsKey = true,
  }) => DioException(
    requestOptions: RequestOptions(path: '/'),
    type: DioExceptionType.badResponse,
    response: Response<dynamic>(
      requestOptions: RequestOptions(path: '/'),
      statusCode: 422,
      data: {
        'message': message,
        if (withErrorsKey)
          'errors': {
            'payer.phone': [message],
          },
        if (withCode)
          'error': {'code': 'payer_phone_required', 'message': message},
      },
    ),
  );

  setUp(() async {
    dio = _MockDio();
    SharedPreferences.setMockInitialValues({});
    final prefs = await SharedPreferences.getInstance();
    repository = ReservationRepositoryImpl(
      ReservationRemoteDataSource(dio),
      BookingCacheLocalDataSource(prefs),
    );
  });

  Failure? failureOf(Either<Failure, Object?> result) =>
      result.fold((failure) => failure, (_) => null);

  test(
    'le devis sans numéro mène au profil, pas à un message générique',
    () async {
      when(
        () => dio.post<dynamic>(any(), data: any(named: 'data')),
      ).thenThrow(phoneRequired());

      final result = await repository.groupQuote(
        journey: Journey(outbound: Itinerary.direct(departure)),
        passengers: 1,
      );

      expect(result.isLeft(), isTrue);
      expect(failureOf(result), isA<PayerPhoneRequiredFailure>());
      expect(failureOf(result)!.message, contains('numéro de téléphone'));
    },
  );

  test('le blocage sans numéro remonte le même cas', () async {
    when(
      () => dio.post<dynamic>(any(), data: any(named: 'data')),
    ).thenThrow(phoneRequired());

    final result = await repository.holdGroup(
      quote: quote,
      journey: Journey(
        outbound: Itinerary.direct(departure),
        seatsByLeg: const [
          [Seat(id: 'st-1', label: '4A', row: 4, column: 1)],
        ],
      ),
      payer: const GroupPayer.personal(),
      idempotencyKey: 'kora-1',
    );

    expect(failureOf(result), isA<PayerPhoneRequiredFailure>());
  });

  test('le code suffit, même sans la clé `errors`', () async {
    // Le serveur courant renvoie les deux ; un allègement de sa réponse ne
    // doit pas faire retomber le cas en message générique.
    when(
      () => dio.post<dynamic>(any(), data: any(named: 'data')),
    ).thenThrow(phoneRequired(withErrorsKey: false));

    final result = await repository.groupQuote(
      journey: Journey(outbound: Itinerary.direct(departure)),
      passengers: 1,
    );

    expect(failureOf(result), isA<PayerPhoneRequiredFailure>());
  });

  test('un autre 422 reste une erreur de validation ordinaire', () async {
    // Un code promo refusé, par exemple : rien à voir avec le profil, et
    // le confondre enverrait le voyageur corriger un numéro qui va bien.
    when(() => dio.post<dynamic>(any(), data: any(named: 'data'))).thenThrow(
      DioException(
        requestOptions: RequestOptions(path: '/'),
        type: DioExceptionType.badResponse,
        response: Response<dynamic>(
          requestOptions: RequestOptions(path: '/'),
          statusCode: 422,
          data: {
            'message': 'Code promo invalide.',
            'errors': {
              'promo_code': ['Code promo invalide.'],
            },
          },
        ),
      ),
    );

    final result = await repository.groupQuote(
      journey: Journey(outbound: Itinerary.direct(departure)),
      passengers: 1,
    );

    expect(failureOf(result), isA<ValidationFailure>());
    expect(failureOf(result), isNot(isA<PayerPhoneRequiredFailure>()));
  });
}
