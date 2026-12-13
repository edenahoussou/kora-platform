import 'package:flutter/widgets.dart';

import '../../../../app/router/root_navigator_key.dart';
import '../../../../core/services/kora_dialogs.dart';

/// Message d'explication exigé par Google Play avant la demande de
/// localisation (« prominent disclosure ») : quelle donnée, pourquoi, et
/// qu'elle est collectée même app fermée. Montré juste avant la boîte de
/// dialogue système ; `false` si le convoyeur refuse.
Future<bool> showLocationDisclosure() async {
  final BuildContext? context = rootNavigatorKey.currentContext;
  if (context == null) return true;

  return KoraDialogs.confirm(
    context,
    title: 'Utilisation de votre position',
    description:
        'KORA OPS collecte la position de ce téléphone pendant les trajets, '
        'même lorsque l’application est fermée ou non utilisée.\n\n'
        'Elle permet à l’exploitation KORA Express de suivre le bus en '
        'temps réel, de « Marquer le bus parti » jusqu’à « Marquer '
        'l’arrivée ». Aucune position n’est collectée en dehors d’un trajet '
        'ni partagée avec d’autres utilisateurs.\n\n'
        'Sur l’écran suivant, choisissez « Toujours autoriser ».',
    confirmLabel: 'Continuer',
    cancelLabel: 'Non merci',
  );
}
