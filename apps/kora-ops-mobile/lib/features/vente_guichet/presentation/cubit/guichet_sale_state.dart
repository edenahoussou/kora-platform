part of 'guichet_sale_cubit.dart';

/// Où en est la vente guichet — les cinq étapes de la vente guichet web :
/// trajet, places, voyageurs, paiement, billets.
enum GuichetSaleStep {
  /// Liste des départs trouvés pour ce trajet (composé à l'accueil).
  departures,

  /// Plan de salle du départ choisi.
  seat,

  /// Identité des voyageurs, un par place.
  traveller,

  /// Encaissement de la réservation créée par le serveur.
  settlement,

  /// Paiement confirmé : les billets émis.
  issued,
}

/// Ce qu'une demande en cours empêche de faire.
enum GuichetSaleBusy {
  none,
  searching,
  loadingSeats,

  /// Réservation des places et enregistrement des voyageurs.
  booking,

  /// Lecture des moyens de paiement.
  settling,
  paying,

  /// Lecture des billets émis après le paiement.
  loadingTickets,
}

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
    this.booking,
    this.paymentOptions = const <GuichetPaymentOption>[],
    this.payment,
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

  /// La réservation créée par le serveur (places retenues, voyageurs
  /// enregistrés). Son montant fait foi pour l'encaissement.
  final GuichetBooking? booking;

  /// Les moyens d'encaissement proposés par le serveur.
  final List<GuichetPaymentOption> paymentOptions;

  /// Le paiement en cours, tel que le serveur le décrit.
  final GuichetPayment? payment;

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
    GuichetBooking? booking,
    List<GuichetPaymentOption>? paymentOptions,
    GuichetPayment? payment,
    bool? hasSearched,
    String? errorMessage,
    bool clearError = false,
    bool clearDeparture = false,
    bool clearBooking = false,
    bool clearPayment = false,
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
      booking: clearBooking ? null : (booking ?? this.booking),
      paymentOptions: paymentOptions ?? this.paymentOptions,
      payment: clearPayment ? null : (payment ?? this.payment),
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
    booking,
    paymentOptions,
    payment,
    hasSearched,
    errorMessage,
  ];
}
