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

/// Le sens dont s'occupent les étapes « départ » et « place » : l'aller
/// d'abord, puis le retour sur un aller-retour.
enum GuichetLeg { outbound, inbound }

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
    this.leg = GuichetLeg.outbound,
    this.busy = GuichetSaleBusy.none,
    this.criteria = const GuichetSearchCriteria(),
    this.seatCount = 1,
    this.departures = const <GuichetDeparture>[],
    this.seats = const <SaleSeat>[],
    this.selectedSeatCodes = const <String>{},
    this.departure,
    this.returnDepartures = const <GuichetDeparture>[],
    this.returnSeats = const <SaleSeat>[],
    this.returnSelectedSeatCodes = const <String>{},
    this.returnDeparture,
    this.travellers = const <GuichetTraveller>[],
    this.outcome,
    this.booking,
    this.paymentOptions = const <GuichetPaymentOption>[],
    this.payment,
    this.hasSearched = false,
    this.errorMessage,
    this.counterMode = false,
    this.counterAccounts = const <CashAccount>[],
    this.counterCaisseOpen = false,
  });

  final GuichetSaleStep step;

  /// Sens affiché aux étapes départ et place.
  final GuichetLeg leg;

  final GuichetSaleBusy busy;

  final GuichetSearchCriteria criteria;

  /// Nombre de places à vendre en une fois (vente de groupe). Toujours ≥ 1.
  final int seatCount;

  final List<GuichetDeparture> departures;
  final List<SaleSeat> seats;
  final Set<String> selectedSeatCodes;

  /// Le départ choisi dans la liste. `null` tant qu'on n'a pas choisi.
  final GuichetDeparture? departure;

  /// Retour d'un aller-retour : départs trouvés, plan de salle, places
  /// choisies et départ retenu. Vides sur un aller simple.
  final List<GuichetDeparture> returnDepartures;
  final List<SaleSeat> returnSeats;
  final Set<String> returnSelectedSeatCodes;
  final GuichetDeparture? returnDeparture;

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

  /// Encaissement au comptoir dans la caisse du convoyeur (espèces ou
  /// Mobile Money sur un compte de l'agence), au lieu du paiement validé
  /// sur le téléphone du payeur.
  final bool counterMode;

  /// Comptes Mobile Money de la caisse ouverte, où le client peut payer.
  final List<CashAccount> counterAccounts;

  /// La caisse du jour est ouverte : on peut encaisser au comptoir.
  final bool counterCaisseOpen;

  final String? errorMessage;

  bool get isBusy => busy != GuichetSaleBusy.none;

  /// Toutes les places demandées sont choisies (aller).
  bool get hasAllSeats => selectedSeatCodes.length == seatCount;

  bool get isRoundTrip => criteria.roundTrip;

  bool get onReturn => leg == GuichetLeg.inbound;

  /// Ce que montrent les étapes départ et place, selon le sens en cours.
  List<GuichetDeparture> get legDepartures =>
      onReturn ? returnDepartures : departures;
  List<SaleSeat> get legSeats => onReturn ? returnSeats : seats;
  Set<String> get legSelectedSeatCodes =>
      onReturn ? returnSelectedSeatCodes : selectedSeatCodes;
  GuichetDeparture? get legDeparture => onReturn ? returnDeparture : departure;
  bool get legHasAllSeats => legSelectedSeatCodes.length == seatCount;

  /// Les places du retour, dans l'ordre où elles ont été choisies : le
  /// voyageur d'indice `i` prend la i-ième, comme à l'aller.
  List<String> get returnSeatCodes => returnSelectedSeatCodes.toList();

  GuichetSaleState copyWith({
    GuichetSaleStep? step,
    GuichetLeg? leg,
    GuichetSaleBusy? busy,
    GuichetSearchCriteria? criteria,
    int? seatCount,
    List<GuichetDeparture>? departures,
    List<SaleSeat>? seats,
    Set<String>? selectedSeatCodes,
    GuichetDeparture? departure,
    List<GuichetDeparture>? returnDepartures,
    List<SaleSeat>? returnSeats,
    Set<String>? returnSelectedSeatCodes,
    GuichetDeparture? returnDeparture,
    List<GuichetTraveller>? travellers,
    GuichetSaleOutcome? outcome,
    GuichetBooking? booking,
    List<GuichetPaymentOption>? paymentOptions,
    GuichetPayment? payment,
    bool? hasSearched,
    String? errorMessage,
    bool? counterMode,
    List<CashAccount>? counterAccounts,
    bool? counterCaisseOpen,
    bool clearError = false,
    bool clearDeparture = false,
    bool clearReturnDeparture = false,
    bool clearBooking = false,
    bool clearPayment = false,
  }) {
    return GuichetSaleState(
      step: step ?? this.step,
      leg: leg ?? this.leg,
      busy: busy ?? this.busy,
      criteria: criteria ?? this.criteria,
      seatCount: seatCount ?? this.seatCount,
      departures: departures ?? this.departures,
      seats: seats ?? this.seats,
      selectedSeatCodes: selectedSeatCodes ?? this.selectedSeatCodes,
      departure: clearDeparture ? null : (departure ?? this.departure),
      returnDepartures: returnDepartures ?? this.returnDepartures,
      returnSeats: returnSeats ?? this.returnSeats,
      returnSelectedSeatCodes:
          returnSelectedSeatCodes ?? this.returnSelectedSeatCodes,
      returnDeparture: clearReturnDeparture
          ? null
          : (returnDeparture ?? this.returnDeparture),
      travellers: travellers ?? this.travellers,
      outcome: outcome ?? this.outcome,
      booking: clearBooking ? null : (booking ?? this.booking),
      paymentOptions: paymentOptions ?? this.paymentOptions,
      payment: clearPayment ? null : (payment ?? this.payment),
      hasSearched: hasSearched ?? this.hasSearched,
      counterMode: counterMode ?? this.counterMode,
      counterAccounts: counterAccounts ?? this.counterAccounts,
      counterCaisseOpen: counterCaisseOpen ?? this.counterCaisseOpen,
      errorMessage: clearError ? null : (errorMessage ?? this.errorMessage),
    );
  }

  @override
  List<Object?> get props => <Object?>[
    step,
    leg,
    busy,
    criteria,
    seatCount,
    departures,
    seats,
    selectedSeatCodes,
    departure,
    returnDepartures,
    returnSeats,
    returnSelectedSeatCodes,
    returnDeparture,
    travellers,
    outcome,
    booking,
    paymentOptions,
    payment,
    hasSearched,
    errorMessage,
    counterMode,
    counterAccounts,
    counterCaisseOpen,
  ];
}
