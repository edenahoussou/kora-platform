import 'dart:async';

import 'package:equatable/equatable.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:uuid/uuid.dart';

import '../../../../core/errors/failures.dart';
import '../../../../core/result/result.dart';
import '../../domain/entities/guichet_catalog.dart';
import '../../domain/entities/guichet_payment.dart';
import '../../domain/entities/guichet_sale_outcome.dart';
import '../../domain/entities/guichet_traveller.dart';
import '../../domain/entities/sale_seat.dart';
import '../../domain/repositories/guichet_sale_repository.dart';

part 'guichet_sale_state.dart';

/// Orchestre la vente guichet **à partir du trajet déjà composé à
/// l'accueil** : le convoyeur a choisi villes, date et nombre de voyageurs
/// sur la card d'accueil ; ce cubit déroule la suite, comme la vente
/// guichet web : départ, place(s), voyageurs, paiement, billets. Sur un
/// aller-retour, départ et place se choisissent deux fois — l'aller, puis
/// le retour — avant une seule saisie des voyageurs et un seul paiement.
///
/// **Rien n'est acquis sans le serveur** :
/// départs, places et prix viennent de lui.
class GuichetSaleCubit extends Cubit<GuichetSaleState> {
  GuichetSaleCubit(
    this._repository, {
    GuichetSearchCriteria criteria = const GuichetSearchCriteria(),
    int seatCount = 1,
    String Function()? newUuid,
    Duration? pollInterval,
  }) : _newUuid = newUuid ?? (() => const Uuid().v4()),
       _pollInterval = pollInterval,
       super(
         GuichetSaleState(
           criteria: criteria,
           seatCount: seatCount < 1 ? 1 : seatCount,
         ),
       );

  final GuichetSaleRepository _repository;
  final String Function() _newUuid;

  /// Pour les tests : impose l'intervalle de relecture du paiement.
  final Duration? _pollInterval;

  /// Clé d'idempotence de la réservation : gardée tant que les places et
  /// les voyageurs ne changent pas, pour qu'un nouvel essai après une
  /// coupure retombe sur la même réservation.
  String? _bookingKey;

  /// Clé d'idempotence du paiement en cours ; renouvelée après un échec,
  /// pour qu'un nouvel essai ouvre une nouvelle demande.
  String? _paymentKey;

  Timer? _poll;
  int _pollAttempts = 0;

  /// Au-delà, on cesse de relire tout seul : le convoyeur relance à la
  /// main (« Vérifier maintenant »).
  static const int _maxPollAttempts = 36;

  @override
  Future<void> close() {
    _poll?.cancel();

    return super.close();
  }

  /// Première chose à l'ouverture : chercher les départs du trajet composé.
  Future<void> open() async {
    if (state.criteria.isComplete) {
      await searchDepartures();
    }
  }

  /// Lance (ou relance) la recherche des départs pour le trajet composé.
  Future<void> searchDepartures() async {
    if (!state.criteria.isComplete || state.isBusy) return;

    emit(
      state.copyWith(
        step: GuichetSaleStep.departures,
        leg: GuichetLeg.outbound,
        busy: GuichetSaleBusy.searching,
        hasSearched: true,
        departures: <GuichetDeparture>[],
        returnDepartures: <GuichetDeparture>[],
        clearDeparture: true,
        clearReturnDeparture: true,
        clearError: true,
      ),
    );

    final Result<GuichetDepartureSearch> result = await _repository
        .searchDepartures(state.criteria, passengers: state.seatCount);
    if (isClosed) return;

    result.when(
      onSuccess: (GuichetDepartureSearch found) => emit(
        state.copyWith(
          busy: GuichetSaleBusy.none,
          departures: found.outbound,
          returnDepartures: found.inbound,
        ),
      ),
      onFailure: (Failure failure) => emit(
        state.copyWith(
          busy: GuichetSaleBusy.none,
          errorMessage: failure.message,
        ),
      ),
    );
  }

  /// Choisit un départ (de l'aller ou du retour, selon l'étape) et ouvre
  /// directement son plan de salle.
  Future<void> chooseDeparture(GuichetDeparture departure) async {
    if (departure.isSoldOut) return;

    // Autre départ, autres places : la réservation sera nouvelle.
    _bookingKey = null;
    emit(
      state.onReturn
          ? state.copyWith(
              returnDeparture: departure,
              returnSelectedSeatCodes: <String>{},
              clearError: true,
            )
          : state.copyWith(
              departure: departure,
              selectedSeatCodes: <String>{},
              clearError: true,
            ),
    );
    await loadSeats();
  }

