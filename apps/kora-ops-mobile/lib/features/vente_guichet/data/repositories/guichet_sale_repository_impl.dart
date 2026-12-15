import 'package:dio/dio.dart';
import 'package:flutter_networking/flutter_networking.dart'
    show
        ApiException,
        ForbiddenApiException,
        NetworkApiException,
        NotFoundApiException,
        ServerApiException,
        TimeoutApiException,
        UnauthorizedApiException,
        ValidationApiException;

import '../../../../core/errors/failures.dart';
import '../../../../core/result/result.dart';
import '../../domain/entities/guichet_catalog.dart';
import '../../domain/entities/guichet_payment.dart';
import '../../domain/entities/guichet_sale_outcome.dart';
import '../../domain/entities/guichet_traveller.dart';
import '../../domain/entities/sale_seat.dart';
import '../../domain/repositories/guichet_sale_repository.dart';
import '../datasources/guichet_sale_remote_datasource.dart';
import '../models/guichet_sale_dtos.dart';

/// Vente guichet sur l'API de l'app passager — **jamais de file hors
/// ligne** : une vente rejouée plus tard pourrait
/// vendre une place déjà vendue.
class GuichetSaleRepositoryImpl implements GuichetSaleRepository {
  GuichetSaleRepositoryImpl(this._remote);

  final GuichetSaleRemoteDataSource _remote;

  /// UUID des sièges par départ, appris au dernier plan de salle : la
  /// réservation désigne les sièges par UUID, l'écran par code.
  final Map<String, Map<String, String>> _seatUuids =
      <String, Map<String, String>>{};

  @override
  Future<Result<List<GuichetCity>>> cities() => _guard(
    _remote.cities,
    fallback: 'Impossible de lire les villes desservies.',
  );

  @override
  Future<Result<GuichetDepartureSearch>> searchDepartures(
    GuichetSearchCriteria criteria, {
    int passengers = 1,
  }) => _guard(
    () => _remote.searchDepartures(criteria, passengers: passengers),
    fallback: 'Impossible de chercher les départs.',
  );

  @override
  Future<Result<List<SaleSeat>>> seats(GuichetDeparture departure) => _guard(
    () async => (await _loadSeats(departure)).seats,
    fallback: 'Impossible de lire les places disponibles.',
  );

  Future<({List<SaleSeat> seats, Map<String, String> uuidByCode})> _loadSeats(
    GuichetDeparture departure,
  ) async {
    final ({List<SaleSeat> seats, Map<String, String> uuidByCode}) plan =
        await _remote.seats(departure);
    _seatUuids[departure.uuid] = plan.uuidByCode;

    return plan;
  }

  @override
  Future<Result<GuichetBooking>> book({
    required GuichetDeparture departure,
    required List<GuichetTraveller> travellers,
    required String idempotencyKey,
    GuichetDeparture? returnDeparture,
    List<String> returnSeatCodes = const <String>[],
  }) => _guardNonNull(
    () async {
      if (travellers.isEmpty) return null;
      if (returnDeparture != null &&
          returnSeatCodes.length != travellers.length) {
        throw const _MissingReturnSeats();
      }

      final List<String> seatUuids = await _seatUuidsFor(departure, <String>[
        for (final GuichetTraveller t in travellers) t.seatCode,
      ]);
      final List<String>? returnSeatUuids = returnDeparture == null
          ? null
          : await _seatUuidsFor(returnDeparture, returnSeatCodes);

      final String? quoteUuid = await _remote.quote(
        departure,
        passengers: travellers.length,
        returnDeparture: returnDeparture,
      );
      if (quoteUuid == null) return null;

      final GuichetTraveller payer = travellers.first;
      final GuichetBooking? held = await _remote.hold(
        quoteUuid: quoteUuid,
        seatUuidsByLeg: <List<String>>[seatUuids, ?returnSeatUuids],
        idempotencyKey: idempotencyKey,
        payerPhone: payer.phone,
        payerName: payer.fullName,
      );
      if (held == null) return null;

      // L'identité se rattache au siège de l'aller, comme dans l'app
      // passager ; le serveur retrouve le retour par le voyageur.
      return await _remote.savePassengers(
            reservationUuid: held.reservationUuid,
            passengers: <Map<String, dynamic>>[
              for (int i = 0; i < travellers.length; i++)
                GuichetSaleDtos.passengerJson(
                  travellers[i],
                  seatUuid: seatUuids[i],
                ),
            ],
          ) ??
          held;
    },
    onNull: 'Le serveur n’a pas confirmé la réservation.',
    fallback: 'Impossible de réserver ces places.',
  );

