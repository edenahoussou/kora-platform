import 'package:equatable/equatable.dart';
import 'package:flutter_bloc/flutter_bloc.dart';

import '../../../core/errors/failures.dart';
import '../../../core/result/result.dart';
import '../data/conductor_cash_repository.dart';
import '../domain/conductor_cash.dart';

class ConductorCashState extends Equatable {
  const ConductorCashState({
    this.cash,
    this.loading = false,
    this.acting,
    this.errorMessage,
  });

  /// `null` tant que le serveur n'a pas répondu.
  final ConductorCash? cash;
  final bool loading;

  /// La remise en cours de confirmation ou de contestation.
  final String? acting;
  final String? errorMessage;

  @override
  List<Object?> get props => <Object?>[cash, loading, acting, errorMessage];
}

/// La caisse du convoyeur connecté. Une instance par écran : elle se
/// relit à chaque ouverture, rien n'est gardé d'un agent à l'autre.
class ConductorCashCubit extends Cubit<ConductorCashState> {
  ConductorCashCubit(this._repository) : super(const ConductorCashState());

  final ConductorCashRepository _repository;

  Future<void> load() async {
    if (state.loading) return;
    emit(ConductorCashState(cash: state.cash, loading: true));
    final Result<ConductorCash> result = await _repository.load();
    if (isClosed) return;
    result.when(
      onSuccess: (ConductorCash cash) => emit(ConductorCashState(cash: cash)),
      onFailure: (Failure f) =>
          emit(ConductorCashState(cash: state.cash, errorMessage: f.message)),
    );
  }

  Future<bool> confirm(ConductorRemittance remittance) => _act(
    remittance.uuid,
    () => _repository.confirm(remittance.uuid, remittance.amount),
  );

  Future<bool> reject(ConductorRemittance remittance, String reason) =>
      _act(remittance.uuid, () => _repository.reject(remittance.uuid, reason));

  Future<bool> _act(String uuid, Future<Result<void>> Function() call) async {
    if (state.acting != null) return false;
    emit(ConductorCashState(cash: state.cash, acting: uuid));
    final Result<void> result = await call();
    if (isClosed) return false;
    final String? error = result.when<String?>(
      onSuccess: (_) => null,
      onFailure: (Failure f) => f.message,
    );
    emit(ConductorCashState(cash: state.cash, errorMessage: error));
    if (error != null) return false;
    await load();

    return true;
  }
}
