import 'package:equatable/equatable.dart';

/// Un arrêt du départ, vu sous l'angle de la vente à bord.
///
/// [boardable] et [served] viennent du serveur et de lui seul : le
/// terminal ne sait pas où le bus est réellement passé. Un arrêt déjà
/// desservi ne peut plus servir de montée, et le terminus ne le peut
/// jamais — on n'y monte pas.
class OnboardStop extends Equatable {
  const OnboardStop({
    required this.uuid,
    required this.name,
    required this.order,
    required this.boardable,
    required this.served,
    this.city,
  });

  final String uuid;
  final String name;
  final int order;

  /// Le voyageur peut-il monter ici ?
  final bool boardable;

  /// Le bus y est-il déjà passé ?
  final bool served;

  final String? city;

  @override
  List<Object?> get props => <Object?>[
        uuid,
        name,
        order,
        boardable,
        served,
        city,
      ];
}

/// Ce que le serveur autorise à vendre sur ce départ, à cet instant.
///
/// [sellable] faux porte toujours un [reason] : l'écran affiche la raison
/// du serveur plutôt qu'un refus muet. Le convoyeur doit pouvoir dire au
/// voyageur *pourquoi* il ne peut pas lui vendre de billet.
class OnboardSaleWindow extends Equatable {
  const OnboardSaleWindow({
    required this.sellable,
    required this.stops,
    this.reason,
    this.currentStopUuid,
  });

  /// Fenêtre fermée, sans arrêt ni raison connue — état de départ, avant
  /// toute lecture du serveur.
  const OnboardSaleWindow.closed()
      : sellable = false,
        stops = const <OnboardStop>[],
        reason = null,
        currentStopUuid = null;

  final bool sellable;
  final List<OnboardStop> stops;

  /// Raison lisible du refus (`departure_arrived`, `not_assigned`,
  /// `sale_closed`...) — `null` quand [sellable] est vrai.
  final String? reason;

  /// Dernier arrêt desservi, si le serveur le connaît.
  final String? currentStopUuid;

  /// Les arrêts où un voyageur peut encore monter.
  List<OnboardStop> get boardableStops =>
      stops.where((OnboardStop stop) => stop.boardable).toList();

  /// Les arrêts qui peuvent servir de descente à qui monte à [from].
  ///
  /// Tout ce qui suit l'arrêt de montée, et rien d'autre : on ne descend
  /// pas avant d'être monté.
  List<OnboardStop> destinationsAfter(OnboardStop from) =>
      stops.where((OnboardStop stop) => stop.order > from.order).toList();

  @override
  List<Object?> get props =>
      <Object?>[sellable, stops, reason, currentStopUuid];
}
