part of 'guichet_sale_cubit.dart';

/// Où en est la vente guichet. L'ordre est celui du parcours.
enum GuichetSaleStep {
  /// Liste des départs trouvés pour ce trajet (composé à l'accueil).
  departures,

  /// Détail du départ choisi, avant le choix du siège — comme l'app
  /// passager, qui montre le voyage avant de choisir sa place.
  detail,

  /// Plan de salle du départ choisi.
  seat,

  // Étapes suivantes (voyageur, tarif, encaissement, billet) : incréments
  // à venir. Déclarées ici pour que le parcours ait sa colonne vertébrale
  // dès maintenant.
  traveller,
  fare,
  settlement,
  issued,
}

/// Ce qu'une demande en cours empêche de faire.
enum GuichetSaleBusy { none, searching, loadingSeats, settling }

class GuichetSaleState extends Equatable {
  const GuichetSaleState({
    this.step = GuichetSaleStep.departures,
    this.busy = GuichetSaleBusy.none,
    this.criteria = const GuichetSearchCriteria(),
    this.seatCount = 1,
    this.departures = const <GuichetDeparture>[],
    this.seats = const <OnboardSeat>[],
    this.selectedSeatCodes = const <String>{},
    this.departure,
    this.travellers = const <GuichetTraveller>[],
    this.outcome,
    this.hasSearched = false,
    this.errorMessage,
  });

  final GuichetSaleStep step;
  final GuichetSaleBusy busy;

  final GuichetSearchCriteria criteria;

  /// Nombre de places à vendre en une fois (vente de groupe). Toujours ≥ 1.
  final int seatCount;

  final List<GuichetDeparture> departures;
  final List<OnboardSeat> seats;
  final Set<String> selectedSeatCodes;

  /// Le départ choisi dans la liste. `null` tant qu'on n'a pas choisi.
  final GuichetDeparture? departure;

  /// L'identité saisie, un voyageur par siège choisi.
  final List<GuichetTraveller> travellers;

  /// Le résultat de l'opération (réservation ou vente), une fois conclue.
  final GuichetSaleOutcome? outcome;

  /// Une recherche a déjà été lancée — distingue « pas encore cherché »
  /// de « cherché, aucun départ ».
  final bool hasSearched;

  final String? errorMessage;

  bool get isBusy => busy != GuichetSaleBusy.none;

  /// Toutes les places demandées sont choisies.
  bool get hasAllSeats => selectedSeatCodes.length == seatCount;

  GuichetSaleState copyWith({
    GuichetSaleStep? step,
    GuichetSaleBusy? busy,
    GuichetSearchCriteria? criteria,
    int? seatCount,
    List<GuichetDeparture>? departures,
    List<OnboardSeat>? seats,
    Set<String>? selectedSeatCodes,
    GuichetDeparture? departure,
    List<GuichetTraveller>? travellers,
    GuichetSaleOutcome? outcome,
    bool? hasSearched,
    String? errorMessage,
    bool clearError = false,
    bool clearDeparture = false,
  }) {
    return GuichetSaleState(
      step: step ?? this.step,
      busy: busy ?? this.busy,
      criteria: criteria ?? this.criteria,
      seatCount: seatCount ?? this.seatCount,
      departures: departures ?? this.departures,
      seats: seats ?? this.seats,
      selectedSeatCodes: selectedSeatCodes ?? this.selectedSeatCodes,
      departure: clearDeparture ? null : (departure ?? this.departure),
      travellers: travellers ?? this.travellers,
      outcome: outcome ?? this.outcome,
      hasSearched: hasSearched ?? this.hasSearched,
      errorMessage: clearError ? null : (errorMessage ?? this.errorMessage),
    );
  }

  @override
  List<Object?> get props => <Object?>[
        step,
        busy,
        criteria,
        seatCount,
        departures,
        seats,
        selectedSeatCodes,
        departure,
        travellers,
        outcome,
        hasSearched,
        errorMessage,
      ];
}
