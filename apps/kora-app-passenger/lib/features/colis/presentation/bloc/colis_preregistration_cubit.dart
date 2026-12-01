import 'package:equatable/equatable.dart';
import 'package:flutter_bloc/flutter_bloc.dart';

import '../../domain/entities/colis_intake.dart';
import '../../domain/entities/colis_parcel.dart';
import '../../domain/repositories/colis_repository.dart';

/// Où en est le dépôt du dossier.
enum ColisPreregistrationStatus { idle, sending, done, failed }

class ColisPreregistrationState extends Equatable {
  const ColisPreregistrationState({
    this.status = ColisPreregistrationStatus.idle,
    this.parcel,
    this.message,
  });

  final ColisPreregistrationStatus status;

  /// Le dossier rendu par le serveur, une fois déposé.
  final ColisParcel? parcel;

  /// La raison d'un échec, telle qu'on peut l'afficher.
  final String? message;

  bool get isSending => status == ColisPreregistrationStatus.sending;
  bool get hasFailed => status == ColisPreregistrationStatus.failed;

  @override
  List<Object?> get props => [status, parcel, message];
}

/// Dépose le dossier d'envoi, et ne le dépose qu'une fois.
///
/// Deux protections se superposent, et les deux sont nécessaires : le
/// garde-fou local empêche un second appel pendant que le premier est en
/// vol, et la clé d'idempotence portée par [ColisIntake] fait qu'un
/// appel rejoué — reprise réseau, nouvelle tentative après erreur —
/// retrouve le dossier déjà créé au lieu d'en ouvrir un second.
class ColisPreregistrationCubit extends Cubit<ColisPreregistrationState> {
  ColisPreregistrationCubit(this._repository)
    : super(const ColisPreregistrationState());

  final ColisRepository _repository;

  /// Dépose [intake], et rend le dossier créé — ou `null` en cas
  /// d'échec, l'écran reste alors où il est.
  Future<ColisParcel?> send(ColisIntake intake) async {
    if (state.isSending) return null;

    emit(
      const ColisPreregistrationState(
        status: ColisPreregistrationStatus.sending,
      ),
    );

    final result = await _repository.preregister(intake);

    return result.fold(
      (failure) {
        emit(
          ColisPreregistrationState(
            status: ColisPreregistrationStatus.failed,
            message: failure.message,
          ),
        );

        return null;
      },
      (parcel) {
        emit(
          ColisPreregistrationState(
            status: ColisPreregistrationStatus.done,
            parcel: parcel,
          ),
        );

        return parcel;
      },
    );
  }
}
