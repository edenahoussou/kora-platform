import 'dart:async';

import 'package:bloc_test/bloc_test.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:kora_ops_mobile/app/router/auth_guard.dart';
import 'package:kora_ops_mobile/features/auth/domain/entities/auth_user.dart';
import 'package:kora_ops_mobile/features/auth/presentation/cubit/auth_cubit.dart';
import 'package:kora_ops_mobile/features/terminal/domain/entities/terminal.dart';
import 'package:kora_ops_mobile/features/terminal/domain/entities/terminal_status.dart';
import 'package:kora_ops_mobile/features/terminal/presentation/cubit/terminal_cubit.dart';
import 'package:mocktail/mocktail.dart';

class _Auth extends MockCubit<AuthState> implements AuthCubit {}

class _Terminal extends MockCubit<TerminalState> implements TerminalCubit {}

const AuthUser convoyeur = AuthUser(
  uuid: 'u-1',
  name: 'Convoyeur',
  email: 'c@kora.test',
);

const Terminal phone = Terminal(
  uuid: 't-1',
  serialNumber: 'SN-1',
  status: TerminalStatus.active,
);

void main() {
  late StreamController<AuthState> auth;
  late StreamController<TerminalState> terminal;
  late _Auth authCubit;
  late _Terminal terminalCubit;
  late AuthGuard guard;
  late int notifications;

  Future<void> emitAuth(AuthState state) async {
    when(() => authCubit.state).thenReturn(state);
    auth.add(state);
    await Future<void>.delayed(Duration.zero);
  }

  Future<void> emitTerminal(TerminalState state) async {
    when(() => terminalCubit.state).thenReturn(state);
    terminal.add(state);
    await Future<void>.delayed(Duration.zero);
  }

  setUp(() {
    auth = StreamController<AuthState>.broadcast();
    terminal = StreamController<TerminalState>.broadcast();
    authCubit = _Auth();
    terminalCubit = _Terminal();
    when(() => authCubit.stream).thenAnswer((_) => auth.stream);
    when(() => terminalCubit.stream).thenAnswer((_) => terminal.stream);
    when(() => authCubit.state).thenReturn(const AuthAuthenticated(convoyeur));
    when(
      () => terminalCubit.state,
    ).thenReturn(const TerminalLinked(phone, fromCache: true));
    guard = AuthGuard(authCubit, terminalCubit);
    notifications = 0;
    guard.addListener(() => notifications++);
  });

  tearDown(() async {
    guard.dispose();
    await auth.close();
    await terminal.close();
  });

  test('retour au premier plan : la route ouverte n’est pas relue', () async {
    // `checkAuthStatus()` au retour au premier plan, puis le handshake
    // terminal de fond : rien ne change pour la redirection.
    await emitAuth(const AuthLoading());
    await emitAuth(const AuthAuthenticated(convoyeur));
    await emitTerminal(const TerminalLinked(phone));

    expect(notifications, 0);
  });

  test('déconnexion et terminal perdu préviennent le routeur', () async {
    await emitTerminal(const TerminalUnknown('Terminal inconnu'));
    expect(notifications, 1);

    await emitTerminal(const TerminalLinked(phone));
    expect(notifications, 2);

    await emitAuth(const AuthUnauthenticated(savedIdentifier: 'c@kora.test'));
    expect(notifications, 3);
    expect(guard.redirect('/home'), '/login/pin');

    await emitAuth(const AuthLoading());
    await emitAuth(const AuthAuthenticated(convoyeur));
    expect(notifications, 4);
  });
}