  /// Ouvre le plan de salle du départ choisi (sens en cours) et charge les
  /// places.
  Future<void> loadSeats() async {
    final GuichetDeparture? departure = state.legDeparture;
    if (departure == null) return;
    final bool onReturn = state.onReturn;

    emit(
      onReturn
          ? state.copyWith(
              step: GuichetSaleStep.seat,
              busy: GuichetSaleBusy.loadingSeats,
              returnSeats: <SaleSeat>[],
              returnSelectedSeatCodes: <String>{},
              clearError: true,
            )
          : state.copyWith(
              step: GuichetSaleStep.seat,
              busy: GuichetSaleBusy.loadingSeats,
              seats: <SaleSeat>[],
              selectedSeatCodes: <String>{},
              clearError: true,
            ),
    );

    final Result<List<SaleSeat>> result = await _repository.seats(departure);
    if (isClosed) return;

    result.when(
      onSuccess: (List<SaleSeat> seats) => emit(
        onReturn
            ? state.copyWith(busy: GuichetSaleBusy.none, returnSeats: seats)
            : state.copyWith(busy: GuichetSaleBusy.none, seats: seats),
      ),
      onFailure: (Failure failure) => emit(
        state.copyWith(
          busy: GuichetSaleBusy.none,
          errorMessage: failure.message,
        ),
      ),
    );
  }

  /// Ajoute ou retire un siège (sens en cours), sans dépasser le nombre de
  /// voyageurs.
  void toggleSeat(String seatCode) {
    final Set<String> next = Set<String>.of(state.legSelectedSeatCodes);
    if (next.contains(seatCode)) {
      next.remove(seatCode);
    } else if (next.length >= state.seatCount) {
      if (state.seatCount == 1) {
        next
          ..clear()
          ..add(seatCode);
      } else {
        return;
      }
    } else {
      next.add(seatCode);
    }
    if (state.onReturn) {
      // Les places du retour ne passent pas par les voyageurs : leur
      // changement doit, à lui seul, donner une nouvelle réservation.
      _bookingKey = null;
      emit(state.copyWith(returnSelectedSeatCodes: next, clearError: true));
    } else {
      emit(state.copyWith(selectedSeatCodes: next, clearError: true));
    }
  }

  /// Place(s) choisie(s) → sur l'aller d'un aller-retour, choix du départ
  /// retour ; sinon, saisie de l'identité des voyageurs.
  void toTraveller() {
    if (!state.legHasAllSeats) return;
    if (state.isRoundTrip && !state.onReturn) {
      emit(
        state.copyWith(
          step: GuichetSaleStep.departures,
          leg: GuichetLeg.inbound,
          clearError: true,
        ),
      );

      return;
    }
    emit(state.copyWith(step: GuichetSaleStep.traveller, clearError: true));
  }

  /// L'identité saisie (un voyageur par siège) est validée : le serveur
  /// fige le prix, retient les places et enregistre les voyageurs, puis
  /// on passe au paiement. Rien n'est annoncé tant qu'il n'a pas répondu.
  Future<void> submitTravellers(List<GuichetTraveller> travellers) async {
    final GuichetDeparture? departure = state.departure;
    if (departure == null || state.isBusy) return;
    if (travellers.length != state.seatCount) return;
    final GuichetDeparture? returnDeparture = state.isRoundTrip
        ? state.returnDeparture
        : null;
    if (state.isRoundTrip &&
        (returnDeparture == null ||
            state.returnSelectedSeatCodes.length != state.seatCount)) {
      return;
    }

    // Voyageurs modifiés : nouvelle réservation. Les mêmes, renvoyés après
    // une coupure : même clé, donc même réservation côté serveur.
    if (travellers.length != state.travellers.length ||
        !_sameTravellers(travellers, state.travellers)) {
      _bookingKey = null;
    }
    emit(
      state.copyWith(
        travellers: travellers,
        busy: GuichetSaleBusy.booking,
        clearBooking: true,
        clearPayment: true,
        clearError: true,
      ),
    );

    final String key = _bookingKey ??= _newUuid();
    final Result<GuichetBooking> result = await _repository.book(
      departure: departure,
      travellers: travellers,
      idempotencyKey: key,
      returnDeparture: returnDeparture,
      returnSeatCodes: returnDeparture == null
          ? const <String>[]
          : state.returnSeatCodes,
    );
    if (isClosed) return;

    final GuichetBooking? booking = result.when<GuichetBooking?>(
      onSuccess: (GuichetBooking value) => value,
      onFailure: (Failure failure) {
        // On reste sur la saisie pour corriger ou réessayer.
        emit(
          state.copyWith(
            busy: GuichetSaleBusy.none,
            errorMessage: failure.message,
          ),
        );

        return null;
      },
    );
    if (booking == null) return;

    _paymentKey = null;
    emit(state.copyWith(booking: booking));
    await loadPaymentOptions();
  }

