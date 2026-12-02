import 'package:equatable/equatable.dart';
import 'package:flutter_bloc/flutter_bloc.dart';

import '../../domain/entities/colis_tracking.dart';
import '../../domain/repositories/colis_repository.dart';

/// Où en est la lecture du suivi public.
enum ColisTrackingStatus { idle, loading, loaded, failed }

class ColisTrackingState extends Equatable {
  const ColisTrackingState({
    this.status = ColisTrackingStatus.idle,
    this.tracking,
    this.message,
    this.readAt,
  });

  final ColisTrackingStatus status;

  /// Le suivi rendu par le serveur. Nul tant que rien n'a été demandé.
  final ColisTracking? tracking;

  final String? message;

  /// Quand la réponse a été lue. « Mis à jour il y a 4 minutes » doit
  /// se compter depuis la réponse du serveur, pas depuis une constante.
  final DateTime? readAt;

  bool get isLoading => status == ColisTrackingStatus.loading;
  bool get hasFailed => status == ColisTrackingStatus.failed;

  @override
  List<Object?> get props => [status, tracking, message, readAt];
}

/// Suit un colis par sa référence publique.
///
/// La route est publique : elle répond sans session, ce qui permet à un
/// destinataire sans compte de suivre son colis. Elle est limitée à 15
/// appels par minute — on la lit sur demande, pas en boucle.
class ColisTrackingCubit extends Cubit<ColisTrackingState> {
  ColisTrackingCubit(this._repository, {DateTime Function()? now})
    : _now = now ?? DateTime.now,
      super(const ColisTrackingState());

  final ColisRepository _repository;
  final DateTime Function() _now;

  Future<ColisTracking?> load(String reference) async {
    if (state.isLoading) return null;

    emit(
      ColisTrackingState(
        status: ColisTrackingStatus.loading,
        tracking: state.tracking,
        readAt: state.readAt,
      ),
    );

    // La mise en forme de la référence appartient à la source
    // distante, qui connaît le format exigé par la route.
    final result = await _repository.tracking(reference);

    return result.fold(
      (failure) {
        emit(
          ColisTrackingState(
            status: ColisTrackingStatus.failed,
            tracking: state.tracking,
            message: failure.message,
            readAt: state.readAt,
          ),
        );

        return null;
      },
      (tracking) {
        emit(
          ColisTrackingState(
            status: ColisTrackingStatus.loaded,
            tracking: tracking,
            readAt: _now(),
          ),
        );

        return tracking;
      },
    );
  }
}
