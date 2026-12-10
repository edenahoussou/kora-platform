import 'package:equatable/equatable.dart';
import 'package:flutter_bloc/flutter_bloc.dart';

import '../../../../core/errors/failures.dart';
import '../../../../core/result/result.dart';
import '../../../vente_bord/domain/entities/onboard_seat.dart';
import '../../domain/entities/guichet_catalog.dart';
import '../../domain/entities/guichet_sale_outcome.dart';
import '../../domain/entities/guichet_traveller.dart';
import '../../domain/repositories/guichet_sale_repository.dart';

part 'guichet_sale_state.dart';

/// Orchestre la vente guichet **à partir du trajet déjà composé à
/// l'accueil** : le convoyeur a choisi villes, date et nombre de voyageurs
/// sur la card d'accueil ; ce cubit déroule la suite — départs, détail,
/// place(s), puis (incréments suivants) voyageur, tarif et paiement.
///
/// Comme pour la vente à bord, **rien n'est acquis sans le serveur** :
/// départs, places et prix viennent de lui.
class GuichetSaleCubit extends Cubit<GuichetSaleState> {
  GuichetSaleCubit(
    this._repository, {
    GuichetSearchCriteria criteria = const GuichetSearchCriteria(),
    int seatCount = 1,
  }) : super(GuichetSaleState(
          criteria: criteria,
          seatCount: seatCount < 1 ? 1 : seatCount,
        ));

  final GuichetSaleRepository _repository;

  /// Première chose à l'ouverture : chercher les départs du trajet composé.
  Future<void> open() async {
    if (state.criteria.isComplete) {
      await searchDepartures();
    }
  }

  /// Lance (ou relance) la recherche des départs pour le trajet composé.
  Future<void> searchDepartures() async {
    if (!state.criteria.isComplete || state.isBusy) return;

    emit(state.copyWith(
      step: GuichetSaleStep.departures,
      busy: GuichetSaleBusy.searching,
      hasSearched: true,
      departures: <GuichetDeparture>[],
      clearDeparture: true,
      clearError: true,
    ));

    final Result<List<GuichetDeparture>> result =
        await _repository.searchDepartures(state.criteria);
    if (isClosed) return;

    result.when(
      onSuccess: (List<GuichetDeparture> departures) => emit(state.copyWith(
        busy: GuichetSaleBusy.none,
        departures: departures,
      )),
      onFailure: (Failure failure) => emit(state.copyWith(
        busy: GuichetSaleBusy.none,
        errorMessage: failure.message,
      )),
    );
  }

  /// Choisit un départ et montre son **détail** (avant le siège).
  void chooseDeparture(GuichetDeparture departure) {
    if (departure.isSoldOut) return;

    emit(state.copyWith(
      departure: departure,
      step: GuichetSaleStep.detail,
      selectedSeatCodes: <String>{},
      clearError: true,
    ));
  }

  /// Passe du détail au plan de salle et charge les places.
  Future<void> loadSeats() async {
    final GuichetDeparture? departure = state.departure;
    if (departure == null) return;

    emit(state.copyWith(
      step: GuichetSaleStep.seat,
      busy: GuichetSaleBusy.loadingSeats,
      seats: <OnboardSeat>[],
      selectedSeatCodes: <String>{},
      clearError: true,
    ));

    final Result<List<OnboardSeat>> result =
        await _repository.seats(departure);
    if (isClosed) return;

    result.when(
      onSuccess: (List<OnboardSeat> seats) => emit(state.copyWith(
        busy: GuichetSaleBusy.none,
        seats: seats,
      )),
      onFailure: (Failure failure) => emit(state.copyWith(
        busy: GuichetSaleBusy.none,
        errorMessage: failure.message,
      )),
    );
  }

  /// Ajoute ou retire un siège, sans dépasser le nombre de voyageurs.
  void toggleSeat(String seatCode) {
    final Set<String> next = Set<String>.of(state.selectedSeatCodes);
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
    emit(state.copyWith(selectedSeatCodes: next, clearError: true));
  }

  /// Place(s) choisie(s) → saisie de l'identité des voyageurs.
  void toTraveller() {
    if (!state.hasAllSeats) return;
    emit(state.copyWith(
      step: GuichetSaleStep.traveller,
      clearError: true,
    ));
  }

  /// L'identité saisie (un voyageur par siège) est validée → tarif.
  void submitTravellers(List<GuichetTraveller> travellers) {
    if (travellers.length != state.seatCount) return;
    emit(state.copyWith(
      travellers: travellers,
      step: GuichetSaleStep.fare,
      clearError: true,
    ));
  }

  /// Conclut : **réserver** (tenue) ou **vendre** (encaissement). Le serveur
  /// émet la référence et fige le montant ; on passe au billet au retour.
  Future<void> settle(GuichetSaleKind kind) async {
    final GuichetDeparture? departure = state.departure;
    if (departure == null || state.travellers.isEmpty || state.isBusy) return;

    emit(state.copyWith(
      busy: GuichetSaleBusy.settling,
      step: GuichetSaleStep.settlement,
      clearError: true,
    ));

    final Result<GuichetSaleOutcome> result = await _repository.settle(
      departure: departure,
      travellers: state.travellers,
      kind: kind,
    );
    if (isClosed) return;

    result.when(
      onSuccess: (GuichetSaleOutcome outcome) => emit(state.copyWith(
        busy: GuichetSaleBusy.none,
        outcome: outcome,
        step: GuichetSaleStep.issued,
      )),
      onFailure: (Failure failure) => emit(state.copyWith(
        busy: GuichetSaleBusy.none,
        // On reste au tarif pour réessayer réserver / vendre.
        step: GuichetSaleStep.fare,
        errorMessage: failure.message,
      )),
    );
  }

  /// Revient d'une étape, sans rien perdre d'acquis.
  void back() {
    final GuichetSaleStep previous = switch (state.step) {
      GuichetSaleStep.detail => GuichetSaleStep.departures,
      GuichetSaleStep.seat => GuichetSaleStep.detail,
      GuichetSaleStep.traveller => GuichetSaleStep.seat,
      GuichetSaleStep.fare => GuichetSaleStep.traveller,
      _ => state.step,
    };
    emit(state.copyWith(step: previous, clearError: true));
  }
}
