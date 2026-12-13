import 'dart:async';

import 'package:equatable/equatable.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:uuid/uuid.dart';

import '../../../../core/errors/failures.dart';
import '../../../../core/result/result.dart';
import '../../domain/entities/onboard_fare.dart';
import '../../domain/entities/onboard_sale.dart';
import '../../domain/entities/onboard_seat.dart';
import '../../domain/entities/onboard_segment.dart';
import '../../domain/repositories/onboard_sale_repository.dart';

part 'onboard_sale_state.dart';

/// Orchestre la vente d'un billet à bord, du segment au billet imprimé.
///
/// Deux règles tiennent tout le reste.
///
/// **Rien n'est acquis sans le serveur.** L'écran du billet ne s'ouvre
/// que sur un encaissement `confirmed` *et* un billet reçu
/// ([OnboardSaleState.isSaleComplete]). Une réponse `pending`, un
/// timeout, une coupure : on attend ou on échoue, jamais on n'annonce.
///
/// **Une vente, une clé.** [_idempotencyKey] est tirée une seule fois,
/// au moment de retenir la place, et resservie pour l'encaissement comme
/// pour chaque reprise. C'est ce qui fait qu'un convoyeur qui appuie deux
/// fois, ou qui reprend après une coupure, n'émet pas deux billets et ne
/// compte pas deux fois la recette. Elle n'est remise à zéro que par
/// [reset], c'est-à-dire pour une vente réellement nouvelle.
class OnboardSaleCubit extends Cubit<OnboardSaleState> {
  OnboardSaleCubit(
    this._repository, {
    required String departureUuid,
    String Function()? newUuid,
  }) : _departureUuid = departureUuid,
       _newUuid = newUuid ?? (() => const Uuid().v4()),
       super(const OnboardSaleState());

  final OnboardSaleRepository _repository;
  final String _departureUuid;
  final String Function() _newUuid;

  /// Tirée au premier [holdSeat], gardée jusqu'à [reset].
  String? _idempotencyKey;

  Timer? _settlementPoll;

  /// Nombre d'interrogations déjà faites sur l'encaissement en cours.
  int _settlementAttempts = 0;

  /// Plafond d'attente : au-delà, on rend la main au convoyeur plutôt que
  /// de le laisser devant un écran qui tourne. La vente n'est pas perdue
  /// pour autant — [retrySettlement] la reprend avec la même clé.
  static const int _maxSettlementAttempts = 30;

  @override
  Future<void> close() {
    _settlementPoll?.cancel();

    return super.close();
  }

  /// Première chose faite à l'ouverture : demander au serveur si la vente
  /// est seulement possible, et entre quels arrêts.
  Future<void> open() async {
    emit(
      state.copyWith(
        step: OnboardSaleStep.opening,
        busy: OnboardSaleBusy.loading,
        clearError: true,
      ),
    );

    final Result<OnboardSaleWindow> result = await _repository.saleWindow(
      _departureUuid,
    );
    if (isClosed) return;

    result.when(
      onSuccess: (OnboardSaleWindow window) {
        if (!window.sellable || window.boardableStops.isEmpty) {
          emit(
            state.copyWith(
              step: OnboardSaleStep.blocked,
              busy: OnboardSaleBusy.none,
              window: window,
              blockedReason: _readableReason(window.reason),
            ),
          );

          return;
        }
        emit(
          state.copyWith(
            step: OnboardSaleStep.segment,
            busy: OnboardSaleBusy.none,
            window: window,
          ),
        );
      },
      onFailure: (Failure failure) => emit(
        state.copyWith(
          step: OnboardSaleStep.blocked,
          busy: OnboardSaleBusy.none,
          blockedReason: failure.message,
        ),
      ),
    );
  }

  /// Choisit l'arrêt de montée. Remet à zéro ce qui en dépend : la
  /// destination, la place et le tarif n'ont plus de sens si on monte
  /// ailleurs.
  void chooseOrigin(OnboardStop stop) {
    emit(
      state.copyWith(
        origin: stop,
        clearDestination: true,
        clearSeats: true,
        clearFare: true,
        clearError: true,
      ),
    );
  }

  void chooseDestination(OnboardStop stop) {
    emit(
      state.copyWith(
        destination: stop,
        clearSeats: true,
        clearFare: true,
        clearError: true,
      ),
    );
  }

