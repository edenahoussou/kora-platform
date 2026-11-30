import 'package:equatable/equatable.dart';
import 'package:flutter_bloc/flutter_bloc.dart';

import '../../domain/entities/colis_corridor.dart';
import '../../domain/repositories/colis_repository.dart';

/// Où en est la lecture des liaisons ouvertes.
enum ColisCorridorsStatus { loading, loaded, failed }

/// Ce que l'écran d'itinéraire sait du réseau.
class ColisCorridorsState extends Equatable {
  const ColisCorridorsState({
    this.status = ColisCorridorsStatus.loading,
    this.corridors = const [],
    this.message,
  });

  final ColisCorridorsStatus status;
  final List<ColisCorridor> corridors;

  /// La raison d'un échec, telle qu'on peut l'afficher.
  final String? message;

  bool get isLoading => status == ColisCorridorsStatus.loading;
  bool get hasFailed => status == ColisCorridorsStatus.failed;

  /// Le serveur a répondu, mais n'ouvre aucune liaison.
  ///
  /// À distinguer d'un échec : il n'y a rien à réessayer, et le dire
  /// autrement enverrait le voyageur appuyer sur « Réessayer » en
  /// boucle.
  bool get isEmpty =>
      status == ColisCorridorsStatus.loaded && corridors.isEmpty;

  @override
  List<Object?> get props => [status, corridors, message];
}

/// Lit les liaisons ouvertes au dépôt, une fois par ouverture de l'écran.
///
/// La route est publique et limitée à trente appels par minute : on la
/// lit à l'ouverture, pas à chaque frappe.
class ColisCorridorsCubit extends Cubit<ColisCorridorsState> {
  ColisCorridorsCubit(this._repository) : super(const ColisCorridorsState());

  final ColisRepository _repository;

  Future<void> load() async {
    emit(const ColisCorridorsState());

    final result = await _repository.corridors();

    emit(
      result.fold(
        (failure) => ColisCorridorsState(
          status: ColisCorridorsStatus.failed,
          message: failure.message,
        ),
        (corridors) => ColisCorridorsState(
          status: ColisCorridorsStatus.loaded,
          corridors: corridors,
        ),
      ),
    );
  }
}
