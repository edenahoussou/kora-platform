import 'package:dio/dio.dart';

import '../../../../core/constants/api_constants.dart';
import '../../domain/entities/guichet_catalog.dart';
import '../../domain/entities/guichet_payment.dart';
import '../../domain/entities/guichet_sale_outcome.dart';
import '../../domain/entities/sale_seat.dart';
import '../models/guichet_sale_dtos.dart';

/// Vente guichet — appels à l'**API de l'app passager** (`bus/*`,
/// `bookings/*`, `payments/*`), avec le jeton du convoyeur.
///
/// Mêmes contrats que l'app passager : on n'y ajoute rien que le serveur
/// ne sache déjà lire.
abstract class GuichetSaleRemoteDataSource {
  Future<List<GuichetCity>> cities();

  /// Sur un aller-retour, le serveur rend les deux sens à la fois.
  Future<GuichetDepartureSearch> searchDepartures(
    GuichetSearchCriteria criteria, {
    required int passengers,
  });

  Future<({List<SaleSeat> seats, Map<String, String> uuidByCode})> seats(
    GuichetDeparture departure,
  );

  /// Un seul devis pour tout le voyage : l'aller, puis le retour s'il y
  /// en a un (convention de l'app passager et du guichet web).
  Future<String?> quote(
    GuichetDeparture departure, {
    required int passengers,
    GuichetDeparture? returnDeparture,
  });

  /// [seatUuidsByLeg] : les sièges de l'aller, puis ceux du retour ; le
  /// voyageur d'indice `i` occupe le i-ième siège de chaque sens.
  Future<GuichetBooking?> hold({
    required String quoteUuid,
    required List<List<String>> seatUuidsByLeg,
    required String idempotencyKey,
    required String payerPhone,
    String? payerName,
  });

  Future<GuichetBooking?> savePassengers({
    required String reservationUuid,
    required List<Map<String, dynamic>> passengers,
  });

  Future<List<GuichetPaymentOption>> paymentOptions();

  Future<GuichetPayment?> initiatePayment({
    required String reservationUuid,
    required GuichetPaymentOption option,
    required String phone,
    required String idempotencyKey,
    String? network,
  });

  Future<GuichetPayment?> verifyPayment(String paymentUuid);

  Future<GuichetPayment?> payAtCounter({
    required String reservationUuid,
    required int amount,
    required CounterPayment payment,
    required String idempotencyKey,
  });

  Future<List<GuichetTicket>> tickets(String reservationUuid);

  /// `GET bookings/{uuid}` : le statut de la réservation (`data.status`).
  Future<String?> reservationStatus(String reservationUuid);
}

class GuichetSaleRemoteDataSourceImpl implements GuichetSaleRemoteDataSource {
  GuichetSaleRemoteDataSourceImpl(this._dio);

  final Dio _dio;

  @override
  Future<List<GuichetCity>> cities() async {
    final Response<dynamic> response = await _dio.get<dynamic>(
      ApiConstants.busCities,
    );

    return GuichetSaleDtos.cities(response.data);
  }

  @override
  Future<GuichetDepartureSearch> searchDepartures(
    GuichetSearchCriteria criteria, {
    required int passengers,
  }) async {
    final GuichetCity? origin = criteria.origin;
    final GuichetCity? destination = criteria.destination;
    final DateTime? date = criteria.date;
    if (origin == null || destination == null || date == null) {
      return const GuichetDepartureSearch(outbound: <GuichetDeparture>[]);
    }
    final DateTime? returnDate = criteria.returnDate;

    final Response<dynamic> response = await _dio.get<dynamic>(
      ApiConstants.busItineraries,
      queryParameters: <String, dynamic>{
        // Le nom tel que `bus/cities` l'a donné : le serveur explore
        // lui-même les arrêts de la ville.
        'from_city': origin.name,
        'to_city': destination.name,
        'date': _isoDay(date),
        'passenger_count': passengers,
        // Même contrat que l'app passager : un aller-retour change la
        // forme de la réponse en `{outbound, inbound}`.
        if (criteria.roundTrip) ...<String, dynamic>{
          'trip_type': 'round_trip',
          if (returnDate != null) 'return_date': _isoDay(returnDate),
        },
      },
    );

    return GuichetSaleDtos.departureSearch(
      response.data,
      roundTrip: criteria.roundTrip,
    );
  }

  @override
  Future<({List<SaleSeat> seats, Map<String, String> uuidByCode})> seats(
    GuichetDeparture departure,
  ) async {
    final Response<dynamic> response = await _dio.get<dynamic>(
      ApiConstants.busDepartureSeats(departure.uuid),
      queryParameters: <String, dynamic>{
        'origin_stop_uuid': departure.originStopUuid,
        'destination_stop_uuid': departure.destinationStopUuid,
      },
    );

    return GuichetSaleDtos.seats(response.data);
  }

  @override
  Future<String?> quote(
    GuichetDeparture departure, {
    required int passengers,
    GuichetDeparture? returnDeparture,
  }) async {
    final Response<dynamic> response = await _dio.post<dynamic>(
      ApiConstants.busItineraryQuotes,
      data: <String, dynamic>{
        'passenger_count': passengers,
        'legs': <Map<String, dynamic>>[
          // `direction` n'est envoyé que sur un aller-retour : sur un aller
          // simple, le serveur retombe de lui-même sur `outbound`.
          _legJson(
            departure,
            order: 1,
            direction: returnDeparture == null ? null : 'outbound',
          ),
          if (returnDeparture != null)
            _legJson(returnDeparture, order: 2, direction: 'inbound'),
        ],
      },
    );

    return GuichetSaleDtos.quoteUuid(response.data);
  }

