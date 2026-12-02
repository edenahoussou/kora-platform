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

  static const _closed = {'withdrawn', 'cancelled', 'returned', 'refused'};

  @override
  List<Object?> get props => [status, parcels, message];
}

/// Lit les envois du titulaire.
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
  }
}
