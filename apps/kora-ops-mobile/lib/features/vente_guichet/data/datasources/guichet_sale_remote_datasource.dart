import 'package:dio/dio.dart';

import '../../../../core/constants/api_constants.dart';
import '../../../vente_bord/domain/entities/onboard_seat.dart';
import '../../domain/entities/guichet_catalog.dart';
import '../../domain/entities/guichet_payment.dart';
import '../../domain/entities/guichet_sale_outcome.dart';
import '../models/guichet_sale_dtos.dart';

/// Vente guichet — appels à l'**API de l'app passager** (`bus/*`,
/// `bookings/*`, `payments/*`), avec le jeton du convoyeur.
///
/// Mêmes contrats que l'app passager : on n'y ajoute rien que le serveur
/// ne sache déjà lire.
abstract class GuichetSaleRemoteDataSource {
  Future<List<GuichetCity>> cities();

  Future<List<GuichetDeparture>> searchDepartures(
    GuichetSearchCriteria criteria, {
    required int passengers,
  });

  Future<({List<OnboardSeat> seats, Map<String, String> uuidByCode})> seats(
    GuichetDeparture departure,
  );

  Future<String?> quote(GuichetDeparture departure, {required int passengers});

  Future<GuichetBooking?> hold({
    required String quoteUuid,
    required List<String> seatUuids,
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

  Future<List<GuichetTicket>> tickets(String reservationUuid);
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
  Future<List<GuichetDeparture>> searchDepartures(
    GuichetSearchCriteria criteria, {
    required int passengers,
  }) async {
    final GuichetCity? origin = criteria.origin;
    final GuichetCity? destination = criteria.destination;
    final DateTime? date = criteria.date;
    if (origin == null || destination == null || date == null) {
      return const <GuichetDeparture>[];
    }

    final Response<dynamic> response = await _dio.get<dynamic>(
      ApiConstants.busItineraries,
      queryParameters: <String, dynamic>{
        // Le nom tel que `bus/cities` l'a donné : le serveur explore
        // lui-même les arrêts de la ville.
        'from_city': origin.name,
        'to_city': destination.name,
        'date': _isoDay(date),
        'passenger_count': passengers,
      },
    );

    return GuichetSaleDtos.departures(response.data);
  }

  @override
  Future<({List<OnboardSeat> seats, Map<String, String> uuidByCode})> seats(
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
  }) async {
    final Response<dynamic> response = await _dio.post<dynamic>(
      ApiConstants.busItineraryQuotes,
      data: <String, dynamic>{
        'passenger_count': passengers,
        'legs': <Map<String, dynamic>>[
          <String, dynamic>{
            'leg_order': 1,
            'departure_uuid': departure.uuid,
            'origin_stop_uuid': departure.originStopUuid,
            'destination_stop_uuid': departure.destinationStopUuid,
          },
        ],
      },
    );

    return GuichetSaleDtos.quoteUuid(response.data);
  }

  @override
  Future<GuichetBooking?> hold({
    required String quoteUuid,
    required List<String> seatUuids,
    required String idempotencyKey,
    required String payerPhone,
    String? payerName,
  }) async {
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
          for (int index = 0; index < seatUuids.length; index++)
            <String, dynamic>{
              'passenger_index': index,
              'seat_assignments': <Map<String, dynamic>>[
                <String, dynamic>{
                  'leg_order': 1,
                  'seat_uuid': seatUuids[index],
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
  Future<GuichetPayment?> verifyPayment(String paymentUuid) async {
    final Response<dynamic> response = await _dio.post<dynamic>(
      ApiConstants.paymentVerify(paymentUuid),
    );

    return GuichetSaleDtos.payment(response.data);
  }

  @override
  Future<List<GuichetTicket>> tickets(String reservationUuid) async {
    final Response<dynamic> response = await _dio.get<dynamic>(
      ApiConstants.bookingTickets(reservationUuid),
    );

    return GuichetSaleDtos.tickets(response.data);
  }

  static String _isoDay(DateTime date) {
    final String month = date.month.toString().padLeft(2, '0');
    final String day = date.day.toString().padLeft(2, '0');

    return '${date.year}-$month-$day';
  }
}