  /// Fixe le nombre de places à vendre (un billet par place). Si on réduit
  /// le nombre, on oublie les sièges choisis en trop.
  void setSeatCount(int count) {
    final int clamped = count.clamp(1, 6);
    Set<String> selected = state.selectedSeatCodes;
    if (selected.length > clamped) {
      selected = selected.take(clamped).toSet();
    }
    emit(
      state.copyWith(
        seatCount: clamped,
        selectedSeatCodes: selected,
        clearFare: true,
        clearError: true,
      ),
    );
  }

  /// Passe au plan de salle et demande les places vendables **sur ce
  /// segment** : un siège occupé plus tôt dans le trajet peut être libre
  /// ici.
  Future<void> loadSeats() async {
    final OnboardStop? origin = state.origin;
    final OnboardStop? destination = state.destination;
    if (origin == null || destination == null) return;

    emit(
      state.copyWith(
        step: OnboardSaleStep.seat,
        busy: OnboardSaleBusy.loading,
        clearError: true,
      ),
    );

    final Result<List<OnboardSeat>> result = await _repository.seats(
      departureUuid: _departureUuid,
      originStopUuid: origin.uuid,
      destinationStopUuid: destination.uuid,
    );
    if (isClosed) return;

    result.when(
      onSuccess: (List<OnboardSeat> seats) =>
          emit(state.copyWith(busy: OnboardSaleBusy.none, seats: seats)),
      onFailure: (Failure failure) => emit(
        state.copyWith(
          busy: OnboardSaleBusy.none,
          errorMessage: failure.message,
        ),
      ),
    );
  }

  /// Ajoute ou retire un siège de la sélection, sans dépasser le nombre de
  /// places demandé. Retoucher un siège déjà choisi le libère.
  void toggleSeat(String seatCode) {
    final Set<String> selected = Set<String>.from(state.selectedSeatCodes);
    if (selected.contains(seatCode)) {
      selected.remove(seatCode);
    } else {
      if (selected.length >= state.seatCount) return;
      selected.add(seatCode);
    }
    emit(state.copyWith(selectedSeatCodes: selected, clearError: true));
  }

  void goToTraveller() {
    if (!state.hasAllSeats) return;
    emit(state.copyWith(step: OnboardSaleStep.traveller, clearError: true));
  }

  /// Enregistre l'identité des voyageurs (un par siège) et demande le
  /// tarif au serveur.
  Future<void> submitTravellers(List<OnboardTraveller> travellers) async {
    final OnboardStop? origin = state.origin;
    final OnboardStop? destination = state.destination;
    if (origin == null || destination == null) return;
    if (travellers.length != state.seatCount) return;

    emit(
      state.copyWith(
        travellers: travellers,
        step: OnboardSaleStep.fare,
        busy: OnboardSaleBusy.loading,
        clearError: true,
      ),
    );

    final Result<OnboardFare> result = await _repository.quote(
      departureUuid: _departureUuid,
      originStopUuid: origin.uuid,
      destinationStopUuid: destination.uuid,
      passengers: state.seatCount,
    );
    if (isClosed) return;

    result.when(
      onSuccess: (OnboardFare fare) =>
          emit(state.copyWith(busy: OnboardSaleBusy.none, fare: fare)),
      onFailure: (Failure failure) => emit(
        state.copyWith(
          busy: OnboardSaleBusy.none,
          errorMessage: failure.message,
        ),
      ),
    );
  }

