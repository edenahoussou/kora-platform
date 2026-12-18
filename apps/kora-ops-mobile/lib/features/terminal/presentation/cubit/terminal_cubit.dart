import 'dart:async';

import 'package:equatable/equatable.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import '../../../../core/errors/failures.dart';
import '../../../auth/presentation/cubit/auth_cubit.dart';
import '../../domain/entities/terminal.dart';
import '../../domain/repositories/terminal_repository.dart';

part 'terminal_state.dart';

/// Lie le terminal P501 à cet appareil et expose son état courant — c'est
/// la seule source de vérité utilisée par `AuthGuard` pour décider si
/// l'écran de liaison terminal doit s'afficher (voir MEZ-91 / document.md
/// § Terminal P501, même rôle qu'`AuthCubit` pour la session).
class TerminalCubit extends Cubit<TerminalState> {
  TerminalCubit(this._repository, AuthCubit authCubit)
    : super(const TerminalInitial()) {
    // La session OPS (`TerminalSession` côté backend) est liée au jeton
    // Sanctum courant : un nouveau login change de jeton, donc l'ancienne
    // session OPS ne couvre plus les appels `ops/*` même si le terminal
    // reste correctement lié sur cet appareil (GET /ops/departures répond
    // alors 401 "Aucune session OPS n'est ouverte pour ce terminal").
    // On rejoue donc le handshake dès qu'une connexion aboutit — même
    // stratégie que `NotificationCubit`, qui écoute déjà `AuthCubit` pour
    // se réinitialiser à la connexion.
    //
    // Seulement après une VRAIE connexion (PIN ou OTP : `authenticate`,
    // qui passe directement d'un état déconnecté à `AuthAuthenticated`).
    // `checkAuthStatus` émet `AuthLoading` puis `AuthAuthenticated` au
    // démarrage et à chaque retour au premier plan (aperçu d'impression,
    // WhatsApp, volet de notifications…) avec le même jeton : relancer la
    // liaison là renvoyait l'agent sur « Liaison du téléphone » puis sur
    // l'accueil, et il perdait l'écran en cours. Au démarrage,
    // `bootstrap` rafraîchit déjà le terminal ; le rafraîchissement du
    // profil (`AuthAuthenticated` → `AuthAuthenticated`) non plus ne
    // change pas de jeton.
    AuthState previous = authCubit.state;
    _authSubscription = authCubit.stream.listen((AuthState state) {
      final bool freshLogin =
          state is AuthAuthenticated &&
          previous is! AuthLoading &&
          previous is! AuthAuthenticated;
      previous = state;
      if (freshLogin) unawaited(_relinkAfterAuthentication());
    });
  }

  final TerminalRepository _repository;
  late final StreamSubscription<AuthState> _authSubscription;

  /// Appelé au démarrage (voir `SplashPage._bootstrap`, en parallèle de
  /// `AuthCubit.checkAuthStatus`) : relit le terminal en cache pour une
  /// décision **immédiate**, sans attendre le réseau — l'app doit rester
  /// utilisable hors ligne tant que le terminal n'a pas été explicitement
  /// perdu/désactivé côté serveur. Se résout dès la lecture locale
  /// terminée ; si un terminal est en cache, un handshake de
  /// rafraîchissement est lancé en tâche de fond **sans être attendu ici**
  /// (voir `_refreshInBackground`) — `SplashPage` ne doit jamais rester
  /// bloqué sur un réseau lent ou absent.
  Future<void> bootstrap() async {
    final Terminal? cached = await _repository.cachedTerminal();

    if (cached == null) {
      emit(const TerminalUnlinked());
      return;
    }

    emit(TerminalLinked(cached, fromCache: true));
    unawaited(_refreshInBackground(cached.serialNumber));
  }

  Future<void> _refreshInBackground(String serialNumber) async {
    final result = await _repository.handshake(serialNumber);

    result.when(
      onSuccess: (terminal) => emit(TerminalLinked(terminal)),
      onFailure: (failure) {
        switch (failure) {
          case TerminalUnknownFailure():
            emit(TerminalUnknown(failure.message));
          case TerminalNotUsableFailure():
            emit(TerminalNotUsable(failure.code, failure.message));
          default:
            // Réseau/serveur indisponible : on reste sur l'instantané en
            // cache déjà émis, silencieusement — voir docstring ci-dessus.
            break;
        }
      },
    );
  }

