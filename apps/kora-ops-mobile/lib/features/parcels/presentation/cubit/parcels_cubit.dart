import 'dart:async';

import 'package:equatable/equatable.dart';
import 'package:flutter_bloc/flutter_bloc.dart';

import '../../../../core/errors/failures.dart';
import '../../../../core/result/result.dart';
import '../../../ops/domain/entities/depart.dart';
import '../../../ops/presentation/cubit/selected_depart_cubit.dart';
import '../../domain/entities/parcel_manifest.dart';
import '../../domain/repositories/parcel_repository.dart';

part 'parcels_state.dart';

/// Charge le manifeste colis du départ sélectionné pour l'écran « Colis en
/// soute » (MEZ-234). Écoute [SelectedDepartCubit] et se recharge quand
/// l'agent change de départ — exactement comme `ManifesteCubit` côté
/// passagers.
///
/// [Depart.id] est l'UUID réel du départ (`GET /ops/parcels/departures/
/// {uuid}/manifest`). La couche data gère seule le repli hors ligne : un
/// manifeste servi depuis le cache arrive avec `isFromCache: true`, ce que
/// l'écran signale sans jamais inventer de statut local.
class ParcelsCubit extends Cubit<ParcelsState> {
  ParcelsCubit({
    required SelectedDepartCubit selectedDepartCubit,
    required ParcelRepository repository,
  }) : _repository = repository,
       super(const ParcelsState()) {
    _subscription = selectedDepartCubit.stream.listen(_onDepartChanged);
    final Depart? current = selectedDepartCubit.state;
    if (current != null) _onDepartChanged(current);
  }

  final ParcelRepository _repository;
  late final StreamSubscription<Depart?> _subscription;

  Depart? _depart;

  Future<void> _onDepartChanged(Depart? depart) async {
    _depart = depart;
    if (depart == null) {
      emit(const ParcelsState());
      return;
    }
    await load();
  }

  /// (Re)charge le manifeste colis du départ courant. Appelable depuis le
  /// bouton « Réessayer » et le tirer-pour-rafraîchir de l'écran.
  Future<void> load() async {
    final Depart? depart = _depart;
    if (depart == null) {
      emit(const ParcelsState());
      return;
    }
    emit(state.copyWith(status: ParcelsStatus.loading));

    final Result<ParcelManifest> result = await _repository.loadManifest(
      depart.id,
    );
    final int pending = await _repository.pendingCount(depart.id);

    result.when(
      onSuccess: (ParcelManifest manifest) => emit(
        state.copyWith(
          status: ParcelsStatus.success,
          manifest: manifest,
          pendingCount: pending,
          errorMessage: null,
        ),
      ),
      onFailure: (Failure failure) => emit(
        state.copyWith(
          status: ParcelsStatus.error,
          pendingCount: pending,
          errorMessage: failure.message,
        ),
      ),
    );
  }

  @override
  Future<void> close() {
    unawaited(_subscription.cancel());
    return super.close();
  }
}
