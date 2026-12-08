// Les jalons d'acheminement, tels que l'écran de suivi les montre.
//
// Le serveur publie une suite d'événements plats et un état courant ;
// l'écran doit en tirer un chemin entier — ce qui est fait, ce qui se
// fait, ce qui reste. Ces tests tiennent les règles qui s'y appliquent,
// y compris les chemins qu'on espère ne jamais voir : le refus au
// contrôle et le retour à l'expéditeur.

import 'package:flutter_test/flutter_test.dart';
import 'package:kora_app_passenger/features/colis/domain/entities/colis_milestone.dart';
import 'package:kora_app_passenger/features/colis/domain/entities/colis_tracking.dart';

ColisTrackingEvent _event(String kind, String time, {String? city}) =>
    ColisTrackingEvent(
      kind: kind,
      observedAt: DateTime.parse(time),
      city: city,
    );

void main() {
  test('un colis en transit distingue le fait, l’en-cours et le reste', () {
    final milestones = ColisMilestones.of(
      status: 'in_transit',
      timeline: [
        _event('preregistered', '2026-12-05T08:00:00Z', city: 'Cotonou'),
        _event('weighed', '2026-12-05T08:10:00Z', city: 'Cotonou'),
        _event('registered', '2026-12-05T08:15:00Z', city: 'Cotonou'),
        _event('loaded', '2026-12-05T09:00:00Z', city: 'Cotonou'),
        _event('in_transit', '2026-12-05T09:10:00Z'),
      ],
    );

    expect(milestones.length, ColisMilestones.forward.length);

    final transit = milestones.firstWhere((m) => m.kind == 'in_transit');
    expect(transit.state, ColisMilestoneState.active);
    expect(transit.observedAt, DateTime.parse('2026-12-05T09:10:00Z'));

    // Ce qui précède est franchi, et porte son heure observée.
    expect(milestones.first.state, ColisMilestoneState.done);
    expect(milestones.first.city, 'Cotonou');

    // Ce qui suit est annoncé, et n'a **aucune** heure : une estimation
    // posée là se lirait comme un pointage.
    final arrival = milestones.firstWhere((m) => m.kind == 'arrived');
    expect(arrival.state, ColisMilestoneState.upcoming);
    expect(arrival.observedAt, isNull);
  });

  test('les étapes du départ se regroupent sous un seul jalon', () {
    // `ready`, `assigned` et `loaded` disent tous « le colis part avec
    // un car » : trois lignes pour un seul fait rendraient la frise
    // illisible. C'est le dernier pointage qui date l'étape.
    final milestones = ColisMilestones.of(
      status: 'loaded',
      timeline: [
        _event('ready', '2026-12-05T08:30:00Z'),
        _event('assigned', '2026-12-05T08:45:00Z'),
        _event('loaded', '2026-12-05T09:00:00Z'),
      ],
    );

    final boarding = milestones.where(
      (m) => ColisMilestones.forward[3].contains(m.kind),
    );

    expect(boarding.length, 1);
    expect(boarding.single.observedAt, DateTime.parse('2026-12-05T09:00:00Z'));
  });

  test('un colis retiré a son dernier jalon franchi, pas en cours', () {
    final milestones = ColisMilestones.of(
      status: 'withdrawn',
      timeline: [
        _event('available', '2026-12-05T15:00:00Z'),
        _event('withdrawn', '2026-12-05T17:30:00Z'),
      ],
    );

    expect(milestones.last.kind, 'withdrawn');
    expect(milestones.last.state, ColisMilestoneState.done);
    expect(milestones.any((m) => m.isActive), isFalse);
  });

  test('un refus au contrôle coupe ce qui n’arrivera plus', () {
    final milestones = ColisMilestones.of(
      status: 'refused',
      timeline: [
        _event('preregistered', '2026-12-05T08:00:00Z'),
        _event('weighed', '2026-12-05T08:10:00Z'),
        _event('refused', '2026-12-05T08:20:00Z', city: 'Cotonou'),
      ],
    );

    expect(milestones.last.kind, 'refused');
    expect(milestones.last.city, 'Cotonou');
    // Ni transit, ni arrivée, ni retrait : le colis ne montera dans
    // aucun car, et les annoncer ferait attendre pour rien.
    expect(milestones.any((m) => m.kind == 'in_transit'), isFalse);
    expect(milestones.any((m) => m.kind == 'available'), isFalse);
  });

  test('le retour ne s’affiche qu’une fois commencé', () {
    final going = ColisMilestones.of(
      status: 'available',
      timeline: [_event('available', '2026-12-05T15:00:00Z')],
    );

    expect(going.any((m) => m.kind.startsWith('return')), isFalse);

    final returning = ColisMilestones.of(
      status: 'return_transit',
      timeline: [
        _event('available', '2026-12-05T15:00:00Z'),
        _event('return_pending', '2026-12-12T09:00:00Z'),
        _event('return_transit', '2026-12-12T11:00:00Z'),
      ],
    );

    expect(returning.last.kind, 'return_handed_over');
    expect(returning.last.state, ColisMilestoneState.upcoming);

    final transit = returning.firstWhere((m) => m.kind == 'return_transit');
    expect(transit.state, ColisMilestoneState.active);
  });

  test('un état hors séquence retombe sur le dernier jalon observé', () {
    // `incident` est l'état que la route publique rend quand un
    // incident bloquant retient le colis : il ne figure dans aucune
    // étape, et la frise doit rester vraie malgré tout.
    final milestones = ColisMilestones.of(
      status: 'incident',
      timeline: [
        _event('registered', '2026-12-05T08:15:00Z'),
        _event('loaded', '2026-12-05T09:00:00Z'),
      ],
    );

    final boarding = milestones[3];
    expect(boarding.state, ColisMilestoneState.active);
    expect(milestones[2].state, ColisMilestoneState.done);
  });

  test('sans aucun jalon, le parcours s’annonce sans rien affirmer', () {
    final milestones = ColisMilestones.of(
      status: 'preregistered',
      timeline: const [],
    );

    expect(milestones.first.state, ColisMilestoneState.active);
    expect(milestones.first.observedAt, isNull);
    expect(
      milestones.skip(1).every((m) => m.state == ColisMilestoneState.upcoming),
      isTrue,
    );
  });
}
