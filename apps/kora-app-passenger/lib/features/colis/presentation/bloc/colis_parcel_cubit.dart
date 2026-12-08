import 'package:equatable/equatable.dart';
import 'package:flutter_bloc/flutter_bloc.dart';

import '../../domain/entities/colis_parcel.dart';
import '../../domain/repositories/colis_repository.dart';

/// Où en est la relecture du dossier au serveur.
enum ColisParcelStatus { idle, loading, cancelling, loaded, failed }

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
  bool get isCancelling => status == ColisParcelStatus.cancelling;
  bool get hasFailed => status == ColisParcelStatus.failed;

  /// L'envoi relu peut-il encore être abandonné ? Faux tant que rien
  /// n'a été lu : on n'offre pas un geste sur un dossier inconnu.
  bool get canCancel => parcel?.canCancel == true;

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

  /// Abandonne l'envoi [uuid], et rend le dossier fermé — ou `null` si
  /// le serveur a refusé.
  ///
  /// Le serveur est seul juge : il n'accepte que `preregistered` et
  /// `weighed`, et répond 409 dès que le colis est payé, affecté ou
  /// remis. L'app masque le geste là où il échouerait, mais ne
  /// présume jamais du résultat — entre l'affichage et la pression,
  /// le guichet a pu encaisser.
  Future<ColisParcel?> cancel(String uuid) async {
    if (state.isCancelling) return null;

    emit(
      ColisParcelState(
        status: ColisParcelStatus.cancelling,
        parcel: state.parcel,
      ),
    );

    final result = await _repository.cancel(uuid);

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
