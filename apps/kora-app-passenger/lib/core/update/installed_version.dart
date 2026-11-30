import 'package:package_info_plus/package_info_plus.dart';

import 'app_version.dart';

/// La version que porte l'application en cours d'exécution.
///
/// Derrière une interface parce que c'est la moitié de la comparaison :
/// la tester sans l'empaqueter dans un vrai bundle est la seule façon de
/// vérifier qu'une app à jour ne se voit rien proposer.
abstract class InstalledVersion {
  Future<AppVersion?> current();
}

/// Lit la version déclarée par le bundle natif.
///
/// Sur iOS, `version` vient de `CFBundleShortVersionString` et
/// `buildNumber` de `CFBundleVersion` — tous deux remplis depuis le
/// `pubspec.yaml` au moment du build. Comparer la boutique à ce que le
/// bundle déclare vraiment, et non à une constante recopiée dans le
/// code, évite qu'elles divergent en silence.
class PackageInstalledVersion implements InstalledVersion {
  const PackageInstalledVersion();

  @override
  Future<AppVersion?> current() async {
    try {
      final info = await PackageInfo.fromPlatform();
      final build = info.buildNumber.trim();

      return AppVersion.tryParse(
        build.isEmpty ? info.version : '${info.version}+$build',
      );
    } on Exception {
      // Sans version installée, il n'y a rien à comparer : on se tait.
      return null;
    }
  }
}
