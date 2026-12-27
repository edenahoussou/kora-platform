import 'package:flutter/widgets.dart';
import 'package:posthog_flutter/posthog_flutter.dart';

/// Racine de capture du session replay PostHog.
///
/// `PostHogWidget` doit être un ancêtre de l'arbre à enregistrer : on
/// l'installe au-dessus de l'app. Ce widget neutre garde l'import
/// `posthog_flutter` confiné au module analytics (le reste de l'app n'y touche
/// pas) et n'active la capture que si [enabled] est vrai — sinon il rend
/// l'enfant tel quel, sans surcoût.
class AnalyticsCaptureScope extends StatelessWidget {
  const AnalyticsCaptureScope({
    super.key,
    required this.enabled,
    required this.child,
  });

  /// Vrai quand l'analytics est actif (une clé est configurée).
  final bool enabled;

  final Widget child;

  @override
  Widget build(BuildContext context) {
    if (!enabled) return child;
    return PostHogWidget(child: child);
  }
}
