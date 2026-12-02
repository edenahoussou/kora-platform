import 'package:equatable/equatable.dart';
import 'package:flutter_bloc/flutter_bloc.dart';

import '../../../../core/network/idempotency_key.dart';
import '../../domain/repositories/colis_repository.dart';

/// Où en est le dépôt d'un signalement.
enum ColisIncidentStatus { idle, sending, done, failed }

class ColisIncidentState extends Equatable {
  const ColisIncidentState({
    this.status = ColisIncidentStatus.idle,
    this.uuid,
    this.message,
  });

  final ColisIncidentStatus status;

  /// Le dossier ouvert, tel que le serveur le numérote. L'app
  /// n'invente plus de numéro : un `#INC-…` composé localement ne
  /// désignait rien chez personne.
  final String? uuid;

  final String? message;

  bool get isSending => status == ColisIncidentStatus.sending;
  bool get hasFailed => status == ColisIncidentStatus.failed;

  @override
  List<Object?> get props => [status, uuid, message];
}

/// Ouvre un signalement sur un colis.
///
/// Un signalement déposé depuis l'app n'est **jamais bloquant** : le
/// serveur force le drapeau, parce que seul le guichet peut retenir un
/// colis. Le voyageur signale, l'exploitation décide.
class ColisIncidentCubit extends Cubit<ColisIncidentState> {
  ColisIncidentCubit(this._repository) : super(const ColisIncidentState());

  final ColisRepository _repository;

  /// Les trois natures que le serveur accepte.
  static const String loss = 'loss';
  static const String damage = 'damage';
  static const String discrepancy = 'custody_discrepancy';

  /// La clé d'une réclamation, tirée une fois et conservée : réessayer
  /// après une coupure ne doit pas ouvrir un second dossier.
  String? _key;

  Future<String?> report({
    required String parcelUuid,
    required String kind,
    required String description,
  }) async {
    if (state.isSending) return null;

    emit(const ColisIncidentState(status: ColisIncidentStatus.sending));
    final key = _key ??= idempotencyKey();

    final result = await _repository.reportIncident(
      parcelUuid: parcelUuid,
      kind: kind,
      description: description,
      idempotencyKey: key,
    );

    return result.fold(
      (failure) {
        emit(
          ColisIncidentState(
            status: ColisIncidentStatus.failed,
            message: failure.message,
          ),
        );

        return null;
      },
      (uuid) {
        emit(ColisIncidentState(status: ColisIncidentStatus.done, uuid: uuid));

        return uuid;
      },
    );
  }
}
