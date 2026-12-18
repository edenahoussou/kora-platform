import 'dart:typed_data';

import 'package:dio/dio.dart';

import '../../../../core/constants/api_constants.dart';
import '../../domain/entities/guichet_catalog.dart';
import '../../domain/entities/guichet_payment.dart';
import '../../domain/entities/guichet_sale_outcome.dart';
import '../../domain/entities/sale_seat.dart';
import '../models/guichet_sale_dtos.dart';

/// Vente guichet du terminal.
///
/// La recherche, le plan de salle et les billets passent par l'API de
/// l'app passager (`bus/*`, `bookings/*`). Le devis, la réservation, les
/// voyageurs et l'encaissement passent par la vente terminal
/// `ops/departures/{départ}/sale/*` : le serveur y choisit le canal selon
/// le compte (`counter` pour l'agence, caisse ouverte exigée ; `onboard`
/// pour le convoyeur, espèces dues à l'agence). Un trajet par réservation.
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

  /// Devis d'un trajet du départ, pour [passengers] voyageurs.
  Future<String?> quote(GuichetDeparture departure, {required int passengers});

  /// Retient [seatUuids] (le voyageur d'indice `i` sur le i-ième siège).
  Future<GuichetBooking?> hold({
    required GuichetDeparture departure,
    required String quoteUuid,
    required List<String> seatUuids,
    required String idempotencyKey,
    required String payerPhone,
    String? payerName,
  });

  Future<GuichetBooking?> savePassengers({
    required GuichetDeparture departure,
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

  /// Encaisse une réservation du départ [departureUuid]. En espèces,
  /// [cashReceived] est ce que le client a remis pour cette réservation.
  Future<GuichetPayment?> payAtCounter({
    required String departureUuid,
    required String reservationUuid,
    required int amount,
    required CounterPayment payment,
    required String idempotencyKey,
    int? cashReceived,
  });

  Future<List<GuichetTicket>> tickets(String reservationUuid);

  /// `GET bookings/{uuid}` : le statut de la réservation (`data.status`).
  Future<String?> reservationStatus(String reservationUuid);

  /// `GET tickets/{uuid}/pdf` : le PDF du billet.
  Future<Uint8List> ticketPdf(String ticketUuid);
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
  }) async {
    final Response<dynamic> response = await _dio.post<dynamic>(
      ApiConstants.opsSaleQuote(departure.uuid),
      data: <String, dynamic>{
        'origin_stop_uuid': departure.originStopUuid,
        'destination_stop_uuid': departure.destinationStopUuid,
        'passenger_count': passengers,
      },
    );

    return GuichetSaleDtos.quoteUuid(response.data);
  }

  @override
  Future<GuichetBooking?> hold({
    required GuichetDeparture departure,
    required String quoteUuid,
    required List<String> seatUuids,
    required String idempotencyKey,
    required String payerPhone,
    String? payerName,
  }) async {
    final Response<dynamic> response = await _dio.post<dynamic>(
      ApiConstants.opsSaleHold(departure.uuid),
      data: <String, dynamic>{
        'itinerary_quote_uuid': quoteUuid,
        'idempotency_key': idempotencyKey,
        // Le payeur est le voyageur, jamais l'agent : sans ce bloc, le
        // billet atterrirait dans les « Mes billets » du vendeur.
        'payer': <String, dynamic>{
          'type': 'personal',
          'phone': payerPhone,
          if (payerName != null) 'name': payerName,
        },
        'passengers': <Map<String, dynamic>>[
          for (int index = 0; index < seatUuids.length; index++)
            <String, dynamic>{
              'passenger_index': index,
              'seat_uuid': seatUuids[index],
            },
        ],
      },
    );

    return GuichetSaleDtos.booking(response.data);
  }

  @override
  Future<GuichetBooking?> savePassengers({
    required GuichetDeparture departure,
    required String reservationUuid,
    required List<Map<String, dynamic>> passengers,
  }) async {
    final Response<dynamic> response = await _dio.post<dynamic>(
      ApiConstants.opsSalePassengers(departure.uuid, reservationUuid),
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
    required String departureUuid,
    required String reservationUuid,
    required int amount,
    required CounterPayment payment,
    required String idempotencyKey,
    int? cashReceived,
  }) async {
    // Champs de `OnboardSalePaymentRequest` : le compte de l'agence n'est
    // exigé (et la vérification manuelle attestée) que pour l'agence.
    final Response<dynamic> response = await _dio.post<dynamic>(
      ApiConstants.opsSalePayment(departureUuid),
      data: <String, dynamic>{
        'reservation_uuid': reservationUuid,
        'method': payment.method,
        'amount': amount,
        'idempotency_key': idempotencyKey,
        ...switch (payment) {
          CashCounterPayment(
            :final int receivedAmount,
            :final String payerName,
          ) =>
            <String, dynamic>{
              'cash_received_amount': cashReceived ?? receivedAmount,
              'payer_name': payerName,
            },
          MobileMoneyCounterPayment(
            :final String accountUuid,
            :final String network,
            :final String payerPhone,
            :final String providerReference,
          ) =>
            <String, dynamic>{
              if (!CounterPayment.isNetworkOnly(accountUuid)) ...{
                'agency_payment_account_uuid': accountUuid,
                'verified_manually': true,
              },
              'mobile_money_network': network,
              'payer_phone': payerPhone,
              'provider_reference': providerReference,
            },
        },
      },
    );

    return GuichetSaleDtos.salePayment(response.data);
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

  @override
  Future<Uint8List> ticketPdf(String ticketUuid) async {
    final Response<List<int>> response = await _dio.get<List<int>>(
      ApiConstants.ticketPdf(ticketUuid),
      options: Options(responseType: ResponseType.bytes),
    );

    return Uint8List.fromList(response.data ?? const <int>[]);
  }

  static String _isoDay(DateTime date) {
    final String month = date.month.toString().padLeft(2, '0');
    final String day = date.day.toString().padLeft(2, '0');

    return '${date.year}-$month-$day';
  }
}
