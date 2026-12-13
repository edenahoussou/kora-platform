import 'package:dio/dio.dart';

import '../../../../core/constants/api_constants.dart';
import '../../domain/entities/onboard_fare.dart';
import '../../domain/entities/onboard_sale.dart';
import '../../domain/entities/onboard_seat.dart';
import '../../domain/entities/onboard_segment.dart';
import '../models/onboard_sale_dtos.dart';

/// Appels réseau de la vente à bord.
///
/// Toutes les routes vivent sous `ops/departures/{uuid}/onboard-sale` :
/// c'est le serveur qui porte les garde-fous, et le terminal n'a aucun
/// moyen de les contourner en visant une autre URL.
abstract class OnboardSaleRemoteDataSource {
  Future<OnboardSaleWindow> saleWindow(String departureUuid);

  Future<List<OnboardSeat>> seats({
    required String departureUuid,
    required String originStopUuid,
    required String destinationStopUuid,
  });

  Future<OnboardFare?> quote({
    required String departureUuid,
    required String originStopUuid,
    required String destinationStopUuid,
    int passengers = 1,
  });

  Future<OnboardHold?> hold({
    required String departureUuid,
    required String quoteUuid,
    required String originStopUuid,
    required String destinationStopUuid,
    required List<OnboardTraveller> travellers,
    required String idempotencyKey,
  });

  Future<List<OnboardPaymentOption>> paymentOptions(String departureUuid);

  Future<OnboardSettlement> settle({
    required String departureUuid,
    required String reservationUuid,
    required String methodCode,
    required String idempotencyKey,
    int? amountReceived,
    String? payerPhone,
    String? mobileMoneyNetwork,
    String? provider,
    String? providerReference,
  });

  Future<OnboardSettlement> settlementStatus({
    required String departureUuid,
    required String paymentUuid,
  });

  Future<List<OnboardTicket>> tickets({
    required String departureUuid,
    required String reservationUuid,
  });
}

class OnboardSaleRemoteDataSourceImpl implements OnboardSaleRemoteDataSource {
  OnboardSaleRemoteDataSourceImpl(this._dio);

  final Dio _dio;

  @override
  Future<OnboardSaleWindow> saleWindow(String departureUuid) async {
    final Response<dynamic> response = await _dio.get<dynamic>(
      ApiConstants.opsOnboardSaleSegments(departureUuid),
    );

    return OnboardSaleDtos.saleWindow(response.data);
  }

  @override
  Future<List<OnboardSeat>> seats({
    required String departureUuid,
    required String originStopUuid,
    required String destinationStopUuid,
  }) async {
    final Response<dynamic> response = await _dio.get<dynamic>(
      ApiConstants.opsOnboardSaleSeats(departureUuid),
      queryParameters: <String, dynamic>{
        'origin_stop_uuid': originStopUuid,
        'destination_stop_uuid': destinationStopUuid,
      },
    );

    return OnboardSaleDtos.seats(response.data);
  }

  @override
  Future<OnboardFare?> quote({
    required String departureUuid,
    required String originStopUuid,
    required String destinationStopUuid,
    int passengers = 1,
  }) async {
    final Response<dynamic> response = await _dio.post<dynamic>(
      ApiConstants.opsOnboardSaleQuotes(departureUuid),
      data: <String, dynamic>{
        'origin_stop_uuid': originStopUuid,
        'destination_stop_uuid': destinationStopUuid,
        'passengers': passengers,
      },
    );

    return OnboardSaleDtos.fare(response.data);
  }

  @override
  Future<OnboardHold?> hold({
    required String departureUuid,
    required String quoteUuid,
    required String originStopUuid,
    required String destinationStopUuid,
    required List<OnboardTraveller> travellers,
    required String idempotencyKey,
  }) async {
    final Response<dynamic> response = await _dio.post<dynamic>(
      ApiConstants.opsOnboardSaleHolds(departureUuid),
      data: <String, dynamic>{
        'quote_uuid': quoteUuid,
        'origin_stop_uuid': originStopUuid,
        'destination_stop_uuid': destinationStopUuid,
        'idempotency_key': idempotencyKey,
        // Un billet par voyageur, chacun rattaché à son siège.
        'passengers': <Map<String, dynamic>>[
          for (final OnboardTraveller traveller in travellers)
            OnboardSaleDtos.passengerJson(traveller),
        ],
      },
    );

    return OnboardSaleDtos.hold(response.data);
  }

  @override
  Future<List<OnboardPaymentOption>> paymentOptions(
    String departureUuid,
  ) async {
    final Response<dynamic> response = await _dio.get<dynamic>(
      ApiConstants.opsOnboardSalePaymentMethods(departureUuid),
    );

    return OnboardSaleDtos.paymentOptions(response.data);
  }

  @override
  Future<OnboardSettlement> settle({
    required String departureUuid,
    required String reservationUuid,
    required String methodCode,
    required String idempotencyKey,
    int? amountReceived,
    String? payerPhone,
    String? mobileMoneyNetwork,
    String? provider,
    String? providerReference,
  }) async {
    final Response<dynamic> response = await _dio.post<dynamic>(
      ApiConstants.opsOnboardSaleSettle(departureUuid),
      data: <String, dynamic>{
        'reservation_uuid': reservationUuid,
        'method': methodCode,
        'idempotency_key': idempotencyKey,
        if (provider != null) 'provider': provider,
        if (amountReceived != null) 'amount_received': amountReceived,
        if (payerPhone != null) 'payer_phone': payerPhone,
        if (mobileMoneyNetwork != null)
          'mobile_money_network': mobileMoneyNetwork,
        if (providerReference != null) 'provider_reference': providerReference,
      },
    );

    return OnboardSaleDtos.settlement(response.data);
  }

  @override
  Future<OnboardSettlement> settlementStatus({
    required String departureUuid,
    required String paymentUuid,
  }) async {
    final Response<dynamic> response = await _dio.get<dynamic>(
      ApiConstants.opsOnboardSaleSettlement(departureUuid, paymentUuid),
    );

    return OnboardSaleDtos.settlement(response.data);
  }

  @override
  Future<List<OnboardTicket>> tickets({
    required String departureUuid,
    required String reservationUuid,
  }) async {
    final Response<dynamic> response = await _dio.get<dynamic>(
      ApiConstants.opsOnboardSaleTickets(departureUuid, reservationUuid),
    );

    return OnboardSaleDtos.tickets(response.data);
  }
}