  @override
  Future<GuichetBooking?> hold({
    required String quoteUuid,
    required List<List<String>> seatUuidsByLeg,
    required String idempotencyKey,
    required String payerPhone,
    String? payerName,
  }) async {
    final int passengers = seatUuidsByLeg.first.length;

    final Response<dynamic> response = await _dio.post<dynamic>(
      ApiConstants.busItineraryHolds,
      data: <String, dynamic>{
        'itinerary_quote_uuid': quoteUuid,
        'idempotency_key': idempotencyKey,
        // Le payeur est le voyageur, jamais le convoyeur : sans ce bloc,
        // le serveur prendrait le téléphone du compte connecté, et c'est
        // le convoyeur qui recevrait points et notifications.
        'payer': <String, dynamic>{
          'type': 'personal',
          'phone': payerPhone,
          if (payerName != null) 'name': payerName,
        },
        'passengers': <Map<String, dynamic>>[
          for (int index = 0; index < passengers; index++)
            <String, dynamic>{
              'passenger_index': index,
              // `leg_order` suit l'ordre du devis : l'aller, puis le retour.
              'seat_assignments': <Map<String, dynamic>>[
                for (int leg = 0; leg < seatUuidsByLeg.length; leg++)
                  <String, dynamic>{
                    'leg_order': leg + 1,
                    'seat_uuid': seatUuidsByLeg[leg][index],
                  },
              ],
            },
        ],
      },
    );

    return GuichetSaleDtos.booking(response.data);
  }

  @override
  Future<GuichetBooking?> savePassengers({
    required String reservationUuid,
    required List<Map<String, dynamic>> passengers,
  }) async {
    final Response<dynamic> response = await _dio.post<dynamic>(
      ApiConstants.bookingPassengers(reservationUuid),
      data: <String, dynamic>{'passengers': passengers},
    );

    return GuichetSaleDtos.booking(response.data);
  }

  @override
  Future<List<GuichetPaymentOption>> paymentOptions() async {
    final Response<dynamic> response = await _dio.get<dynamic>(
      ApiConstants.paymentMethods,
    );

    return GuichetSaleDtos.paymentOptions(response.data);
  }

  @override
  Future<GuichetPayment?> initiatePayment({
    required String reservationUuid,
    required GuichetPaymentOption option,
    required String phone,
    required String idempotencyKey,
    String? network,
  }) async {
    final Response<dynamic> response = await _dio.post<dynamic>(
      ApiConstants.paymentInitiate,
      data: <String, dynamic>{
        'reservation_uuid': reservationUuid,
        'method': option.method,
        'provider': option.provider,
        'idempotency_key': idempotencyKey,
        'phone': phone,
        if (network != null) 'mobile_money_network': network,
      },
    );

    return GuichetSaleDtos.payment(response.data);
  }

  @override
  Future<GuichetPayment?> payAtCounter({
    required String reservationUuid,
    required int amount,
    required CounterPayment payment,
    required String idempotencyKey,
  }) async {
    // Mêmes champs que l'encaissement du guichet web
    // (StoreCounterSalePaymentRequest).
    final Response<dynamic> response = await _dio.post<dynamic>(
      ApiConstants.opsCounterSalePayments(reservationUuid),
      data: <String, dynamic>{
        'method': payment.method,
        'amount': amount,
        'idempotency_key': idempotencyKey,
        ...switch (payment) {
          CashCounterPayment(
            :final int receivedAmount,
            :final String payerName,
          ) =>
            <String, dynamic>{
              'cash_received_amount': receivedAmount,
              'payer_name': payerName,
            },
          MobileMoneyCounterPayment(
            :final String accountUuid,
            :final String network,
            :final String payerPhone,
            :final String providerReference,
          ) =>
            <String, dynamic>{
              'agency_payment_account_uuid': accountUuid,
              'mobile_money_network': network,
              'payer_phone': payerPhone,
              'provider_reference': providerReference,
              'verified_manually': true,
            },
        },
      },
    );

    return GuichetSaleDtos.payment(response.data);
  }

  @override
  Future<GuichetPayment?> verifyPayment(String paymentUuid) async {
    final Response<dynamic> response = await _dio.post<dynamic>(
      ApiConstants.paymentVerify(paymentUuid),
    );

    return GuichetSaleDtos.payment(response.data);
  }

  @override
  Future<String?> reservationStatus(String reservationUuid) async {
    final Response<dynamic> response = await _dio.get<dynamic>(
      ApiConstants.bookingShow(reservationUuid),
    );
    final Object? body = response.data;
    final Object? data = body is Map ? (body['data'] ?? body) : null;

    return data is Map ? data['status'] as String? : null;
  }

  @override
  Future<List<GuichetTicket>> tickets(String reservationUuid) async {
    final Response<dynamic> response = await _dio.get<dynamic>(
      ApiConstants.bookingTickets(reservationUuid),
    );

    return GuichetSaleDtos.tickets(response.data);
  }

  static Map<String, dynamic> _legJson(
    GuichetDeparture departure, {
    required int order,
    String? direction,
  }) {
    return <String, dynamic>{
      'leg_order': order,
      'departure_uuid': departure.uuid,
      'origin_stop_uuid': departure.originStopUuid,
      'destination_stop_uuid': departure.destinationStopUuid,
      if (direction != null) 'direction': direction,
    };
  }

  static String _isoDay(DateTime date) {
    final String month = date.month.toString().padLeft(2, '0');
    final String day = date.day.toString().padLeft(2, '0');

    return '${date.year}-$month-$day';
  }
}
