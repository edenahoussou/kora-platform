import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:kora_ops_mobile/core/constants/storage_keys.dart';
import 'package:kora_ops_mobile/features/auth/data/datasources/auth_local_datasource.dart';
import 'package:mocktail/mocktail.dart';

class _MockStorage extends Mock implements FlutterSecureStorage {}

/// Régression du gel au démarrage (session locale illisible) : même cause
/// que pour le terminal (`BAD_DECRYPT` après réinstallation). La lecture
/// doit dégrader vers « non connecté » plutôt que de lever — une exception
/// ici figeait le `Future.wait` du splash.
void main() {
  late _MockStorage storage;
  late AuthLocalDataSourceImpl dataSource;

  setUp(() {
    storage = _MockStorage();
    dataSource = AuthLocalDataSourceImpl(storage);
    when(
      () => storage.delete(key: any(named: 'key')),
    ).thenAnswer((_) async {});
  });

  test(
    'readSession : un blob illisible devient « non connecté » et la clé est purgée',
    () async {
      when(
        () => storage.read(key: StorageKeys.session),
      ).thenThrow(Exception('BAD_DECRYPT'));

      expect(await dataSource.readSession(), isNull);
      verify(() => storage.delete(key: StorageKeys.session)).called(1);
    },
  );

  test('readSession : un contenu corrompu est purgé, pas levé', () async {
    when(
      () => storage.read(key: StorageKeys.session),
    ).thenAnswer((_) async => 'pas-du-json');

    expect(await dataSource.readSession(), isNull);
    verify(() => storage.delete(key: StorageKeys.session)).called(1);
  });

  test(
    'readLastIdentifier : une lecture qui échoue renvoie null sans lever',
    () async {
      when(
        () => storage.read(key: any(named: 'key')),
      ).thenThrow(Exception('BAD_DECRYPT'));

      expect(await dataSource.readLastIdentifier(), isNull);
    },
  );
}