  static bool _sameTravellers(
    List<GuichetTraveller> a,
    List<GuichetTraveller> b,
  ) {
    for (int i = 0; i < a.length; i++) {
      if (a[i] != b[i]) return false;
    }

    return true;
  }

  /// Charge les moyens d'encaissement et passe à l'écran de paiement.
  Future<void> loadPaymentOptions() async {
    emit(
      state.copyWith(
        busy: GuichetSaleBusy.settling,
        step: GuichetSaleStep.settlement,
        clearError: true,
      ),
    );

    final Result<List<GuichetPaymentOption>> result = await _repository
        .paymentOptions();
    if (isClosed) return;

    result.when(
      onSuccess: (List<GuichetPaymentOption> options) => emit(
        state.copyWith(
          busy: GuichetSaleBusy.none,
          paymentOptions: options,
          errorMessage: options.isEmpty
              ? 'Aucun paiement Mobile Money n’est disponible pour le moment.'
              : null,
        ),
      ),
      onFailure: (Failure failure) => emit(
        state.copyWith(
          busy: GuichetSaleBusy.none,
          errorMessage: failure.message,
        ),
      ),
    );
  }

  /// Envoie la demande de paiement sur le téléphone du payeur, puis attend
  /// la confirmation du serveur.
  Future<void> pay({
    required GuichetPaymentOption option,
    required String phone,
    String? network,
  }) async {
    final GuichetBooking? booking = state.booking;
    if (booking == null || state.isBusy) return;
    if (state.payment?.isPending ?? false) return;

    _poll?.cancel();
    emit(
      state.copyWith(
        busy: GuichetSaleBusy.paying,
        clearError: true,
        clearPayment: true,
      ),
    );

    final String key = _paymentKey ??= _newUuid();
    final Result<GuichetPayment> result = await _repository.pay(
      reservationUuid: booking.reservationUuid,
      option: option,
      phone: phone,
      network: network,
      idempotencyKey: key,
    );
    if (isClosed) return;

    result.when(
      onSuccess: _applyPayment,
      onFailure: (Failure failure) => emit(
        state.copyWith(
          busy: GuichetSaleBusy.none,
          errorMessage: failure.message,
        ),
      ),
    );
  }

  /// Relit tout de suite l'état du paiement (le serveur interroge le
  /// prestataire).
  Future<void> checkPayment() async {
    final GuichetPayment? payment = state.payment;
    if (payment == null || state.isBusy) return;

    _poll?.cancel();
    _pollAttempts = 0;
    emit(state.copyWith(busy: GuichetSaleBusy.paying, clearError: true));
    await _verify(payment.uuid);
  }

  Future<void> _verify(String paymentUuid) async {
    final Result<GuichetPayment> result = await _repository.verifyPayment(
      paymentUuid,
    );
    if (isClosed) return;

    result.when(
      onSuccess: _applyPayment,
      // Une relecture qui échoue n'est pas un paiement qui échoue : le
      // réseau peut tomber pendant que le payeur compose son code.
      onFailure: (Failure failure) {
        emit(state.copyWith(busy: GuichetSaleBusy.none));
        _schedulePoll();
      },
    );
  }

  void _applyPayment(GuichetPayment payment) {
    final GuichetBooking? booking = state.booking;

    if (payment.isConfirmed && booking != null) {
      _poll?.cancel();
      emit(
        state.copyWith(
          busy: GuichetSaleBusy.none,
          payment: payment,
          step: GuichetSaleStep.issued,
          outcome: _outcomeOf(booking),
        ),
      );
      _ticketAttempts = 0;
      unawaited(loadTickets());

      return;
    }

    if (payment.isFailed) {
      _poll?.cancel();
      // Une nouvelle tentative ouvrira une nouvelle demande.
      _paymentKey = null;
      emit(
        state.copyWith(
          busy: GuichetSaleBusy.none,
          clearPayment: true,
          errorMessage:
              payment.message ??
              'Le paiement n’a pas abouti. Vous pouvez réessayer.',
        ),
      );

      return;
    }

    emit(state.copyWith(busy: GuichetSaleBusy.none, payment: payment));
    _pollAttempts = 0;
    _schedulePoll();
  }

  void _schedulePoll() {
    final GuichetPayment? payment = state.payment;
    if (payment == null || !payment.isPending) return;
    if (_pollAttempts >= _maxPollAttempts) return;

    _pollAttempts++;
    _poll?.cancel();
    _poll = Timer(
      _pollInterval ?? Duration(seconds: payment.pollingIntervalSeconds ?? 10),
      () {
        if (isClosed || state.isBusy) return;
        _verify(payment.uuid);
      },
    );
  }

