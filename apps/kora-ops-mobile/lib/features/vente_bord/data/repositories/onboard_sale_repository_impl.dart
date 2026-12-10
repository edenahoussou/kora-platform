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
import '../../domain/entities/onboard_fare.dart';
import '../../domain/entities/onboard_sale.dart';
import '../../domain/entities/onboard_seat.dart';
import '../../domain/entities/onboard_segment.dart';
import '../../domain/repositories/onboard_sale_repository.dart';
import '../datasources/onboard_sale_remote_datasource.dart';

/// Vente à bord — **jamais de file hors ligne**.
///
/// Les autres opérations terrain (embarquement, incident, carnet de bord)
/// se mettent en attente et se rejouent : elles constatent un fait déjà
/// arrivé. Une vente, non : elle réserve un siège et encaisse de
/// l'argent. Rejouée plus tard, elle pourrait vendre une place déjà
/// vendue, ou compter une recette que personne n'a reçue. Hors
/// connexion, on le dit au convoyeur plutôt que de promettre.
class OnboardSaleRepositoryImpl implements OnboardSaleRepository {
  OnboardSaleRepositoryImpl(this._remote);

  final OnboardSaleRemoteDataSource _remote;

  @override
  Future<Result<OnboardSaleWindow>> saleWindow(String departureUuid) =>
      _guard(
        () => _remote.saleWindow(departureUuid),
        fallback: 'Impossible de lire les arrêts encore desservis.',
      );

  @override
  Future<Result<List<OnboardSeat>>> seats({
    required String departureUuid,
    required String originStopUuid,
    required String destinationStopUuid,
  }) =>
      _guard(
        () => _remote.seats(
          departureUuid: departureUuid,
          originStopUuid: originStopUuid,
          destinationStopUuid: destinationStopUuid,
        ),
        fallback: 'Impossible de lire les places disponibles.',
      );

  @override
  Future<Result<OnboardFare>> quote({
    required String departureUuid,
    required String originStopUuid,
    required String destinationStopUuid,
  }) =>
      _guardNonNull(
        () => _remote.quote(
          departureUuid: departureUuid,
          originStopUuid: originStopUuid,
          destinationStopUuid: destinationStopUuid,
        ),
        onNull: 'Le serveur n’a pas renvoyé de tarif pour ce trajet.',
        fallback: 'Impossible de calculer le tarif.',
      );

  @override
  Future<Result<OnboardHold>> hold({
    required String departureUuid,
    required OnboardFare fare,
    required String originStopUuid,
    required String destinationStopUuid,
    required List<OnboardTraveller> travellers,
    required String idempotencyKey,
  }) =>
      _guardNonNull(
        () => _remote.hold(
          departureUuid: departureUuid,
          quoteUuid: fare.quoteUuid,
          originStopUuid: originStopUuid,
          destinationStopUuid: destinationStopUuid,
          travellers: travellers,
          idempotencyKey: idempotencyKey,
        ),
        onNull: 'Le serveur n’a pas confirmé la retenue de la place.',
        fallback: 'Impossible de retenir cette place.',
      );

  @override
  Future<Result<List<OnboardPaymentOption>>> paymentOptions(
    String departureUuid,
  ) =>
      _guard(
        () => _remote.paymentOptions(departureUuid),
        fallback: 'Impossible de lire les moyens d’encaissement.',
      );

  @override
  Future<Result<OnboardSettlement>> settle({
    required String departureUuid,
    required String reservationUuid,
    required OnboardPaymentOption option,
    required String idempotencyKey,
    int? amountReceived,
    String? payerPhone,
    String? mobileMoneyNetwork,
  }) =>
      _guard(
        () => _remote.settle(
          departureUuid: departureUuid,
          reservationUuid: reservationUuid,
          methodCode: option.code,
          provider: option.provider,
          idempotencyKey: idempotencyKey,
          amountReceived: amountReceived,
          payerPhone: payerPhone,
          mobileMoneyNetwork: mobileMoneyNetwork,
        ),
        fallback: 'Impossible de lancer l’encaissement.',
      );

  @override
  Future<Result<OnboardSettlement>> settlementStatus({
    required String departureUuid,
    required String paymentUuid,
  }) =>
      _guard(
        () => _remote.settlementStatus(
          departureUuid: departureUuid,
          paymentUuid: paymentUuid,
        ),
        fallback: 'Impossible de vérifier l’encaissement.',
      );

  @override
  Future<Result<List<OnboardTicket>>> tickets({
    required String departureUuid,
    required String reservationUuid,
  }) =>
      _guard(
        () => _remote.tickets(
          departureUuid: departureUuid,
          reservationUuid: reservationUuid,
        ),
        fallback: 'Impossible de lire le billet émis.',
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
    }
  }

  Failure _failureOf(DioException error, String fallback) {
    final Object? apiError = error.error;
    final String? message = apiError is ApiException ? apiError.message : null;

    return switch (apiError) {
      UnauthorizedApiException() =>
        AuthenticationFailure(message ?? 'Authentification requise.'),
      // 403 sur ce parcours a un sens précis : ce départ n'est pas le
      // sien. Le dire tel quel évite au convoyeur de chercher une panne
      // là où il y a une règle.
      ForbiddenApiException() => AuthenticationFailure(
          message ?? 'Ce départ ne vous est pas affecté.',
        ),
      NotFoundApiException() =>
        ServerFailure(message ?? 'Ce départ est introuvable.'),
      ValidationApiException() =>
        ValidationFailure(message ?? 'Vente refusée par le serveur.'),
      NetworkApiException() => const NetworkFailure(
          'Vente impossible hors connexion : le serveur doit confirmer la '
          'place et l’encaissement.',
        ),
      TimeoutApiException() =>
        const NetworkFailure('Le serveur met trop de temps à répondre.'),
      ServerApiException() =>
        ServerFailure(message ?? 'Le serveur est momentanément indisponible.'),
      _ => ServerFailure(message ?? fallback),
    };
  }
}
