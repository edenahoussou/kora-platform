import 'dart:typed_data';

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

/// Vente guichet du terminal — **jamais de file hors ligne** : une vente
/// rejouée plus tard pourrait vendre une place déjà vendue.
///
/// Le serveur ne prend qu'un trajet par réservation : un aller-retour est
/// réservé en deux fois, puis encaissé en deux paiements, sous des clés
/// d'idempotence dérivées de celle de la vente.
class GuichetSaleRepositoryImpl implements GuichetSaleRepository {
  GuichetSaleRepositoryImpl(this._remote);

  final GuichetSaleRemoteDataSource _remote;

  /// UUID des sièges par départ, appris au dernier plan de salle : la
  /// réservation désigne les sièges par UUID, l'écran par code.
  final Map<String, Map<String, String>> _seatUuids =
      <String, Map<String, String>>{};

  /// Les réservations de chaque vente, par réservation de l'aller.
  final Map<String, List<GuichetBookingLeg>> _legs =
      <String, List<GuichetBookingLeg>>{};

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

      final GuichetBooking? outbound = await _bookLeg(
        departure,
        travellers: travellers,
        seatUuids: seatUuids,
        idempotencyKey: idempotencyKey,
      );
      if (outbound == null) return null;
      final GuichetBooking? inbound = returnDeparture == null
          ? null
          : await _bookLeg(
              returnDeparture,
              travellers: travellers,
              seatUuids: returnSeatUuids!,
              idempotencyKey: '$idempotencyKey-retour',
            );
      if (returnDeparture != null && inbound == null) return null;

      final List<GuichetBookingLeg> legs = <GuichetBookingLeg>[
        GuichetBookingLeg(
          departureUuid: departure.uuid,
          reservationUuid: outbound.reservationUuid,
          amount: outbound.totalAmount,
        ),
        if (inbound != null)
          GuichetBookingLeg(
            departureUuid: returnDeparture!.uuid,
            reservationUuid: inbound.reservationUuid,
            amount: inbound.totalAmount,
          ),
      ];
      _legs[outbound.reservationUuid] = legs;
      final DateTime? expiresAt =
          <DateTime?>[
            outbound.expiresAt,
            inbound?.expiresAt,
          ].whereType<DateTime>().fold<DateTime?>(
            null,
            (DateTime? soonest, DateTime at) =>
                soonest == null || at.isBefore(soonest) ? at : soonest,
          );

      return GuichetBooking(
        reservationUuid: outbound.reservationUuid,
        reference: outbound.reference,
        totalAmount: legs.fold<int>(
          0,
          (int sum, GuichetBookingLeg leg) => sum + leg.amount,
        ),
        subtotalAmount:
            outbound.subtotalAmount + (inbound?.subtotalAmount ?? 0),
        promotionDiscountAmount:
            outbound.promotionDiscountAmount +
            (inbound?.promotionDiscountAmount ?? 0),
        currency: outbound.currency,
        seatCodes: outbound.seatCodes,
        expiresAt: expiresAt,
        legs: legs,
      );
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

  /// Devis, réservation et voyageurs d'un seul trajet.
  Future<GuichetBooking?> _bookLeg(
    GuichetDeparture departure, {
    required List<GuichetTraveller> travellers,
    required List<String> seatUuids,
    required String idempotencyKey,
  }) async {
    final String? quoteUuid = await _remote.quote(
      departure,
      passengers: travellers.length,
    );
    if (quoteUuid == null) return null;

    final GuichetTraveller payer = travellers.first;
    final GuichetBooking? held = await _remote.hold(
      departure: departure,
      quoteUuid: quoteUuid,
      seatUuids: seatUuids,
      idempotencyKey: idempotencyKey,
      payerPhone: payer.phone,
      payerName: payer.fullName,
    );
    if (held == null) return null;

    final GuichetBooking? named = await _remote.savePassengers(
      departure: departure,
      reservationUuid: held.reservationUuid,
      passengers: <Map<String, dynamic>>[
        for (int i = 0; i < travellers.length; i++)
          GuichetSaleDtos.passengerJson(travellers[i], seatUuid: seatUuids[i]),
      ],
    );

    // Le montant et la tenue sont ceux du hold s'ils manquent ensuite.
    return named == null || named.totalAmount == 0 ? held : named;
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
    () async {
      final List<GuichetBookingLeg>? legs = _legs[reservationUuid];
      if (legs == null || legs.isEmpty) throw const _UnknownSale();

      // En espèces, le client remet une seule somme : chaque réservation
      // en reçoit le montant exact, la dernière garde le reste (la monnaie).
      int remaining = payment is CashCounterPayment
          ? payment.receivedAmount
          : 0;
      GuichetPayment? last;
      for (int i = 0; i < legs.length; i++) {
        final GuichetBookingLeg leg = legs[i];
        final bool isLast = i == legs.length - 1;
        final int? cashReceived = payment is CashCounterPayment
            ? (isLast ? remaining : leg.amount)
            : null;
        remaining -= leg.amount;

        last = await _remote.payAtCounter(
          departureUuid: leg.departureUuid,
          reservationUuid: leg.reservationUuid,
          amount: leg.amount,
          payment: payment,
          idempotencyKey: i == 0 ? idempotencyKey : '$idempotencyKey-$i',
          cashReceived: cashReceived,
        );
        if (last == null || !last.isConfirmed) return last;
      }

      return last;
    },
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
  Future<Result<List<GuichetTicket>>> tickets(String reservationUuid) =>
      _guard(() async {
        final List<String> reservations =
            _legs[reservationUuid]
                ?.map((GuichetBookingLeg leg) => leg.reservationUuid)
                .toList() ??
            <String>[reservationUuid];
        final List<List<GuichetTicket>> byLeg = await Future.wait(
          reservations.map(_remote.tickets),
        );

        // Tant qu'un trajet n'a pas ses billets, la vente n'est pas émise.
        if (byLeg.any((List<GuichetTicket> t) => t.isEmpty)) {
          return const <GuichetTicket>[];
        }

        return <GuichetTicket>[for (final List<GuichetTicket> t in byLeg) ...t];
      }, fallback: 'Impossible de récupérer les billets.');

  @override
  Future<Result<String?>> reservationStatus(String reservationUuid) => _guard(
    () => _remote.reservationStatus(reservationUuid),
    fallback: 'Impossible de relire cette vente.',
  );

  @override
  Future<Result<Uint8List>> ticketPdf(String ticketUuid) async {
    final Result<Uint8List> result = await _guard(
      () => _remote.ticketPdf(ticketUuid),
      fallback: 'Impossible de récupérer le PDF du billet.',
    );

    return result.when(
      onSuccess: (Uint8List bytes) => bytes.isEmpty
          ? const Result<Uint8List>.failure(
              ServerFailure('Le PDF du billet est vide.'),
            )
          : Result<Uint8List>.success(bytes),
      onFailure: Result<Uint8List>.failure,
    );
  }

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
    } on _UnknownSale {
      return Result<T>.failure(
        const ValidationFailure(
          'Cette vente n’est plus en mémoire : recommencez-la.',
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

class _UnknownSale implements Exception {
  const _UnknownSale();
}

class _MissingReturnSeats implements Exception {
  const _MissingReturnSeats();
}
