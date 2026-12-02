import 'package:equatable/equatable.dart';
import 'package:flutter_bloc/flutter_bloc.dart';

import '../../domain/entities/colis_parcel.dart';
import '../../domain/repositories/colis_repository.dart';

/// Où en est la relecture du dossier au serveur.
enum ColisParcelStatus { idle, loading, loaded, failed }

class ColisParcelState extends Equatable {
  const ColisParcelState({
    this.status = ColisParcelStatus.idle,
    this.parcel,
    this.message,
  });

  final ColisParcelStatus status;

  /// Le dossier tel que le guichet l'a laissé. Nul tant que rien n'a
  /// été relu.
  final ColisParcel? parcel;

  /// La raison d'un échec, telle qu'on peut l'afficher.
  final String? message;

  bool get isLoading => status == ColisParcelStatus.loading;
  bool get hasFailed => status == ColisParcelStatus.failed;

  /// Le guichet a-t-il pesé ?
  ///
  /// Deux conditions, et pas une seule : la balance a parlé, et le
  /// serveur a arrêté un devis dessus. Un poids sans devis ne se paie
  /// pas, et annoncer « pesé » à ce moment-là enverrait le voyageur sur
  /// un écran de paiement sans montant.
  bool get isWeighed => parcel?.isWeighed == true && parcel?.quote != null;

  @override
  List<Object?> get props => [status, parcel, message];
}

/// Relit un envoi déjà déposé, pour reprendre après la pesée.
///
/// L'app ne devine jamais ce qui s'est passé au guichet : ni le poids
/// lu sur la balance, ni l'issue du contrôle, ni le montant qui en
/// découle. Elle redemande, et affiche ce qu'on lui répond.
class ColisParcelCubit extends Cubit<ColisParcelState> {
  ColisParcelCubit(this._repository) : super(const ColisParcelState());

  final ColisRepository _repository;

  /// Relit le colis [uuid], et rend le dossier — ou `null` en cas
  /// d'échec, l'écran reste alors où il est.
  Future<ColisParcel?> load(String uuid) async {
    if (state.isLoading) return null;

    emit(
      ColisParcelState(status: ColisParcelStatus.loading, parcel: state.parcel),
    );

    final result = await _repository.parcel(uuid);

    return result.fold(
      (failure) {
        emit(
          ColisParcelState(
            status: ColisParcelStatus.failed,
            parcel: state.parcel,
            message: failure.message,
          ),
        );

        return null;
      },
      (parcel) {
        emit(
          ColisParcelState(status: ColisParcelStatus.loaded, parcel: parcel),
        );

        return parcel;
      },
    );
  }
}
