import 'dart:async';

/// Ce qui réclame un contrôle de version en dehors des moments prévus.
///
/// Le contrôle a lieu au lancement et au retour au premier plan — deux
/// moments que l'app observe elle-même. Le troisième lui vient de
/// l'extérieur : une notification annonçant la nouvelle version, touchée
/// par le voyageur. Cette classe est le fil entre les deux, pour que la
/// couche push n'ait pas à connaître l'écran qui pose la question.
class UpdatePrompts {
  final _controller = StreamController<void>.broadcast();

  /// Les demandes de contrôle, telles qu'elles arrivent.
  Stream<void> get requests => _controller.stream;

  /// Demande un contrôle **maintenant**.
  ///
  /// Passe outre un « Plus tard » déjà donné : toucher la notification
  /// est un geste volontaire, qui dit l'inverse de « pas tout de suite ».
  void request() {
    if (_controller.isClosed) return;
    _controller.add(null);
  }

  void dispose() => unawaited(_controller.close());
}
