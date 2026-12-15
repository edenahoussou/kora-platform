import 'package:equatable/equatable.dart';
import 'package:flutter_bloc/flutter_bloc.dart';

import '../../../../core/errors/failures.dart';
import '../../../../core/result/result.dart';
import '../../domain/entities/cash_session.dart';
import '../../domain/repositories/caisse_repository.dart';

enum CaisseBusy { none, loading, opening, closing }

class CaisseState extends Equatable {
  const CaisseState({
    this.overview,
    this.busy = CaisseBusy.none,
    this.errorMessage,
    this.loaded = false,
  });

  /// `null` tant que le serveur n'a pas répondu.
  final CashOverview? overview;
  final CaisseBusy busy;
  final String? errorMessage;

  /// Au moins une lecture a abouti (ou échoué) : l'écran peut s'afficher.
  final bool loaded;

  CashSession? get session => overview?.session;

  /// Le serveur n'a pas encore la caisse mobile.
  bool get unavailable => overview != null && !overview!.available;
  bool get isBusy => busy != CaisseBusy.none;

  /// On peut encaisser : une caisse ouverte, du jour.
  bool canSell(DateTime now) =>
      (session?.isOpen ?? false) && !session!.isStale(now);

  CaisseState copyWith({
    CashOverview? overview,
    CaisseBusy? busy,
    String? errorMessage,
    bool clearError = false,
    bool? loaded,
  }) => CaisseState(
    overview: overview ?? this.overview,
    busy: busy ?? this.busy,
    errorMessage: clearError ? null : (errorMessage ?? this.errorMessage),
    loaded: loaded ?? this.loaded,
  );

  @override
  List<Object?> get props => <Object?>[overview, busy, errorMessage, loaded];
}

/// La caisse du convoyeur : lire, ouvrir, fermer. Une seule instance
/// pour l'app — l'accueil, l'écran caisse et le guichet lisent le même
/// état.
///
/// La caisse appartient à l'agent connecté : [bindUser] l'oublie dès que
/// l'agent change (déconnexion, autre convoyeur sur le même téléphone),
/// pour qu'un agent n'encaisse jamais sur la caisse du précédent.
class CaisseCubit extends Cubit<CaisseState> {
  CaisseCubit(this._repository) : super(const CaisseState());

  final CaisseRepository _repository;

  String? _userUuid;

  /// Change à chaque oubli : une réponse demandée pour l'agent précédent
  /// est ignorée.
  int _generation = 0;

  /// L'agent connecté, `null` une fois déconnecté.
  void bindUser(String? userUuid) {
    if (userUuid == _userUuid) return;
    _userUuid = userUuid;
    _generation++;
    if (!isClosed) emit(const CaisseState());
  }

  Future<void> load() async {
    if (state.isBusy) return;
    final int generation = _generation;
    emit(state.copyWith(busy: CaisseBusy.loading, clearError: true));

    final Result<CashOverview> result = await _repository.overview();
    if (isClosed || generation != _generation) return;

    result.when(
      onSuccess: (CashOverview overview) => emit(
        state.copyWith(overview: overview, busy: CaisseBusy.none, loaded: true),
      ),
      onFailure: (Failure failure) => emit(
        state.copyWith(
          busy: CaisseBusy.none,
          errorMessage: failure.message,
          loaded: true,
        ),
      ),
    );
  }

  /// Ouvre la caisse. Renvoie `true` si le serveur l'a ouverte.
  Future<bool> open({
    required List<CashOpeningLine> lines,
    String? registerUuid,
  }) async {
    if (state.isBusy || lines.isEmpty) return false;
    final int generation = _generation;
    emit(state.copyWith(busy: CaisseBusy.opening, clearError: true));

    final Result<CashSession> result = await _repository.open(
      lines: lines,
      registerUuid: registerUuid,
    );
    if (isClosed || generation != _generation) return false;

    return result.when(
      onSuccess: (CashSession session) {
        emit(
          state.copyWith(
            busy: CaisseBusy.none,
            overview: _withSession(session),
          ),
        );

        return true;
      },
      onFailure: (Failure failure) {
        emit(
          state.copyWith(busy: CaisseBusy.none, errorMessage: failure.message),
        );

        return false;
      },
    );
  }

  /// Ferme la caisse. Renvoie `true` si le serveur l'a prise en compte.
  Future<bool> closeSession(List<CashClosingLine> lines) async {
    final CashSession? session = state.session;
    if (session == null || !session.isOpen || state.isBusy) return false;
    final int generation = _generation;
    emit(state.copyWith(busy: CaisseBusy.closing, clearError: true));

    final Result<CashSession> result = await _repository.close(
      sessionUuid: session.uuid,
      lines: lines,
    );
    if (isClosed || generation != _generation) return false;

    return result.when(
      onSuccess: (CashSession closed) {
        emit(
          state.copyWith(busy: CaisseBusy.none, overview: _withSession(closed)),
        );

        return true;
      },
      onFailure: (Failure failure) {
        emit(
          state.copyWith(busy: CaisseBusy.none, errorMessage: failure.message),
        );

        return false;
      },
    );
  }

  CashOverview _withSession(CashSession session) {
    final CashOverview? current = state.overview;

    return CashOverview(
      session: session,
      accounts: current?.accounts ?? const <CashAccount>[],
      registers: current?.registers ?? const <CashRegisterOption>[],
      canOpen: current?.canOpen ?? true,
    );
  }
}
