import 'dart:async';

import 'package:equatable/equatable.dart';
import 'package:flutter_bloc/flutter_bloc.dart';

import '../../../../core/analytics/analytics_service.dart';
import '../../../../core/analytics/noop_analytics_service.dart';
import '../../../../core/network/session_expiry.dart';

import '../../domain/entities/auth_session.dart';
import '../../domain/entities/auth_user.dart';
import '../../domain/repositories/auth_repository.dart';

part 'auth_event.dart';
part 'auth_state.dart';

/// Couche PRESENTATION : qui est connecté, et depuis quand.
///
/// Il vit aussi longtemps que l'app — c'est lui que le routeur interroge
/// pour savoir s'il faut afficher la bienvenue ou l'accueil. La
/// chorégraphie de l'inscription (e-mail → code → PIN) ne le concerne
/// pas : elle est dans [AuthFlowBloc], et ne lui parle qu'une fois la
/// session ouverte, par [AuthSessionOpened].
class AuthBloc extends Bloc<AuthEvent, AuthState> {
  AuthBloc(this._repository, {AnalyticsService? analytics})
      : _analytics = analytics ?? const NoopAnalyticsService(),
        super(const AuthState()) {
    on<AuthStarted>(_onStarted);
    on<AuthSessionOpened>(_onSessionOpened);
    on<AuthUserRefreshed>(_onUserRefreshed);
    on<AuthProfileUpdated>(_onProfileUpdated);
    on<AuthLogoutRequested>(_onLogoutRequested);
    on<AuthSessionExpired>(_onSessionExpired);
  }

  final AuthRepository _repository;

  /// Lie/délie l'identité analytique au cycle de session (MEZ-184). Optionnel
  /// pour les tests : Noop par défaut.
  final AnalyticsService _analytics;

  StreamSubscription<void>? _expiry;

  /// Écoute les sessions refusées par le serveur.
  ///
  /// Posé par l'app plutôt qu'injecté : le bloc se teste sans réseau, et
  /// un test qui n'appelle pas ceci ne voit jamais passer d'expiration.
  void watchExpiry(SessionExpiry expiry) {
    _expiry ??= expiry.expirations.listen(
      (_) => add(const AuthSessionExpired()),
    );
  }

  @override
  Future<void> close() async {
    await _expiry?.cancel();
    return super.close();
  }

  Future<void> _onStarted(AuthStarted event, Emitter<AuthState> emit) async {
    final result = await _repository.currentSession();

    final session = result.fold<AuthSession?>(
      (failure) => null,
      (session) => session,
    );

    // Session restaurée au démarrage : on relie l'identité analytique au
    // compte (identifiant opaque, jamais e-mail/téléphone).
    if (session != null) {
      unawaited(_analytics.identify(session.user.uuid));
    }

    emit(
      // Même en cas d'échec de lecture, on tranche : « on ne sait pas »
      // n'est pas un état dans lequel l'app peut rester, le routeur
      // attend une réponse.
      session == null
          ? const AuthState(status: AuthStatus.unauthenticated)
          : AuthState(status: AuthStatus.authenticated, session: session),
    );
  }

  void _onSessionOpened(AuthSessionOpened event, Emitter<AuthState> emit) {
    // Connexion : on relie l'identité analytique au compte.
    unawaited(_analytics.identify(event.session.user.uuid));
    emit(AuthState(status: AuthStatus.authenticated, session: event.session));
  }

  Future<void> _onUserRefreshed(
    AuthUserRefreshed event,
    Emitter<AuthState> emit,
  ) async {
    final session = state.session;
    if (session == null) return;

    final result = await _repository.refreshUser();

    emit(
      result.fold(
        // Un profil non rafraîchi n'est pas une déconnexion : on garde la
        // session et on signale l'échec.
        (failure) => state.copyWith(errorMessage: failure.message),
        (user) => state.copyWith(
          session: AuthSession(
            token: session.token,
            tokenType: session.tokenType,
            expiresAt: session.expiresAt,
            user: user,
            device: session.device,
          ),
          errorMessage: '',
        ),
      ),
    );
  }

  void _onProfileUpdated(AuthProfileUpdated event, Emitter<AuthState> emit) {
    final session = state.session;
    if (session == null) return;

    emit(
      state.copyWith(
        session: AuthSession(
          token: session.token,
          tokenType: session.tokenType,
          expiresAt: session.expiresAt,
          user: event.user,
          device: session.device,
        ),
        errorMessage: '',
      ),
    );
  }

  Future<void> _onSessionExpired(
    AuthSessionExpired event,
    Emitter<AuthState> emit,
  ) async {
    // Déjà dehors : plusieurs requêtes en vol répondent 401 ensemble, et
    // rejouer la purge à chacune ferait clignoter l'écran de connexion.
    if (!state.isAuthenticated) return;

    // L'état bascule d'abord : le garde de navigation écoute ce bloc, et
    // c'est lui qui ramène à l'accueil public. Le stockage se purge
    // ensuite — attendre l'écriture avant de rendre la main laisserait
    // l'écran mort une fraction de seconde de plus.
    emit(const AuthState(status: AuthStatus.unauthenticated));

    // Identité analytique réinitialisée : les événements suivants repartent
    // anonymes (MEZ-184).
    unawaited(_analytics.reset());

    await _repository.logout();
  }

  Future<void> _onLogoutRequested(
    AuthLogoutRequested event,
    Emitter<AuthState> emit,
  ) async {
    // Une seconde demande pendant l'appel révoquerait un token déjà
    // révoqué, et ferait clignoter l'écran de profil pour rien.
    if (state.isLoggingOut) return;

    emit(state.copyWith(isLoggingOut: true, errorMessage: ''));

    final result = await _repository.logout();

    // Identité analytique réinitialisée au changement d'état de compte.
    unawaited(_analytics.reset());

    // Déconnecté dans les deux cas : le repository purge le stockage même
    // quand le serveur ne répond pas. Rester « connecté » ici afficherait
    // un compte auquel l'app n'a plus accès.
    emit(
      AuthState(
        status: AuthStatus.unauthenticated,
        errorMessage: result.fold((failure) => failure.message, (_) => ''),
      ),
    );
  }
}
