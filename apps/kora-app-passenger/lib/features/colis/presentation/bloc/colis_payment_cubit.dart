import 'package:equatable/equatable.dart';
import 'package:flutter_bloc/flutter_bloc.dart';

import '../../../payment/domain/entities/payment_attempt.dart';
import '../../../payment/domain/entities/payment_catalog.dart';
import '../../domain/repositories/colis_repository.dart';

/// Où en est le règlement d'un envoi.
enum ColisPaymentStage {
  /// Rien n'a encore été demandé.
  idle,

  /// Le catalogue des moyens se charge.
  loadingMethods,

  /// Le catalogue est là, on attend le choix du voyageur.
  ready,

  /// La demande part chez le prestataire.
  paying,

  /// Le prestataire a la main : l'opérateur pousse sa demande de code.
  pending,

  /// Le serveur a conclu : encaissé.
  confirmed,

  /// Le serveur a conclu : échoué, ou la demande n'a pas abouti.
  failed,
}

class ColisPaymentState extends Equatable {
  const ColisPaymentState({
    this.stage = ColisPaymentStage.idle,
    this.catalog,
    this.attempt,
    this.message,
    this.isVerifying = false,
  });

  final ColisPaymentStage stage;

  /// Ce que le serveur accepte pour cet envoi-là. Nul tant qu'il n'a
  /// pas répondu.
  final PaymentCatalog? catalog;

  /// Le paiement en cours, tel que le serveur le tient.
  final PaymentAttempt? attempt;

  final String? message;

  /// Le serveur est en train d'interroger le prestataire, à la demande
  /// du voyageur. Ce n'est pas une étape du règlement — l'étape ne
  /// change qu'au verdict —, mais l'écran d'attente doit le montrer :
  /// un bouton muet se faisait presser deux fois.
  final bool isVerifying;

  bool get isBusy =>
      stage == ColisPaymentStage.loadingMethods ||
      stage == ColisPaymentStage.paying;

  bool get hasFailed => stage == ColisPaymentStage.failed;
  bool get isConfirmed => stage == ColisPaymentStage.confirmed;

  /// Le paiement attend encore le prestataire : il reste quelque chose
  /// à relire.
  bool get isPending => stage == ColisPaymentStage.pending;

  @override
  List<Object?> get props => [stage, catalog, attempt, message, isVerifying];
}

/// Règle un envoi, du catalogue des moyens jusqu'à la confirmation.
///
/// **L'app ne conclut jamais un paiement.** Elle lance la demande, puis
/// relit l'état que le serveur tient ; lui seul interroge le
/// prestataire et décide. Un écran qui afficherait « payé » sur la
/// seule réponse d'un widget mentirait au voyageur.
class ColisPaymentCubit extends Cubit<ColisPaymentState> {
  ColisPaymentCubit(this._repository) : super(const ColisPaymentState());

  final ColisRepository _repository;

  /// Les moyens acceptés pour cet envoi. À redemander par envoi : le
  /// catalogue dépend du pays du hub et du corridor.
  Future<void> loadMethods(String parcelUuid) async {
    if (state.isBusy) return;

    emit(const ColisPaymentState(stage: ColisPaymentStage.loadingMethods));

    final result = await _repository.paymentMethods(parcelUuid);

    result.fold(
      (failure) => emit(
        ColisPaymentState(
          stage: ColisPaymentStage.failed,
          message: failure.message,
        ),
      ),
      (catalog) => emit(
        ColisPaymentState(stage: ColisPaymentStage.ready, catalog: catalog),
      ),
    );
  }

  /// Lance le règlement. [amount] est le montant du serveur, relu sur
  /// le colis et jamais recomposé par l'app.
  Future<PaymentAttempt?> pay({
    required String parcelUuid,
    required String method,
    required int amount,
    required String idempotencyKey,
    String? provider,
    String? network,
    String? payerPhone,
    int? walletAmount,
    int? pointsAmount,
  }) async {
    if (state.isBusy) return null;

    emit(
      ColisPaymentState(
        stage: ColisPaymentStage.paying,
        catalog: state.catalog,
      ),
    );

    final result = await _repository.pay(
      parcelUuid: parcelUuid,
      method: method,
      amount: amount,
      idempotencyKey: idempotencyKey,
      provider: provider,
      network: network,
      payerPhone: payerPhone,
      walletAmount: walletAmount,
      pointsAmount: pointsAmount,
    );

    return result.fold((failure) {
      emit(
        ColisPaymentState(
          stage: ColisPaymentStage.failed,
          catalog: state.catalog,
          message: failure.message,
        ),
      );

      return null;
    }, _settle);
  }

  /// Relit l'état connu du paiement, sans rien demander au prestataire.
  Future<PaymentAttempt?> refresh({
    required String parcelUuid,
    required String paymentUuid,
  }) async {
    final result = await _repository.paymentStatus(
      parcelUuid: parcelUuid,
      paymentUuid: paymentUuid,
    );

    return result.fold((_) => null, _settle);
  }

  /// Demande au serveur d'interroger le prestataire maintenant.
  ///
  /// Réservé au geste explicite du voyageur (« J'ai payé ») : la boucle
  /// d'attente passe par [refresh], moins coûteuse pour un prestataire
  /// qui impose ses propres limites d'appel.
  Future<PaymentAttempt?> verify({
    required String parcelUuid,
    required String paymentUuid,
    String? transactionId,
  }) async {
    // Un second appui pendant que le serveur interroge relancerait la
    // même question au prestataire, qui facture ses appels.
    if (state.isVerifying) return null;

    emit(
      ColisPaymentState(
        stage: state.stage,
        catalog: state.catalog,
        attempt: state.attempt,
        isVerifying: true,
      ),
    );

    final result = await _repository.verifyPayment(
      parcelUuid: parcelUuid,
      paymentUuid: paymentUuid,
      transactionId: transactionId,
    );

    return result.fold((failure) {
      emit(
        ColisPaymentState(
          stage: state.stage,
          catalog: state.catalog,
          attempt: state.attempt,
          message: failure.message,
        ),
      );

      return null;
    }, _settle);
  }

  /// Range la tentative dans l'étape que son état impose.
  PaymentAttempt _settle(PaymentAttempt attempt) {
    emit(
      ColisPaymentState(
        stage: switch (attempt.status) {
          PaymentAttemptStatus.confirmed => ColisPaymentStage.confirmed,
          PaymentAttemptStatus.pending => ColisPaymentStage.pending,
          _ => ColisPaymentStage.failed,
        },
        catalog: state.catalog,
        attempt: attempt,
        message: attempt.failureMessage,
      ),
    );

    return attempt;
  }
}
