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
import '../../domain/entities/cash_session.dart';
import '../../domain/repositories/caisse_repository.dart';
import '../datasources/caisse_remote_datasource.dart';

/// Caisse sur le contrat proposé — **jamais hors ligne** : un fond ou un
/// comptage rejoué plus tard fausserait les soldes de l'agence.
class CaisseRepositoryImpl implements CaisseRepository {
  CaisseRepositoryImpl(this._remote);

  final CaisseRemoteDataSource _remote;

  /// Une route inconnue (404) veut dire que le serveur n'a pas encore la
  /// caisse mobile : ce n'est pas une panne, l'app garde alors le paiement
  /// Mobile Money existant. Elle bascule seule dès que la route existe.
  @override
  Future<Result<CashOverview>> overview() async {
    try {
      return Result<CashOverview>.success(await _remote.overview());
    } on DioException catch (error) {
      if (error.error is NotFoundApiException) {
        return const Result<CashOverview>.success(CashOverview.unavailable());
      }

      return Result<CashOverview>.failure(
        _failureOf(error, 'Impossible de lire l’état de votre caisse.'),
      );
    }
  }

  @override
  Future<Result<CashSession>> open({
    required List<CashOpeningLine> lines,
    String? registerUuid,
  }) => _guard(
    () => _remote.open(lines: lines, registerUuid: registerUuid),
    fallback: 'Impossible d’ouvrir la caisse.',
  );

  @override
  Future<Result<CashSession>> close({
    required String sessionUuid,
    required List<CashClosingLine> lines,
  }) => _guard(
    () => _remote.close(sessionUuid: sessionUuid, lines: lines),
    fallback: 'Impossible de fermer la caisse.',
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

  Failure _failureOf(DioException error, String fallback) {
    final Object? apiError = error.error;
    final String? message = apiError is ApiException ? apiError.message : null;

    return switch (apiError) {
      UnauthorizedApiException() => AuthenticationFailure(
        message ?? 'Authentification requise.',
      ),
      ForbiddenApiException() => AuthenticationFailure(
        message ?? 'Votre compte ne peut pas tenir de caisse.',
      ),
      NotFoundApiException() => ServerFailure(
        message ??
            'La caisse mobile n’est pas encore disponible sur le serveur.',
      ),
      ValidationApiException() => ValidationFailure(
        message ?? 'Opération refusée par le serveur.',
      ),
      NetworkApiException() => const NetworkFailure(
        'Caisse indisponible hors connexion : le serveur doit enregistrer '
        'chaque montant.',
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