  /// Lit les billets émis. L'émission suit le paiement de quelques
  /// secondes : tant que la liste est vide, on relit un peu plus tard, puis
  /// on laisse le convoyeur relancer à la main.
  Future<void> loadTickets() async {
    final GuichetSaleOutcome? outcome = state.outcome;
    if (outcome == null || state.isBusy) return;

    _poll?.cancel();
    emit(
      state.copyWith(busy: GuichetSaleBusy.loadingTickets, clearError: true),
    );

    final Result<List<GuichetTicket>> result = await _repository.tickets(
      outcome.reservationUuid,
    );
    if (isClosed) return;

    result.when(
      onSuccess: (List<GuichetTicket> tickets) {
        emit(
          state.copyWith(
            busy: GuichetSaleBusy.none,
            outcome: outcome.withTickets(tickets),
          ),
        );
        if (tickets.isEmpty) _scheduleTicketRetry();
      },
      onFailure: (Failure failure) {
        emit(
          state.copyWith(
            busy: GuichetSaleBusy.none,
            errorMessage: failure.message,
          ),
        );
        _scheduleTicketRetry();
      },
    );
  }

  int _ticketAttempts = 0;
  static const int _maxTicketAttempts = 5;

  void _scheduleTicketRetry() {
    if (_ticketAttempts >= _maxTicketAttempts) return;
    _ticketAttempts++;
    _poll?.cancel();
    _poll = Timer(_pollInterval ?? const Duration(seconds: 3), () {
      if (isClosed || state.isBusy) return;
      loadTickets();
    });
  }

  /// Le convoyeur relance la lecture des billets (« Actualiser »).
  Future<void> retryTickets() {
    _ticketAttempts = 0;

    return loadTickets();
  }

  /// « Nouvelle vente » : même trajet composé, on repart de la liste des
  /// départs, sans rien garder de la vente terminée.
  Future<void> restart() async {
    _poll?.cancel();
    _bookingKey = null;
    _paymentKey = null;
    emit(
      GuichetSaleState(criteria: state.criteria, seatCount: state.seatCount),
    );
    await searchDepartures();
  }

  GuichetSaleOutcome _outcomeOf(GuichetBooking booking) {
    final GuichetDeparture departure = state.departure!;

    return GuichetSaleOutcome(
      reservationUuid: booking.reservationUuid,
      reference: booking.reference,
      totalAmount: booking.totalAmount,
      currency: booking.currency,
      // Sur un aller-retour, la réservation liste les sièges des deux
      // sens : l'aller se relit chez les voyageurs.
      seatCodes: booking.seatCodes.isNotEmpty && !state.isRoundTrip
          ? booking.seatCodes
          : state.travellers.map((GuichetTraveller t) => t.seatCode).toList(),
      lineLabel: departure.lineLabel,
      departsAt: departure.departsAt,
      issuedAt: DateTime.now(),
      returnLineLabel: state.isRoundTrip
          ? state.returnDeparture?.lineLabel
          : null,
      returnDepartsAt: state.isRoundTrip
          ? state.returnDeparture?.departsAt
          : null,
      returnSeatCodes: state.isRoundTrip
          ? state.returnSeatCodes
          : const <String>[],
    );
  }

  /// Revient d'une étape, sans rien perdre d'acquis. Depuis le paiement,
  /// on peut revenir corriger les voyageurs tant qu'aucune demande n'est
  /// partie vers le téléphone du payeur. Sur un aller-retour, le retour
  /// ramène au plan de salle de l'aller.
  void back() {
    if (state.isBusy) return;
    final ({GuichetSaleStep step, GuichetLeg leg}) previous =
        switch (state.step) {
          GuichetSaleStep.seat => (
            step: GuichetSaleStep.departures,
            leg: state.leg,
          ),
          GuichetSaleStep.departures when state.onReturn => (
            step: GuichetSaleStep.seat,
            leg: GuichetLeg.outbound,
          ),
          GuichetSaleStep.traveller => (
            step: GuichetSaleStep.seat,
            leg: state.isRoundTrip ? GuichetLeg.inbound : GuichetLeg.outbound,
          ),
          GuichetSaleStep.settlement
              when !(state.payment?.isPending ?? false) =>
            (step: GuichetSaleStep.traveller, leg: state.leg),
          _ => (step: state.step, leg: state.leg),
        };
    emit(
      state.copyWith(
        step: previous.step,
        leg: previous.leg,
        clearError: true,
      ),
    );
  }
}
