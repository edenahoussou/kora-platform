import 'package:equatable/equatable.dart';

import 'colis_tracking.dart';

/// Où en est un jalon du parcours.
enum ColisMilestoneState {
  /// Franchi : le serveur a observé l'événement.
  done,

  /// L'étape en cours — celle que l'état du colis désigne.
  active,

  /// Annoncée, pas encore observée. Son heure n'est **jamais** affichée :
  /// l'app ne sait pas quand elle arrivera.
  upcoming,
}

/// Un jalon du parcours, tel que l'écran de suivi le montre.
class ColisMilestone extends Equatable {
  const ColisMilestone({
    required this.kind,
    required this.state,
    this.observedAt,
    this.city,
  });

  /// Le `kind` canonique qui nomme l'étape — celui du serveur, traduit à
  /// l'affichage par `l10n.colisState`.
  final String kind;

  final ColisMilestoneState state;

  /// L'heure **observée**, quand l'étape est franchie. Une étape à venir
  /// n'en a pas : une estimation déguisée en pointage ferait déplacer
  /// quelqu'un trop tôt.
  final DateTime? observedAt;

  /// La ville du pointage, quand le hub est connu.
  final String? city;

  bool get isDone => state == ColisMilestoneState.done;
  bool get isActive => state == ColisMilestoneState.active;

  @override
  List<Object?> get props => [kind, state, observedAt, city];
}

/// La fabrique des jalons : la séquence du serveur, rendue lisible.
///
/// Le serveur publie une suite d'événements plats (`ParcelEventKind`) et
/// un état courant. L'écran, lui, doit répondre à « où en est-il, et
/// que reste-t-il ? » — ce qui suppose de connaître le chemin **entier**,
/// y compris les étapes pas encore atteintes.
///
/// Trois chemins, et ils ne se mélangent pas :
///
/// * l'acheminement normal, du pré-enregistrement au retrait ;
/// * le retour, quand le colis repart faute d'avoir été retiré ;
/// * les fins sèches — refusé au contrôle, annulé, délai expiré — qui
///   remplacent la suite au lieu de la laisser en suspens.
///
/// Les `kind` groupés dans une même étape sont ceux qu'un expéditeur ne
/// distingue pas : `ready`, `assigned` et `loaded` disent tous « le
/// colis est parti avec un car ». Les séparer ferait une frise de neuf
/// lignes où rien ne se lit.
abstract final class ColisMilestones {
  /// L'acheminement normal.
  static const List<List<String>> forward = [
    ['preregistered'],
    ['weighed'],
    ['registered'],
    ['ready', 'assigned', 'loaded'],
    ['in_transit'],
    ['arrived', 'unloaded'],
    ['available'],
    ['withdrawn'],
  ];

  /// Le retour vers l'expéditeur, quand le colis n'a pas été retiré.
  static const List<List<String>> backward = [
    ['return_pending'],
    ['return_transit'],
    ['return_arrived'],
    ['returned'],
    ['return_handed_over'],
  ];

  /// Les états qui arrêtent le parcours là où il en est.
  static const List<String> terminal = ['refused', 'cancelled', 'expired'];

  /// Les jalons d'un colis, dans l'ordre du parcours.
  ///
  /// [status] est l'état courant du serveur ; [timeline] la liste des
  /// événements publics observés, du plus ancien au plus récent.
  static List<ColisMilestone> of({
    required String status,
    required List<ColisTrackingEvent> timeline,
  }) {
    final observed = <String, ColisTrackingEvent>{};
    for (final event in timeline) {
      // Le plus récent gagne : un colis réaffecté passe deux fois par
      // `assigned`, et c'est le dernier pointage qui fait foi.
      observed[event.kind] = event;
    }

    final steps = [
      ...forward,
      // Le retour ne s'affiche que lorsqu'il commence : l'annoncer
      // d'emblée laisserait croire que tout colis finit par revenir.
      if (_isReturning(status, observed.keys)) ...backward,
    ];

    final current = _currentIndex(steps, status, observed, timeline);
    final milestones = <ColisMilestone>[];

    for (final (index, kinds) in steps.indexed) {
      final event = _latest(kinds, observed);
      final state = switch (index) {
        _ when index < current => ColisMilestoneState.done,
        _ when index > current => ColisMilestoneState.upcoming,
        // L'étape courante est franchie quand c'est la dernière du
        // chemin : un colis retiré n'est pas « en cours de retrait ».
        _ when index == steps.length - 1 && event != null =>
          ColisMilestoneState.done,
        _ => ColisMilestoneState.active,
      };

      milestones.add(
        ColisMilestone(
          kind: event?.kind ?? kinds.first,
          state: state,
          observedAt: event?.observedAt,
          city: event?.city,
        ),
      );
    }

    // Une fin sèche se pose au bout du chemin parcouru, et coupe ce qui
    // n'arrivera plus : un colis refusé au contrôle ne montera dans
    // aucun car.
    if (terminal.contains(status)) {
      final event = observed[status];

      return [
        ...milestones.where((milestone) => milestone.isDone),
        ColisMilestone(
          kind: status,
          state: ColisMilestoneState.active,
          observedAt: event?.observedAt,
          city: event?.city,
        ),
      ];
    }

    return milestones;
  }

  /// Le colis a-t-il basculé sur le chemin du retour ?
  static bool _isReturning(String status, Iterable<String> kinds) =>
      backward.any(
        (step) => step.any((kind) => kind == status || kinds.contains(kind)),
      );

  /// L'index de l'étape courante.
  ///
  /// L'état du serveur prime : c'est lui qui dit où en est le colis. Un
  /// état hors séquence — `incident` du suivi public, ou un `kind` que
  /// cette version de l'app ne connaît pas — retombe sur le dernier
  /// jalon observé, qui reste vrai.
  static int _currentIndex(
    List<List<String>> steps,
    String status,
    Map<String, ColisTrackingEvent> observed,
    List<ColisTrackingEvent> timeline,
  ) {
    final declared = steps.indexWhere((kinds) => kinds.contains(status));
    if (declared >= 0) return declared;

    for (final event in timeline.reversed) {
      final index = steps.indexWhere((kinds) => kinds.contains(event.kind));
      if (index >= 0) return index;
    }

    return 0;
  }

  /// Le dernier événement observé parmi les `kind` d'une étape.
  static ColisTrackingEvent? _latest(
    List<String> kinds,
    Map<String, ColisTrackingEvent> observed,
  ) {
    ColisTrackingEvent? latest;

    for (final kind in kinds) {
      final event = observed[kind];
      if (event == null) continue;
      if (latest == null || event.observedAt.isAfter(latest.observedAt)) {
        latest = event;
      }
    }

    return latest;
  }
}
