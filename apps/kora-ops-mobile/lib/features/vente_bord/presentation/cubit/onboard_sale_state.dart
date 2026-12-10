part of 'onboard_sale_cubit.dart';

/// Où en est la vente. L'ordre est celui du parcours.
enum OnboardSaleStep {
  /// Lecture de ce que le serveur autorise à vendre.
  opening,

  /// Le serveur refuse la vente sur ce départ — [OnboardSaleState.blockedReason]
  /// dit pourquoi.
  blocked,

  segment,
  seat,
  traveller,
  fare,
  settlement,

  /// Billet(s) émis et confirmé(s) par le serveur.
  issued,
}

/// Ce qu'une demande en cours empêche de faire.
enum OnboardSaleBusy { none, loading, holding, settling }

class OnboardSaleState extends Equatable {
  const OnboardSaleState({
    this.step = OnboardSaleStep.opening,
    this.busy = OnboardSaleBusy.none,
    this.window = const OnboardSaleWindow.closed(),
    this.seats = const <OnboardSeat>[],
    this.paymentOptions = const <OnboardPaymentOption>[],
    this.origin,
    this.destination,
    this.seatCount = 1,
    this.selectedSeatCodes = const <String>{},
    this.travellers = const <OnboardTraveller>[],
    this.fare,
    this.hold,
    this.settlement,
    this.tickets = const <OnboardTicket>[],
    this.errorMessage,
    this.blockedReason,
  });

  final OnboardSaleStep step;
  final OnboardSaleBusy busy;

  final OnboardSaleWindow window;
  final List<OnboardSeat> seats;
  final List<OnboardPaymentOption> paymentOptions;

  final OnboardStop? origin;
  final OnboardStop? destination;

  /// Nombre de places à vendre dans cette vente (un billet par place).
  final int seatCount;

  /// Les sièges retenus par le convoyeur, dans l'ordre de sélection.
  final Set<String> selectedSeatCodes;

  /// Un voyageur par siège retenu.
  final List<OnboardTraveller> travellers;

  final OnboardFare? fare;
  final OnboardHold? hold;
  final OnboardSettlement? settlement;

  /// Les billets émis — un par voyageur de la vente.
  final List<OnboardTicket> tickets;

  /// Dernière erreur à montrer. Effacée dès qu'une nouvelle demande part.
  final String? errorMessage;

  /// Raison pour laquelle le serveur refuse toute vente sur ce départ.
  final String? blockedReason;

  bool get isBusy => busy != OnboardSaleBusy.none;

  /// Le segment est complet et cohérent : on descend après être monté.
  bool get hasSegment =>
      origin != null && destination != null && destination!.order > origin!.order;

  /// Toutes les places demandées sont choisies.
  bool get hasAllSeats =>
      selectedSeatCodes.length == seatCount && seatCount > 0;

  /// **La seule porte vers l'écran du billet.**
  ///
  /// Un billet ne s'affiche que si le serveur a confirmé l'encaissement
  /// *et* renvoyé au moins un billet. Ni l'un ni l'autre seul ne suffit :
  /// un encaissement confirmé sans billet reste une attente, et un billet
  /// sans confirmation n'existe pas.
  bool get isSaleComplete =>
      (settlement?.isConfirmed ?? false) && tickets.isNotEmpty;

  OnboardSaleState copyWith({
    OnboardSaleStep? step,
    OnboardSaleBusy? busy,
    OnboardSaleWindow? window,
    List<OnboardSeat>? seats,
    List<OnboardPaymentOption>? paymentOptions,
    OnboardStop? origin,
    OnboardStop? destination,
    int? seatCount,
    Set<String>? selectedSeatCodes,
    List<OnboardTraveller>? travellers,
    OnboardFare? fare,
    OnboardHold? hold,
    OnboardSettlement? settlement,
    List<OnboardTicket>? tickets,
    String? errorMessage,
    String? blockedReason,
    bool clearError = false,
    bool clearDestination = false,
    bool clearSeats = false,
    bool clearFare = false,
  }) {
    return OnboardSaleState(
      step: step ?? this.step,
      busy: busy ?? this.busy,
      window: window ?? this.window,
      seats: seats ?? this.seats,
      paymentOptions: paymentOptions ?? this.paymentOptions,
      origin: origin ?? this.origin,
      destination: clearDestination ? null : (destination ?? this.destination),
      seatCount: seatCount ?? this.seatCount,
      selectedSeatCodes:
          clearSeats ? const <String>{} : (selectedSeatCodes ?? this.selectedSeatCodes),
      travellers: travellers ?? this.travellers,
      fare: clearFare ? null : (fare ?? this.fare),
      hold: hold ?? this.hold,
      settlement: settlement ?? this.settlement,
      tickets: tickets ?? this.tickets,
      errorMessage: clearError ? null : (errorMessage ?? this.errorMessage),
      blockedReason: blockedReason ?? this.blockedReason,
    );
  }

  @override
  List<Object?> get props => <Object?>[
        step,
        busy,
        window,
        seats,
        paymentOptions,
        origin,
        destination,
        seatCount,
        selectedSeatCodes,
        travellers,
        fare,
        hold,
        settlement,
        tickets,
        errorMessage,
        blockedReason,
      ];
}
