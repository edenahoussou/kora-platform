import 'package:equatable/equatable.dart';
import 'package:flutter_bloc/flutter_bloc.dart';

import '../../domain/repositories/colis_repository.dart';

/// Où en est le lien de suivi partagé.
enum ColisSharePhase { idle, working, ready, revoked, failed }

class ColisShareState extends Equatable {
  const ColisShareState({
    this.phase = ColisSharePhase.idle,
    this.link,
    this.message,
  });

  final ColisSharePhase phase;

  /// L'adresse complète du lien révocable, telle que le serveur la rend.
  /// Nulle avant la première demande, et de nouveau nulle après une
  /// révocation : l'ancienne adresse ne répond plus.
  final String? link;

  final String? message;

  bool get isWorking => phase == ColisSharePhase.working;
  bool get hasFailed => phase == ColisSharePhase.failed;

  @override
  List<Object?> get props => [phase, link, message];
}

/// Le lien de suivi qu'on donne à qui attend le colis.
///
/// Le serveur tire un jeton aléatoire de 48 caractères, n'en garde que
/// le hash, et la révocation le rend immédiatement introuvable. Le
/// payload est exactement celui du suivi public : ni nom, ni téléphone,
/// ni contenu — c'est ce qui permet de l'envoyer sur WhatsApp sans
/// exposer le destinataire.
///
/// L'app ne fabrique jamais cette adresse. Un lien composé localement à
/// partir de la référence serait public et **non révocable** : le couper
/// n'aurait aucun effet.
class ColisShareCubit extends Cubit<ColisShareState> {
  ColisShareCubit(this._repository) : super(const ColisShareState());

  final ColisRepository _repository;

  /// Émet le lien, ou rend celui déjà obtenu pendant cette visite.
  ///
  /// Chaque appel au serveur tire un **nouveau** jeton et invalide le
  /// précédent : on ne le relance donc pas à chaque ouverture de la
  /// feuille, sinon le lien déjà envoyé mourrait dans le dos de qui
  /// vient de le partager.
  Future<String?> link(String parcelUuid) async {
    if (state.isWorking) return null;
    if (state.link case final existing?) return existing;

    return refresh(parcelUuid);
  }

  /// Tire un nouveau jeton, et invalide l'ancien.
  Future<String?> refresh(String parcelUuid) async {
    if (state.isWorking) return null;

    emit(ColisShareState(phase: ColisSharePhase.working, link: state.link));

    final result = await _repository.share(parcelUuid);
    if (isClosed) return null;

    return result.fold(
      (failure) {
        emit(
          ColisShareState(
            phase: ColisSharePhase.failed,
            link: state.link,
            message: failure.message,
          ),
        );

        return null;
      },
      (link) {
        emit(ColisShareState(phase: ColisSharePhase.ready, link: link));

        return link;
      },
    );
  }

  /// Coupe le lien. L'adresse déjà envoyée répond aussitôt 404.
  Future<bool> revoke(String parcelUuid) async {
    if (state.isWorking) return false;

    emit(ColisShareState(phase: ColisSharePhase.working, link: state.link));

    final result = await _repository.revokeShare(parcelUuid);
    if (isClosed) return false;

    return result.fold(
      (failure) {
        emit(
          ColisShareState(
            phase: ColisSharePhase.failed,
            link: state.link,
            message: failure.message,
          ),
        );

        return false;
      },
      (_) {
        emit(const ColisShareState(phase: ColisSharePhase.revoked));

        return true;
      },
    );
  }
}
