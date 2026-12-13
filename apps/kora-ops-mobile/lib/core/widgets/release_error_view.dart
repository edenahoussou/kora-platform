import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';

/// Remplace l'écran gris muet de Flutter en release quand une page ne peut
/// pas se dessiner.
///
/// Le convoyeur voit un message clair au lieu d'une page grise. Hors
/// production ([showDetails]), la cause technique s'affiche aussi : sur
/// certains téléphones (Infinix…) les journaux de l'app sont masqués, et
/// une capture d'écran devient alors le seul moyen de la retrouver.
class ReleaseErrorView extends StatelessWidget {
  const ReleaseErrorView({
    required this.details,
    required this.showDetails,
    super.key,
  });

  final FlutterErrorDetails details;
  final bool showDetails;

  @override
  Widget build(BuildContext context) {
    final String summary = details.exceptionAsString();
    final String where = details.context?.toDescription() ?? '';

    return Material(
      color: const Color(0xFFF4F5F7),
      child: SafeArea(
        child: SingleChildScrollView(
          padding: const EdgeInsets.all(24),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: <Widget>[
              const Icon(
                Icons.error_outline_rounded,
                size: 40,
                color: Color(0xFF9B1C2C),
              ),
              const SizedBox(height: 12),
              const Text(
                'Cet écran n’a pas pu s’afficher.',
                style: TextStyle(
                  fontSize: 18,
                  fontWeight: FontWeight.w800,
                  color: Color(0xFF001D4E),
                ),
              ),
              const SizedBox(height: 6),
              const Text(
                'Revenez en arrière puis réessayez. Si cela se reproduit, '
                'faites une capture de cet écran pour l’équipe KORA.',
                style: TextStyle(fontSize: 14, color: Color(0xFF5B6473)),
              ),
              if (showDetails) ...<Widget>[
                const SizedBox(height: 16),
                SelectableText(
                  <String>[
                    summary,
                    if (where.isNotEmpty) where,
                    ..._topFrames(details.stack),
                  ].join('\n'),
                  style: const TextStyle(
                    fontSize: 11,
                    fontFamily: 'monospace',
                    color: Color(0xFF3A4250),
                  ),
                ),
              ],
            ],
          ),
        ),
      ),
    );
  }

  /// Les premières lignes utiles de la pile (celles de l'app d'abord).
  static List<String> _topFrames(StackTrace? stack) {
    if (stack == null) return const <String>[];
    final List<String> lines = stack
        .toString()
        .split('\n')
        .where((String l) => l.trim().isNotEmpty)
        .toList();
    final List<String> app = lines
        .where((String l) => l.contains('kora_ops_mobile'))
        .take(6)
        .toList();

    return app.isNotEmpty ? app : lines.take(6).toList();
  }

  /// Branche cette vue à la place de l'écran d'erreur par défaut, en
  /// release et en profil seulement (le debug garde l'écran rouge
  /// détaillé de Flutter).
  static void install({required bool showDetails}) {
    if (kDebugMode) return;
    ErrorWidget.builder = (FlutterErrorDetails details) =>
        ReleaseErrorView(details: details, showDetails: showDetails);
  }
}