  /// Les UUID des sièges [codes] du départ, relus si le plan connu ne les
  /// contient pas tous.
  Future<List<String>> _seatUuidsFor(
    GuichetDeparture departure,
    List<String> codes,
  ) async {
    Map<String, String> uuids =
        _seatUuids[departure.uuid] ?? const <String, String>{};
    if (codes.any((String code) => !uuids.containsKey(code))) {
      uuids = (await _loadSeats(departure)).uuidByCode;
    }

    return <String>[
      for (final String code in codes)
        uuids[code] ?? (throw _UnknownSeat(code)),
    ];
  }

  @override
  Future<Result<List<GuichetPaymentOption>>> paymentOptions() => _guard(
    _remote.paymentOptions,
    fallback: 'Impossible de lire les moyens de paiement.',
  );

  @override
  Future<Result<GuichetPayment>> pay({
    required String reservationUuid,
    required GuichetPaymentOption option,
    required String phone,
    required String idempotencyKey,
    String? network,
  }) => _guardNonNull(
    () => _remote.initiatePayment(
      reservationUuid: reservationUuid,
      option: option,
      phone: phone,
      idempotencyKey: idempotencyKey,
      network: network,
    ),
    onNull: 'Le serveur n’a pas ouvert le paiement.',
    fallback: 'Impossible de lancer le paiement.',
  );

  @override
  Future<Result<GuichetPayment>> payAtCounter({
    required String reservationUuid,
    required int amount,
    required CounterPayment payment,
    required String idempotencyKey,
  }) => _guardNonNull(
    () => _remote.payAtCounter(
      reservationUuid: reservationUuid,
      amount: amount,
      payment: payment,
      idempotencyKey: idempotencyKey,
    ),
    onNull: 'Le serveur n’a pas enregistré l’encaissement.',
    fallback: 'Impossible d’enregistrer l’encaissement.',
  );

  @override
  Future<Result<GuichetPayment>> verifyPayment(String paymentUuid) =>
      _guardNonNull(
        () => _remote.verifyPayment(paymentUuid),
        onNull: 'Le serveur n’a pas renvoyé l’état du paiement.',
        fallback: 'Impossible de vérifier le paiement.',
      );

  @override
  Future<Result<List<GuichetTicket>>> tickets(String reservationUuid) => _guard(
    () => _remote.tickets(reservationUuid),
    fallback: 'Impossible de récupérer les billets.',
  );

  @override
  Future<Result<String?>> reservationStatus(String reservationUuid) => _guard(
    () => _remote.reservationStatus(reservationUuid),
    fallback: 'Impossible de relire cette vente.',
  );

  Future<Result<T>> _guard<T>(
    Future<T> Function() call, {
    required String fallback,
  }) async {
    try {
      return Result<T>.success(await call());
    } on DioException catch (error) {
      return Result<T>.failure(_failureOf(error, fallback));
    }
  }

  Future<Result<T>> _guardNonNull<T extends Object>(
    Future<T?> Function() call, {
    required String onNull,
    required String fallback,
  }) async {
    try {
      final T? value = await call();
      if (value == null) return Result<T>.failure(ServerFailure(onNull));

      return Result<T>.success(value);
    } on DioException catch (error) {
      return Result<T>.failure(_failureOf(error, fallback));
    } on _MissingReturnSeats {
      return Result<T>.failure(
        const ValidationFailure(
          'Choisissez une place au retour pour chaque voyageur.',
        ),
      );
    } on _UnknownSeat catch (error) {
      return Result<T>.failure(
        ValidationFailure(
          'La place ${error.code} n’existe plus dans ce bus. '
          'Choisissez-en une autre.',
        ),
      );
    }
  }

  Failure _failureOf(DioException error, String fallback) {
    final Object? apiError = error.error;
    final String? message = apiError is ApiException ? apiError.message : null;

    return switch (apiError) {
      UnauthorizedApiException() => AuthenticationFailure(
        message ?? 'Authentification requise.',
      ),
      ForbiddenApiException() => AuthenticationFailure(
        message ?? 'Votre compte ne peut pas faire cette vente.',
      ),
      NotFoundApiException() => ServerFailure(
        message ?? 'Ce départ ou cette réservation est introuvable.',
      ),
      ValidationApiException() => ValidationFailure(
        message ?? 'Opération refusée par le serveur.',
      ),
      NetworkApiException() => const NetworkFailure(
        'Vente impossible hors connexion : le serveur doit confirmer la '
        'place et le paiement.',
      ),
      TimeoutApiException() => const NetworkFailure(
        'Le serveur met trop de temps à répondre.',
      ),
      ServerApiException() => ServerFailure(
        message ?? 'Le serveur est momentanément indisponible.',
      ),
      _ => ServerFailure(message ?? fallback),
    };
  }
}

class _UnknownSeat implements Exception {
  const _UnknownSeat(this.code);

  final String code;
}

class _MissingReturnSeats implements Exception {
  const _MissingReturnSeats();
}
