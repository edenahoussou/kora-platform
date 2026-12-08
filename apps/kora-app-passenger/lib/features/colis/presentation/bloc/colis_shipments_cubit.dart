import 'package:equatable/equatable.dart';
import 'package:flutter_bloc/flutter_bloc.dart';

import '../../domain/entities/colis_parcel.dart';
import '../../domain/repositories/colis_repository.dart';

/// Où en est la lecture de la liste des envois.
enum ColisShipmentsStatus { idle, loading, loaded, failed }

class ColisShipmentsState extends Equatable {
  const ColisShipmentsState({
    this.status = ColisShipmentsStatus.idle,
    this.parcels = const [],
    this.message,
  });

  final ColisShipmentsStatus status;

  /// Les envois du titulaire, les plus récents d'abord.
  final List<ColisParcel> parcels;

  final String? message;

  bool get isLoading => status == ColisShipmentsStatus.loading;
  bool get hasFailed => status == ColisShipmentsStatus.failed;

  /// Une liste vide après lecture réussie n'est pas une panne : c'est
  /// quelqu'un qui n'a jamais rien expédié, et l'écran le dit
  /// autrement.
  bool get isEmpty => status == ColisShipmentsStatus.loaded && parcels.isEmpty;

  /// Ce qui n'est ni retiré ni annulé : ce que l'accueil appelle
  /// « envois en cours ».
  List<ColisParcel> get open => [
    for (final parcel in parcels)
      if (!_closed.contains(parcel.status)) parcel,
  ];

  /// Ceux que l'accueil montre en entier, jalons compris.
  ///
  /// La maquette n'en pose qu'un sur l'accueil, et renvoie le reste à
  /// « Voir mes envois » : onze cartes détaillées y feraient onze
  /// frises à faire défiler avant d'atteindre le reste de l'écran.
  List<ColisParcel> get featured => open.take(featuredCount).toList();

  static const _closed = {'withdrawn', 'cancelled', 'returned', 'refused'};

  @override
  List<Object?> get props => [status, parcels, message];
}

/// Combien d'envois l'accueil détaille.
const int featuredCount = 3;

/// Lit les envois du titulaire.
///
/// La liste du serveur est volontairement légère : `ParcelResource`
/// ne charge `events` qu'au détail d'un colis, donc `timeline` y arrive
/// vide et `last_seen_city` à `null`. Les cartes de l'accueil veulent
/// les heures de chaque étape : ce cubit relit donc le détail des
/// premiers envois, et laisse les autres tels que la liste les donne.
class ColisShipmentsCubit extends Cubit<ColisShipmentsState> {
  ColisShipmentsCubit(this._repository) : super(const ColisShipmentsState());

  final ColisRepository _repository;

  Future<void> load() async {
    if (state.isLoading) return;

    emit(
      ColisShipmentsState(
        status: ColisShipmentsStatus.loading,
        parcels: state.parcels,
      ),
    );

    final result = await _repository.parcels();

    result.fold(
      (failure) => emit(
        ColisShipmentsState(
          status: ColisShipmentsStatus.failed,
          parcels: state.parcels,
          message: failure.message,
        ),
      ),
      (parcels) => emit(
        ColisShipmentsState(
          status: ColisShipmentsStatus.loaded,
          parcels: parcels,
        ),
      ),
    );

    await _detail();
  }

  /// Relit en entier les envois que l'accueil met en avant.
  ///
  /// En parallèle, et sans toucher à l'état tant que rien n'est revenu :
  /// la liste est déjà à l'écran, et ces lectures ne font que la
  /// compléter. Un détail qui échoue laisse sa carte telle quelle —
  /// elle perd ses heures, pas sa place.
  Future<void> _detail() async {
    final featured = state.featured;
    if (featured.isEmpty) return;

    final details = await Future.wait([
      for (final parcel in featured) _repository.parcel(parcel.uuid),
    ]);

    final detailed = <String, ColisParcel>{
      for (final result in details)
        ...result.fold(
          (_) => <String, ColisParcel>{},
          (parcel) => {parcel.uuid: parcel},
        ),
    };

    if (isClosed || detailed.isEmpty) return;

    emit(
      ColisShipmentsState(
        status: state.status,
        message: state.message,
        parcels: [
          for (final parcel in state.parcels) detailed[parcel.uuid] ?? parcel,
        ],
      ),
    );
  }
}
