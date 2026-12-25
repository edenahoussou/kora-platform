import 'package:flutter/foundation.dart';
import 'package:flutter/widgets.dart';

import '../../../../app/router/root_navigator_key.dart';
import '../../../../core/services/kora_dialogs.dart';

/// Message d'explication exigé par Google Play avant la demande de
/// localisation (« prominent disclosure ») : quelle donnée, pourquoi, et
/// dans quelles conditions. Formulé pour le suivi en **service premier
/// plan** (sans `ACCESS_BACKGROUND_LOCATION`) : la position est mesurée
/// pendant le trajet, écran verrouillé/app en arrière-plan compris, avec
/// une notification persistante, et s'arrête à l'arrivée. Montré juste
/// avant la boîte de dialogue système ; `false` si le convoyeur refuse.
///
/// Sur iOS, Apple (5.1.1) refuse un message qui permet d'éviter la demande
/// système ou qui oriente la réponse : simple information, sans refus.
Future<bool> showLocationDisclosure() async {
  final BuildContext? context = rootNavigatorKey.currentContext;
  if (context == null) return true;

  if (defaultTargetPlatform == TargetPlatform.iOS) {
    await KoraDialogs.info(
      context,
      title: 'Utilisation de votre position',
      description:
          'KORA OPS collecte la position de ce téléphone pendant un trajet, '
          'y compris lorsque l’écran est verrouillé, pour que l’exploitation '
          'suive le bus en temps réel. iOS affiche un indicateur pendant '
          'tout le suivi.\n\n'
          'La collecte commence à « Marquer le bus parti » et s’arrête à '
          '« Marquer l’arrivée ». Aucune position n’est collectée en dehors '
          'd’un trajet.',
    );
    return true;
  }

  return KoraDialogs.confirm(
    context,
    title: 'Utilisation de votre position',
    description:
        'KORA OPS collecte la position de ce téléphone pendant un trajet, '
        'y compris lorsque l’écran est verrouillé ou l’application en '
        'arrière-plan. Une notification reste affichée pendant tout le '
        'suivi.\n\n'
        'Elle permet à l’exploitation KORA Express de suivre le bus en '
        'temps réel, de « Marquer le bus parti » jusqu’à « Marquer '
        'l’arrivée » — où la collecte s’arrête. Aucune position n’est '
        'collectée en dehors d’un trajet ni partagée avec d’autres '
        'utilisateurs.\n\n'
        'Sur l’écran suivant, autorisez la localisation « pendant '
        'l’utilisation de l’application ».',
    confirmLabel: 'Continuer',
    cancelLabel: 'Non merci',
  );
}
