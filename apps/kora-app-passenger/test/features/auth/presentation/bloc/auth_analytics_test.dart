// L'identité analytique doit suivre le cycle de session (MEZ-184) : reliée au
// compte à l'ouverture d'une session, oubliée à la déconnexion et à
// l'expiration — et jamais reliée quand personne n'est connecté. On ne
// vérifie que l'identifiant **opaque** (`uuid`), jamais un e-mail ou un
// téléphone.
//
// Le service analytique est ici un espion inerte : aucun SDK, aucun réseau.
// C'est tout l'intérêt de passer par l'interface `AnalyticsService`.

import 'package:dartz/dartz.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:kora_app_passenger/core/analytics/analytics_service.dart';
import 'package:kora_app_passenger/features/auth/domain/entities/auth_session.dart';
import 'package:kora_app_passenger/features/auth/domain/entities/auth_user.dart';
import 'package:kora_app_passenger/features/auth/domain/repositories/auth_repository.dart';
import 'package:kora_app_passenger/features/auth/presentation/bloc/auth_bloc.dart';
import 'package:mocktail/mocktail.dart';

class MockAuthRepository extends Mock implements AuthRepository {}

/// Espion : enregistre les appels analytiques dans l'ordre, sans rien envoyer.
class RecordingAnalyticsService implements AnalyticsService {
  final List<String> identified = [];
  int resets = 0;

  @override
  Future<void> init() async {}

  @override
  Future<void> identify(String distinctId) async => identified.add(distinctId);

  @override
  Future<void> reset() async => resets++;

  @override
  Future<void> startJourney() async {}

  @override
  Future<void> trackSearchPerformed({required int resultCount}) async {}

  @override
  Future<void> trackPaymentMethodSelected({
    required String method,
    String? provider,
  }) async {}

  @override
  Future<void> trackScreen(String name) async {}

  @override
  Future<void> setCapturePaused(bool paused) async {}
}

void main() {
  late MockAuthRepository repository;
  late RecordingAnalyticsService analytics;

  final session = AuthSession(
    token: 'token-de-test',
    expiresAt: DateTime(2099),
    user: const AuthUser(
      uuid: 'user-opaque-1',
      name: 'Aïcha HOUNKPÈ',
      email: 'aicha@example.com',
    ),
  );

  AuthBloc buildBloc() => AuthBloc(repository, analytics: analytics);

  setUp(() {
    repository = MockAuthRepository();
    analytics = RecordingAnalyticsService();
    // Par défaut la déconnexion aboutit : les tests qui n'en parlent pas
    // n'ont pas à s'en soucier.
    when(() => repository.logout()).thenAnswer((_) async => const Right(null));
  });

  test(
    'au démarrage avec une session restaurée, relie l\'identité au compte',
    () async {
      when(
        () => repository.currentSession(),
      ).thenAnswer((_) async => Right(session));
      final bloc = buildBloc();

      bloc.add(const AuthStarted());
      await bloc.stream.firstWhere((s) => s.status != AuthStatus.unknown);

      // Relié à l'identifiant opaque, et à lui seul.
      expect(analytics.identified, [session.user.uuid]);
      expect(analytics.resets, 0);
      await bloc.close();
    },
  );

  test(
    'au démarrage sans session, ne relie aucune identité',
    () async {
      when(
        () => repository.currentSession(),
      ).thenAnswer((_) async => const Right(null));
      final bloc = buildBloc();

      bloc.add(const AuthStarted());
      await bloc.stream.firstWhere((s) => s.status != AuthStatus.unknown);

      expect(analytics.identified, isEmpty);
      await bloc.close();
    },
  );

  test('une session ouverte relie l\'identité au compte', () async {
    when(
      () => repository.currentSession(),
    ).thenAnswer((_) async => const Right(null));
    final bloc = buildBloc();

    bloc.add(AuthSessionOpened(session));
    await bloc.stream.firstWhere((s) => s.isAuthenticated);

    expect(analytics.identified, [session.user.uuid]);
    await bloc.close();
  });

  test('l\'expiration de session réinitialise l\'identité', () async {
    when(
      () => repository.currentSession(),
    ).thenAnswer((_) async => const Right(null));
    final bloc = buildBloc();

    // Il faut être connecté pour que l'expiration agisse (sinon no-op).
    bloc.add(AuthSessionOpened(session));
    await bloc.stream.firstWhere((s) => s.isAuthenticated);

    bloc.add(const AuthSessionExpired());
    await bloc.stream.firstWhere((s) => s.status == AuthStatus.unauthenticated);

    expect(analytics.resets, 1);
    await bloc.close();
  });

  test('la déconnexion demandée réinitialise l\'identité', () async {
    when(
      () => repository.currentSession(),
    ).thenAnswer((_) async => const Right(null));
    final bloc = buildBloc();

    bloc.add(const AuthLogoutRequested());
    await bloc.stream.firstWhere(
      (s) => s.status == AuthStatus.unauthenticated && !s.isLoggingOut,
    );

    expect(analytics.resets, 1);
    await bloc.close();
  });
}