  /// Appelé depuis `TerminalSetupPage` : soit la saisie manuelle d'un
  /// numéro de série P501, soit — en mode téléphone — la liaison
  /// automatique avec l'empreinte de l'appareil (voir
  /// `TerminalRepository.phoneSerialNumber`, ticket "Supporter le scan
  /// par caméra téléphone en alternative au P501").
  Future<void> link(String serialNumber) async {
    emit(const TerminalLinking());
    final result = await _repository.handshake(serialNumber);

    result.when(
      onSuccess: (terminal) => emit(TerminalLinked(terminal)),
      onFailure: (failure) {
        switch (failure) {
          case TerminalUnknownFailure():
            emit(TerminalUnknown(failure.message));
          case TerminalNotUsableFailure():
            emit(TerminalNotUsable(failure.code, failure.message));
          default:
            emit(TerminalError(failure.message));
        }
      },
    );
  }

  /// « Changer de terminal » (voir Profil) : oublie le terminal lié et
  /// fait retomber l'app sur l'écran de liaison à la prochaine navigation.
  Future<void> forget() async {
    await _repository.forget();
    emit(const TerminalUnlinked());
  }

  /// Déclenché automatiquement sur `AuthAuthenticated` (voir le `listen`
  /// du constructeur) : rejoue le handshake du terminal en cache avec le
  /// jeton fraîchement émis, pour rouvrir la session OPS derrière.
  /// Ne fait rien s'il n'y a pas de terminal en cache ("tant que c'est
  /// valide") : `AuthGuard` renvoie déjà sur `/terminal/setup` dans ce
  /// cas, il n'y a rien à relier automatiquement.
  ///
  /// Le temps du handshake, l'état passe à [TerminalLinking] : `AuthGuard`
  /// garde alors l'agent sur l'écran de liaison au lieu de l'envoyer sur
  /// l'accueil. Sans cela, l'accueil appelait `ops/*` (caisse, ventes,
  /// départs) avant que la session OPS du nouveau jeton n'existe ; le
  /// serveur répondait 401 `session_not_opened`, pris pour une session
  /// expirée : retour à la connexion, en boucle.
  Future<void> _relinkAfterAuthentication() async {
    // Tout de suite, avant la moindre lecture asynchrone : sinon
    // `AuthGuard` voit encore l'ancien `TerminalLinked` et ouvre l'accueil,
    // dont les appels `ops/*` partent avant la session.
    final TerminalState previous = state;
    if (previous is TerminalLinked) emit(const TerminalLinking());

    final Terminal? cached = await _repository.cachedTerminal();
    if (cached == null) {
      if (previous is TerminalLinked && !isClosed) {
        emit(const TerminalUnlinked());
      }
      return;
    }

    await _reopenOnce(cached, showProgress: true);
  }

  Future<bool>? _reopening;

  /// Rouvre la session OPS du terminal en cache — après une connexion, ou
  /// quand le serveur répond `session_not_opened` alors que le jeton est
  /// valide (voir `SessionExpiryInterceptor`, qui rejoue ensuite la
  /// requête refusée). Un seul handshake à la fois : les appels
  /// concurrents attendent le même. Rend `true` si la session est rouverte.
  ///
  /// La réouverture est silencieuse : l'état reste [TerminalLinked] et
  /// l'agent reste sur l'écran où il travaille. Seule la connexion passe
  /// par [TerminalLinking] (écran de liaison).
  Future<bool> reopenSession([Terminal? terminal]) =>
      _reopenOnce(terminal, showProgress: false);

  Future<bool> _reopenOnce(Terminal? terminal, {required bool showProgress}) {
    return _reopening ??= _reopen(terminal, showProgress: showProgress)
        .whenComplete(() {
          _reopening = null;
        });
  }

  Future<bool> _reopen(Terminal? terminal, {required bool showProgress}) async {
    final Terminal? cached = terminal ?? await _repository.cachedTerminal();
    if (cached == null || isClosed) return false;

    if (showProgress) emit(const TerminalLinking());
    final result = await _repository.handshake(cached.serialNumber);
    if (isClosed) return false;

    return result.when(
      onSuccess: (terminal) {
        emit(TerminalLinked(terminal));
        return true;
      },
      onFailure: (failure) {
        switch (failure) {
          case TerminalUnknownFailure():
            emit(TerminalUnknown(failure.message));
          case TerminalNotUsableFailure():
            emit(TerminalNotUsable(failure.code, failure.message));
          default:
            // Réseau/serveur indisponible : l'app reste utilisable hors
            // ligne sur le terminal en cache, comme au démarrage.
            emit(TerminalLinked(cached, fromCache: true));
        }
        return false;
      },
    );
  }

  @override
  Future<void> close() {
    unawaited(_authSubscription.cancel());
    return super.close();
  }
}