  /// Retient la place et passe à l'encaissement.
  ///
  /// La clé d'idempotence naît ici et ne change plus : une seconde
  /// pression sur le bouton, ou une reprise après coupure, retombe sur la
  /// même réservation côté serveur.
  Future<void> holdSeat() async {
    final OnboardStop? origin = state.origin;
    final OnboardStop? destination = state.destination;
    final OnboardFare? fare = state.fare;
    final List<OnboardTraveller> travellers = state.travellers;
    if (origin == null ||
        destination == null ||
        fare == null ||
        travellers.isEmpty ||
        travellers.length != state.seatCount) {
      return;
    }
    if (state.isBusy) return;

    if (fare.isExpired) {
      emit(
        state.copyWith(
          clearFare: true,
          errorMessage:
              'Le tarif a expiré. Redemandez-le avant de retenir la place.',
        ),
      );

      return;
    }

    final String key = _idempotencyKey ??= _newUuid();
    emit(state.copyWith(busy: OnboardSaleBusy.holding, clearError: true));

    final Result<OnboardHold> result = await _repository.hold(
      departureUuid: _departureUuid,
      fare: fare,
      originStopUuid: origin.uuid,
      destinationStopUuid: destination.uuid,
      travellers: travellers,
      idempotencyKey: key,
    );
    if (isClosed) return;

    await result.when(
      onSuccess: (OnboardHold hold) async {
        emit(
          state.copyWith(
            hold: hold,
            step: OnboardSaleStep.settlement,
            busy: OnboardSaleBusy.none,
          ),
        );
        await loadPaymentOptions();
      },
      onFailure: (Failure failure) async => emit(
        state.copyWith(
          busy: OnboardSaleBusy.none,
          errorMessage: failure.message,
        ),
      ),
    );
  }

  /// Demande au serveur ce qu'il accepte comme encaissement.
  ///
  /// Le terminal ne propose jamais un mode de son cru : la liste vient du
  /// serveur, et une liste vide est un refus parlant — rien n'est
  /// encaissable ici.
  Future<void> loadPaymentOptions() async {
    emit(state.copyWith(busy: OnboardSaleBusy.loading, clearError: true));

    final Result<List<OnboardPaymentOption>> result = await _repository
        .paymentOptions(_departureUuid);
    if (isClosed) return;

    result.when(
      onSuccess: (List<OnboardPaymentOption> options) => emit(
        state.copyWith(busy: OnboardSaleBusy.none, paymentOptions: options),
      ),
      onFailure: (Failure failure) => emit(
        state.copyWith(
          busy: OnboardSaleBusy.none,
          errorMessage: failure.message,
        ),
      ),
    );
  }

  /// Lance l'encaissement, puis attend la confirmation du serveur.
  Future<void> settle({
    required OnboardPaymentOption option,
    int? amountReceived,
    String? payerPhone,
    String? mobileMoneyNetwork,
    String? providerReference,
  }) async {
    final OnboardHold? hold = state.hold;
    final String? key = _idempotencyKey;
    if (hold == null || key == null || state.isBusy) return;

    emit(state.copyWith(busy: OnboardSaleBusy.settling, clearError: true));

    final Result<OnboardSettlement> result = await _repository.settle(
      departureUuid: _departureUuid,
      reservationUuid: hold.reservationUuid,
      option: option,
      idempotencyKey: key,
      amountReceived: amountReceived,
      payerPhone: payerPhone,
      mobileMoneyNetwork: mobileMoneyNetwork,
      providerReference: providerReference,
    );
    if (isClosed) return;

    await result.when(
      onSuccess: _applySettlement,
      onFailure: (Failure failure) async => emit(
        state.copyWith(
          busy: OnboardSaleBusy.none,
          errorMessage: failure.message,
        ),
      ),
    );
  }

  /// Reprend un encaissement interrompu, avec la même clé.
  Future<void> retrySettlement() async {
    final OnboardSettlement? settlement = state.settlement;
    final String? paymentUuid = settlement?.paymentUuid;
    if (paymentUuid == null) return;

    _settlementAttempts = 0;
    emit(state.copyWith(busy: OnboardSaleBusy.settling, clearError: true));
    await _checkSettlement(paymentUuid);
  }

  Future<void> _applySettlement(OnboardSettlement settlement) async {
    emit(state.copyWith(settlement: settlement));

    switch (settlement.status) {
      case OnboardSettlementStatus.confirmed:
        await _loadTicket();
      case OnboardSettlementStatus.failed:
        emit(
          state.copyWith(
            busy: OnboardSaleBusy.none,
            errorMessage:
                settlement.message ??
                'Encaissement refusé. Aucun billet n’a été émis.',
          ),
        );
      case OnboardSettlementStatus.pending:
        _schedulePoll(settlement);
    }
  }

