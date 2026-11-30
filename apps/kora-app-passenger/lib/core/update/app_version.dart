/// Une version de l'application, comparée **nombre par nombre**.
///
/// Comparer deux versions comme des chaînes de caractères paraît suffire
/// jusqu'au jour où `1.0.10` passe avant `1.0.9`, et où l'app cesse
/// d'annoncer les mises à jour sans que personne ne comprenne pourquoi.
/// On lit donc chaque segment comme un entier.
///
/// La forme attendue est celle de `pubspec.yaml` : `1.0.0+19`, où le
/// nombre après `+` est le numéro de build. Les deux parties comptent —
/// une correction publiée sans changer `1.0.0` n'augmente que le build,
/// et c'est pourtant bien une version plus récente.
class AppVersion implements Comparable<AppVersion> {
  const AppVersion(this.segments, {this.build = 0});

  /// Lit `1.0.0+19`, `1.0.0`, `1.0` ou `v1.0.0`.
  ///
  /// Rend `null` sur ce qui ne se lit pas : une chaîne vide, du texte,
  /// un format que personne n'avait prévu. Le contrôle de version se tait
  /// alors, plutôt que de comparer n'importe quoi — personne ne doit se
  /// voir réclamer une mise à jour à cause d'un champ mal rempli.
  static AppVersion? tryParse(String? raw) {
    final text = raw?.trim();
    if (text == null || text.isEmpty) return null;

    // `v1.2.3` reste lisible : les pages de release le notent souvent
    // ainsi, et refuser ce `v` n'apporterait rien.
    final cleaned = text.startsWith('v') || text.startsWith('V')
        ? text.substring(1)
        : text;

    final parts = cleaned.split('+');
    final numbers = parts.first.split('.');
    final segments = <int>[];

    for (final number in numbers) {
      final value = int.tryParse(number.trim());
      if (value == null || value < 0) return null;
      segments.add(value);
    }

    if (segments.isEmpty) return null;

    final build = parts.length > 1 ? int.tryParse(parts[1].trim()) : 0;
    if (build == null || build < 0) return null;

    return AppVersion(segments, build: build);
  }

  /// `1`, `0`, `0` pour `1.0.0`.
  final List<int> segments;

  /// Le numéro de build, après le `+`. Zéro quand il n'y en a pas.
  final int build;

  /// Vrai si cette version est postérieure à [other].
  bool isNewerThan(AppVersion other) => compareTo(other) > 0;

  @override
  int compareTo(AppVersion other) {
    // Deux versions n'ont pas forcément le même nombre de segments :
    // `1.1` vaut `1.1.0`, et le segment manquant vaut donc zéro.
    final length = segments.length > other.segments.length
        ? segments.length
        : other.segments.length;

    for (var i = 0; i < length; i++) {
      final mine = i < segments.length ? segments[i] : 0;
      final theirs = i < other.segments.length ? other.segments[i] : 0;
      if (mine != theirs) return mine.compareTo(theirs);
    }

    return build.compareTo(other.build);
  }

  @override
  String toString() =>
      build == 0 ? segments.join('.') : '${segments.join('.')}+$build';
}
