import 'package:equatable/equatable.dart';
import 'package:flutter_bloc/flutter_bloc.dart';

import '../../domain/entities/colis_document.dart';
import '../../domain/entities/colis_pdf.dart';
import '../../domain/repositories/colis_repository.dart';

/// Où en est la lecture d'un document.
enum ColisDocumentStatus { idle, loading, loaded, failed }

class ColisDocumentState extends Equatable {
  const ColisDocumentState({
    this.status = ColisDocumentStatus.idle,
    this.document,
    this.message,
  });

  final ColisDocumentStatus status;

  /// Le document rendu par le serveur. Nul tant qu'il n'a pas répondu.
  final ColisDocument? document;

  final String? message;

  bool get isLoading => status == ColisDocumentStatus.loading;
  bool get hasFailed => status == ColisDocumentStatus.failed;

  @override
  List<Object?> get props => [status, document, message];
}

/// Lit le reçu, l'étiquette ou le reçu de retour d'un colis.
///
/// Rien n'est composé localement : les montants, le statut fiscal et le
/// numéro de certification viennent du serveur. Un reçu recomposé par
/// l'app ne vaudrait rien devant un litige, et divergerait le jour où
/// la TVA change.
class ColisDocumentCubit extends Cubit<ColisDocumentState> {
  ColisDocumentCubit(this._repository) : super(const ColisDocumentState());

  final ColisRepository _repository;

  /// Les genres que le serveur accepte. Les autres reçoivent un 404.
  static const String label = 'label';
  static const String receipt = 'receipt';
  static const String returnReceipt = 'return_receipt';

  /// Télécharge le PDF officiel que le serveur imprime.
  ///
  /// Le reçu n'était accessible qu'en JSON : l'écran affichait les
  /// montants et s'arrêtait là, faute de fichier. Le serveur en rend
  /// un depuis MEZ-192 (`GET parcels/{uuid}/receipt.pdf`) — c'est lui
  /// qu'on enregistre, sans rien redessiner.
  ///
  /// `null` quand le serveur refuse : rien n'est soldé, ou la
  /// génération a échoué. Le message du serveur reste dans l'état.
  Future<ColisPdf?> pdf(String parcelUuid, {String kind = receipt}) async {
    if (state.isLoading) return null;

    emit(
      ColisDocumentState(
        status: ColisDocumentStatus.loading,
        document: state.document,
      ),
    );

    final result = await _repository.documentPdf(parcelUuid, kind: kind);

    return result.fold(
      (failure) {
        emit(
          ColisDocumentState(
            status: ColisDocumentStatus.failed,
            document: state.document,
            message: failure.message,
          ),
        );

        return null;
      },
      (pdf) {
        emit(
          ColisDocumentState(
            status: ColisDocumentStatus.loaded,
            document: state.document,
          ),
        );

        return pdf;
      },
    );
  }

  Future<ColisDocument?> load(
    String parcelUuid, {
    String kind = receipt,
  }) async {
    if (state.isLoading) return null;

    emit(
      ColisDocumentState(
        status: ColisDocumentStatus.loading,
        document: state.document,
      ),
    );

    final result = await _repository.document(parcelUuid, kind: kind);

    return result.fold(
      (failure) {
        emit(
          ColisDocumentState(
            status: ColisDocumentStatus.failed,
            document: state.document,
            message: failure.message,
          ),
        );

        return null;
      },
      (document) {
        emit(
          ColisDocumentState(
            status: ColisDocumentStatus.loaded,
            document: document,
          ),
        );

        return document;
      },
    );
  }
}
