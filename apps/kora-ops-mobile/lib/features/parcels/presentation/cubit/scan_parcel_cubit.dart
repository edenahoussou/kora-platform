import 'package:equatable/equatable.dart';
import 'package:flutter_bloc/flutter_bloc.dart';

import '../../../../core/result/result.dart';
import '../../../printing/domain/usecases/scan_barcode.dart';
import '../../domain/entities/parcel_scan_direction.dart';
import '../../domain/entities/parcel_scan_outcome.dart';
import '../../domain/repositories/parcel_repository.dart';
import '../../domain/usecases/extract_parcel_reference.dart';

part 'scan_parcel_state.dart';

/// Pilote un scan de colis : déclenche le lecteur (P501 ou caméra via
/// [ScanBarcode]), extrait la référence `KC-…` **sans ouvrir l'URL**, refuse
/// sur place un QR de billet ou étranger (aucun appel réseau), puis enregistre
/// le scan via [ParcelRepository.recordScan] (MEZ-234).
///
/// Le convoyeur a déjà choisi le sens (chargement/déchargement) et confirmé
/// l'arrêt **où se trouve réellement le bus** ; le cubit ne recopie jamais en
/// silence l'arrêt attendu.
class ScanParcelCubit extends Cubit<ScanParcelState> {
  ScanParcelCubit({
    required ScanBarcode scanBarcode,
    required ExtractParcelReference extractReference,
    required ParcelRepository repository,
  }) : _scanBarcode = scanBarcode,
       _extractReference = extractReference,
       _repository = repository,
       super(const ScanParcelState());

  final ScanBarcode _scanBarcode;
  final ExtractParcelReference _extractReference;
  final ParcelRepository _repository;

  /// Scanne un colis pour [departureUuid] dans le sens [direction], à l'arrêt
  /// [stopUuid] confirmé par le convoyeur. Un appui pendant qu'un scan est en
  /// cours est ignoré (anti-double-appui).
  Future<void> scan({
    required String departureUuid,
    required String stopUuid,
    required ParcelScanDirection direction,
  }) async {
    if (state.status == ScanParcelStatus.scanning) return;
    emit(const ScanParcelState(status: ScanParcelStatus.scanning));

    final Result<String> scanned = await _scanBarcode(
      caption: 'Cadrez le QR code du bordereau',
    );
    final String? raw = scanned.when(
      onSuccess: (String code) => code,
      onFailure: (_) => null,
    );
    if (raw == null) {
      emit(
        const ScanParcelState(
          status: ScanParcelStatus.result,
          errorMessage:
              'Lecture impossible. Réessayez, ou saisissez la référence à '
              'la main.',
        ),
      );
      return;
    }

    final String? reference = _extractReference(raw);
    if (reference == null) {
      // QR de billet ou étranger : refusé sur place, sans aucun appel réseau.
      emit(
        const ScanParcelState(
          status: ScanParcelStatus.result,
          refusalMessage:
              'Ce QR n\'est pas un bordereau colis. Scannez le bordereau du '
              'colis (référence KC-…).',
        ),
      );
      return;
    }

    final ParcelScanOutcome outcome = await _repository.recordScan(
      departureUuid: departureUuid,
      reference: reference,
      stopUuid: stopUuid,
      direction: direction,
    );
    emit(ScanParcelState(status: ScanParcelStatus.result, outcome: outcome));
  }

  /// Réarme l'écran pour un nouveau scan.
  void reset() => emit(const ScanParcelState());
}
