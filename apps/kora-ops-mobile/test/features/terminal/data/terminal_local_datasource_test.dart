import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:kora_ops_mobile/core/constants/storage_keys.dart';
import 'package:kora_ops_mobile/core/database/app_database.dart';
import 'package:kora_ops_mobile/features/terminal/data/datasources/terminal_local_datasource.dart';
import 'package:mocktail/mocktail.dart';

class _MockStorage extends Mock implements FlutterSecureStorage {}

class _MockDatabase extends Mock implements AppDatabase {}

/// Régression du gel au démarrage (terminal local illisible) : après une
/// réinstallation, la clé de `flutter_secure_storage` est régénérée mais
/// l'ancien contenu chiffré ne se déchiffre plus (`BAD_DECRYPT`). La
/// lecture ne doit plus lever — sinon `TerminalCubit.bootstrap` casse le
/// `Future.wait` du splash et l'app reste bloquée sur l'écran de lancement.
void main() {
  late _MockStorage storage;
  late TerminalLocalDataSourceImpl dataSource;

  setUp(() {
    storage = _MockStorage();
    dataSource = TerminalLocalDataSourceImpl(storage, _MockDatabase());
    when(() => storage.delete(key: any(named: 'key'))).thenAnswer((_) async {});
  });

  test(
    'readSnapshot : un blob illisible devient « rien en cache » et la clé est purgée',
    () async {
      when(
        () => storage.read(key: StorageKeys.terminalSnapshot),
      ).thenThrow(Exception('BAD_DECRYPT'));

      final result = await dataSource.readSnapshot();

      expect(result, isNull);
      verify(() => storage.delete(key: StorageKeys.terminalSnapshot)).called(1);
    },
  );

  test(
    'readSnapshot : un contenu présent mais corrompu est purgé, pas levé',
    () async {
      when(
        () => storage.read(key: StorageKeys.terminalSnapshot),
      ).thenAnswer((_) async => 'ceci-n-est-pas-du-json');

      final result = await dataSource.readSnapshot();

      expect(result, isNull);
      verify(() => storage.delete(key: StorageKeys.terminalSnapshot)).called(1);
    },
  );

  test(
    'readSerialNumber : une lecture qui échoue renvoie null et purge la clé',
    () async {
      when(
        () => storage.read(key: StorageKeys.terminalSerialNumber),
      ).thenThrow(Exception('BAD_DECRYPT'));

      expect(await dataSource.readSerialNumber(), isNull);
      verify(
        () => storage.delete(key: StorageKeys.terminalSerialNumber),
      ).called(1);
    },
  );

  test(
    'readSnapshot : une clé absente renvoie null sans rien purger',
    () async {
      when(
        () => storage.read(key: StorageKeys.terminalSnapshot),
      ).thenAnswer((_) async => null);

      expect(await dataSource.readSnapshot(), isNull);
      verifyNever(() => storage.delete(key: any(named: 'key')));
    },
  );
}