  void _schedulePoll(OnboardSettlement settlement) {
    final String? paymentUuid = settlement.paymentUuid;
    if (paymentUuid == null) {
      // Attente annoncée sans rien à interroger : on s'arrête là plutôt
      // que de tourner dans le vide.
      emit(
        state.copyWith(
          busy: OnboardSaleBusy.none,
          errorMessage: 'Encaissement en attente, sans référence à vérifier.',
        ),
      );

      return;
    }

    if (_settlementAttempts >= _maxSettlementAttempts) {
      emit(
        state.copyWith(
          busy: OnboardSaleBusy.none,
          errorMessage:
              'Le paiement n’est toujours pas confirmé. '
              'Vérifiez auprès du voyageur, puis réessayez.',
        ),
      );

      return;
    }

    _settlementAttempts++;
    _settlementPoll?.cancel();
    _settlementPoll = Timer(
      Duration(seconds: settlement.pollingIntervalSeconds ?? 5),
      () => unawaited(_checkSettlement(paymentUuid)),
    );
  }

  Future<void> _checkSettlement(String paymentUuid) async {
    final Result<OnboardSettlement> result = await _repository.settlementStatus(
      departureUuid: _departureUuid,
      paymentUuid: paymentUuid,
    );
    if (isClosed) return;

    await result.when(
      onSuccess: _applySettlement,
      onFailure: (Failure failure) async {
        // Une vérification qui échoue ne condamne pas la vente : le
        // paiement peut très bien aboutir pendant que le réseau hoquette.
        // On continue d'interroger, sans jamais conclure à notre place.
        emit(state.copyWith(errorMessage: failure.message));
        _schedulePoll(
          state.settlement ??
              const OnboardSettlement(status: OnboardSettlementStatus.pending),
        );
      },
    );
  }

  /// Va chercher le billet, seule preuve que la vente a abouti.
  Future<void> _loadTicket() async {
    final OnboardHold? hold = state.hold;
    if (hold == null) return;

    final Result<List<OnboardTicket>> result = await _repository.tickets(
      departureUuid: _departureUuid,
      reservationUuid: hold.reservationUuid,
    );
    if (isClosed) return;

    result.when(
      onSuccess: (List<OnboardTicket> tickets) {
        if (tickets.isEmpty) {
          // Encaissement confirmé, billet pas encore émis : c'est une
          // attente normale, pas un échec. On reste sur l'encaissement.
          emit(
            state.copyWith(
              busy: OnboardSaleBusy.none,
              errorMessage:
                  'Paiement confirmé. Le billet arrive — '
                  'actualisez dans un instant.',
            ),
          );

          return;
        }
        emit(
          state.copyWith(
            busy: OnboardSaleBusy.none,
            tickets: tickets,
            step: OnboardSaleStep.issued,
            clearError: true,
          ),
        );
      },
      onFailure: (Failure failure) => emit(
        state.copyWith(
          busy: OnboardSaleBusy.none,
          errorMessage: failure.message,
        ),
      ),
    );
  }

  /// Revient en arrière d'une étape, sans rien perdre de ce qui est déjà
  /// acquis côté serveur.
  void back() {
    final OnboardSaleStep previous = switch (state.step) {
      OnboardSaleStep.seat => OnboardSaleStep.segment,
      OnboardSaleStep.traveller => OnboardSaleStep.seat,
      OnboardSaleStep.fare => OnboardSaleStep.traveller,
      // Depuis l'encaissement, la place est déjà retenue : revenir en
      // arrière reviendrait à la lâcher sans le dire. On reste.
      _ => state.step,
    };

    emit(state.copyWith(step: previous, clearError: true));
  }

  /// Nouvelle vente : nouvelle clé.
  void reset() {
    _settlementPoll?.cancel();
    _settlementAttempts = 0;
    _idempotencyKey = null;
    emit(const OnboardSaleState());
  }

  /// Traduit le code du serveur, en gardant le texte serveur quand il
  /// n'est pas connu : mieux vaut un message brut qu'un message faux.
  String _readableReason(String? reason) => switch (reason) {
    'not_assigned' => 'Ce départ ne vous est pas affecté.',
    'departure_arrived' => 'Le départ est arrivé : la vente à bord est fermée.',
    'departure_cancelled' => 'Ce départ a été annulé.',
    'sale_closed' => 'La vente à bord est fermée sur ce départ.',
    final String other => other,
    null => 'La vente à bord n’est pas ouverte sur ce départ.',
  };
}
