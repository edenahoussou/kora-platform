import 'package:equatable/equatable.dart';

/// Un siège, vu sous l'angle de la vente sur un segment donné.
///
/// Entité distincte de `Seat` (features/ops) à dessein : `Seat` porte la
/// sémantique de la **descente anticipée** — occupé, libéré, « libéré à
/// partir de Bohicon ». Ici la question est autre, et plus simple : ce
/// siège est-il vendable entre ces deux arrêts ? Faire porter les deux
/// sens au même type aurait donné une légende fausse d'un côté ou de
/// l'autre.
class OnboardSeat extends Equatable {
  const OnboardSeat({
    required this.code,
    required this.available,
    this.row,
    this.column,
  });

  /// Ex : « 12A ».
  final String code;

  /// Vendable sur le segment demandé — le serveur en décide, en croisant
  /// `sellable` du siège et les billets déjà émis qui le recouvrent.
  final bool available;

  final int? row;
  final int? column;

  @override
  List<Object?> get props => <Object?>[code, available, row, column];
}
