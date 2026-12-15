import 'package:dio/dio.dart';
import 'package:flutter_networking/flutter_networking.dart'
    show NotFoundApiException, ServerApiException;
import 'package:flutter_test/flutter_test.dart';
import 'package:kora_ops_mobile/core/errors/failures.dart';
import 'package:kora_ops_mobile/core/result/result.dart';
import 'package:kora_ops_mobile/features/caisse/data/datasources/caisse_remote_datasource.dart';
import 'package:kora_ops_mobile/features/caisse/data/repositories/caisse_repository_impl.dart';
import 'package:kora_ops_mobile/features/caisse/domain/entities/cash_session.dart';
import 'package:mocktail/mocktail.dart';

class _MockRemote extends Mock implements CaisseRemoteDataSource {}

DioException _error(Object apiError) => DioException(
  requestOptions: RequestOptions(path: '/api/v1/ops/cash/session'),
  error: apiError,
);

void main() {
  late _MockRemote remote;
  late CaisseRepositoryImpl repository;

  setUp(() {
    remote = _MockRemote();
    repository = CaisseRepositoryImpl(remote);
  });

  test(
    'route inconnue (404) : caisse mobile pas encore sur le serveur',
    () async {
      when(
        () => remote.overview(),
      ).thenThrow(_error(const NotFoundApiException()));

      final Result<CashOverview> result = await repository.overview();

      expect(result.isSuccess, isTrue);
      result.when(
        onSuccess: (CashOverview overview) {
          expect(overview.available, isFalse);
          expect(overview.canOpen, isFalse);
        },
        onFailure: (_) => fail('un 404 n’est pas une panne'),
      );
    },
  );

  test('autre erreur serveur : échec affiché, pas de bascule', () async {
    when(() => remote.overview()).thenThrow(_error(const ServerApiException()));

    final Result<CashOverview> result = await repository.overview();

    result.when(
      onSuccess: (_) => fail('une panne serveur doit remonter'),
      onFailure: (Failure failure) => expect(failure, isA<ServerFailure>()),
    );
  });
}
