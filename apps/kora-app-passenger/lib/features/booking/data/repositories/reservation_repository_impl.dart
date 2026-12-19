import 'package:dartz/dartz.dart';
import 'package:dio/dio.dart';

import '../../../../core/error/api_failure_mapper.dart';
import '../../../../core/error/failures.dart';
import '../../../../core/network/api_json.dart';
import '../../domain/entities/company_account.dart';
import '../../domain/entities/group_payer.dart';
import '../../domain/entities/group_quote.dart';
import '../../domain/entities/group_ticket.dart';
import '../../domain/entities/journey.dart';
import '../../domain/entities/passenger.dart';
import '../../domain/entities/reservation_pricing.dart';
import '../../domain/entities/seat_hold.dart';
import '../../domain/repositories/reservation_repository.dart';
import '../datasources/booking_cache_local_data_source.dart';
import '../datasources/reservation_remote_data_source.dart';

class ReservationRepositoryImpl
    with ApiFailureMapper
    implements ReservationRepository {
  const ReservationRepositoryImpl(this._dataSource, this._tickets);

  final ReservationRemoteDataSource _dataSource;

  /// Les billets déjà émis, gardés sur le téléphone : à l'embarquement, le
  /// réseau manque souvent (APP-PAY-006).
  final BookingCacheLocalDataSource _tickets;

  @override
  Future<Either<Failure, List<GroupTicket>>> bookingTickets(
    String reservationId,
  ) async {
    final result = await attempt(
      () => _dataSource.bookingTickets(reservationId),
    );

    if (result.isRight()) {
      final tickets = result.getOrElse(() => const []);
      await _tickets.rememberGroupTickets(reservationId, tickets);
      return Right(tickets);
    }

    // Le serveur ne répond pas : la copie vaut mieux qu'un écran vide
    // devant le convoyeur. Sans copie, l'échec reste un échec.
    final kept = _tickets.groupTickets(reservationId);
    return kept.isEmpty ? result : Right(kept);
  }

  @override
  Future<Either<Failure, List<CompanyAccount>>> companyAccounts() =>
      attempt(_dataSource.companyAccounts);

  @override
  Future<Either<Failure, Unit>> cancelBooking(String reservationId) async {
    final result = await attempt(
      () => _dataSource.cancelBooking(reservationId),
    );

    return result.map((_) => unit);
  }

  @override
  Future<Either<Failure, ReservationPricing>> updatePromoCode({
    required String reservationId,
    String? promoCode,
  }) async {
    ServerFailure? broken;

    final result = await attempt(() async {
      try {
        return await _dataSource.updatePromoCode(
          reservationId: reservationId,
          promoCode: promoCode,
        );
      } on DioException catch (error) {
        // Une panne du recalcul rend « Server Error », le message
        // générique de Laravel : illisible pour le voyageur, et qui ne dit
        // pas que sa réservation, elle, tient toujours.
        broken = _promoUnavailable(error);
        rethrow;
      }
    });

    final captured = broken;
    return captured == null ? result : Left(captured);
  }

  @override
  Future<Either<Failure, SeatHold>> holdGroup({
    required GroupQuote quote,
    required Journey journey,
    required GroupPayer payer,
    required String idempotencyKey,
  }) async {
    Failure? captured;

    final result = await attempt(() async {
      try {
        return await _dataSource.holdGroup(
          quote: quote,
          journey: journey,
          payer: payer,
          idempotencyKey: idempotencyKey,
        );
      } on DioException catch (error) {
        // Le 409 est relevé ici, avant que le mapper commun ne le réduise
        // à son statut : lui perdrait le siège que le serveur nomme, et
        // c'est pourtant la seule information qui permette à l'écran de
        // repeindre ce siège en occupé plutôt que de tout recommencer.
        //
        // Le 422 « numéro manquant » l'est aussi : réduit à un
        // [ValidationFailure] générique, il ne mènerait pas le voyageur au
        // profil pour compléter son numéro.
        captured = _seatConflict(error) ?? _payerPhoneRequired(error);
        rethrow;
      }
    });

    final failure = captured;
    return failure == null ? result : Left(failure);
  }

  @override
  Future<Either<Failure, GroupQuote>> groupQuote({
    required Journey journey,
    required int passengers,
    String? promoCode,
  }) async {
    PayerPhoneRequiredFailure? missingPhone;

    final result = await attempt(() async {
      try {
        return await _dataSource.groupQuote(
          journey: journey,
          passengers: passengers,
          promoCode: promoCode,
        );
      } on DioException catch (error) {
        // Le devis exige déjà un numéro de payeur : relevé ici, le 422
        // mène au profil plutôt que de s'afficher en message générique.
        missingPhone = _payerPhoneRequired(error);
        rethrow;
      }
    });

    final failure = missingPhone;
    return failure == null ? result : Left(failure);
  }

  @override
  Future<Either<Failure, SeatHold>> savePassengers({
    required String reservationId,
    required List<Passenger> passengers,
  }) => attempt(
    () => _dataSource.savePassengers(
      reservationId: reservationId,
      passengers: passengers,
    ),
  );

  @override
  Future<Either<Failure, void>> release(String reservationId) =>
      attempt(() => _dataSource.release(reservationId));
}

/// Lit un 409 « siège plus disponible », ou rend `null` si c'en est un
/// autre.
/// Le serveur n'a pas su recalculer la réservation : le code n'est pas en
/// cause, et la réservation reste payable au tarif affiché.
ServerFailure? _promoUnavailable(DioException error) {
  final status = error.response?.statusCode ?? 0;
  if (status < 500) return null;

  // La ligne suivante de l'écran dit déjà qu'on peut continuer au tarif
  // normal : la répéter ici ferait deux fois la même phrase.
  return const ServerFailure(
    'Le code n’a pas pu être appliqué à cette réservation.',
  );
}

/// Lit le 422 « numéro de téléphone manquant », ou rend `null` si c'en est
/// un autre.
///
/// Le serveur estampille ce cas d'un code stable — `payer_phone_required`,
/// posé par le gestionnaire global pour toute validation qui échoue sur
/// `payer.phone` — qu'on reconnaît ici plutôt que de se fier au texte du
/// message, susceptible de changer. La clé de validation `payer.phone`
/// sert de filet pour un serveur plus ancien qui n'aurait pas encore le
/// code.
PayerPhoneRequiredFailure? _payerPhoneRequired(DioException error) {
  if (error.response?.statusCode != 422) return null;

  final body = ApiJson.map(error.response?.data);
  final code = ApiJson.stringOrNull(ApiJson.map(body['error'])['code']);
  final hasPhoneError = ApiJson.map(body['errors']).containsKey('payer.phone');
  if (code != 'payer_phone_required' && !hasPhoneError) return null;

  // Le message du serveur s'il est là — il porte déjà la bonne phrase —,
  // le défaut de la classe sinon.
  final message = ApiJson.stringOrNull(body['message']);
  return message == null
      ? const PayerPhoneRequiredFailure()
      : PayerPhoneRequiredFailure(message);
}

SeatUnavailableFailure? _seatConflict(DioException error) {
  if (error.response?.statusCode != 409) return null;

  final body = ApiJson.map(error.response?.data);
  final label = ApiJson.stringOrNull(body['seat_code']);

  return SeatUnavailableFailure(
    ApiJson.string(
      body['message'],
      label == null
          ? 'Ce siège vient d’être pris.'
          : 'Le siège $label vient d’être pris.',
    ),
    seatId: ApiJson.stringOrNull(body['conflicting_seat_uuid']),
    seatLabel: label,
  );
}
