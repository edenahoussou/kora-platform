# Mettre à jour KORA OPS Mobile sans Play Store

KORA OPS Mobile se met à jour seule, sans Play Store (MEZ-150) : on dépose
un APK dans le back-office et chaque terminal le propose, le télécharge,
vérifie son empreinte et l'installe. Ce runbook sert tant que l'app n'est
pas distribuée par le Play Store, et ensuite pour les terminaux gérés hors
store.

Ce qui déclenche la mise à jour, c'est **le dépôt de l'APK dans le
back-office**. Un push sur GitHub ne publie rien : aucun workflow ne
compile l'APK OPS (`ci-flutter.yml` ne fait que les tests).

## Prérequis, une seule fois

1. **Clé de signature.** `apps/kora-ops-mobile/android/key.properties`
   (gitignoré) pointe vers le keystore de release (`kora-ops-release.jks`,
   alias `kora-ops`). Tous les APK doivent être signés avec cette clé :
   Android refuse d'installer une mise à jour signée par une autre. Garder
   une copie du keystore et de ses mots de passe hors du poste (coffre de
   secrets). Perdue, plus aucune mise à jour ne passe : il faudrait
   désinstaller l'app sur chaque terminal.
2. **Première installation sur chaque terminal**, au choix :
   - par USB : `adb install kora-ops-mobile-<version>.apk` ;
   - depuis le navigateur du terminal :
     `https://<domaine>/downloads/apps/kora-ops-mobile` (dernière version
     publiée sur cet environnement).
3. **Autorisation d'installer.** À la première mise à jour, Android demande
   d'autoriser KORA OPS à « installer des applications inconnues ». L'agent
   accepte une fois (ou on l'active dans Paramètres → Applications →
   KORA OPS).

Un terminal dont l'APK installé a été compilé avec `DISTRIBUTION=play`, ou
signé avec une autre clé, ne peut pas se mettre à jour ainsi : le
réinstaller une fois à la main. C'est le cas des P501 équipés avant le
26/11/2026 (APK signé « AGS Inos ») : Android refuse alors l'installation
avec `INSTALL_FAILED_UPDATE_INCOMPATIBLE`.

1. Ouvrir l'app et vérifier que tout est synchronisé (embarquements,
   ventes) : la désinstallation efface les données locales.
2. Désinstaller KORA OPS (Paramètres → Applications, ou
   `adb uninstall com.koraexpress.ops_mobile`).
3. Installer le nouvel APK, puis se reconnecter et relier le terminal.

Vérifier la clé d'un APK installé :
`adb shell pm path com.koraexpress.ops_mobile`, `adb pull` du chemin, puis
`apksigner verify --print-certs` (le certificat attendu est
`CN=KORA EXPRESS, OU=KORA OPS Mobile`).

## À chaque nouvelle version

### 1. Monter la version

Dans `apps/kora-ops-mobile/pubspec.yaml`, ligne `version:` :

```yaml
version: 1.0.1+3
```

- `1.0.1` : version affichée (semver).
- `3` : numéro de build. Il doit **toujours augmenter** : le back-office
  refuse un numéro déjà publié, et le terminal ne propose que les builds
  plus récents que le sien.

### 2. Compiler l'APK

Depuis `apps/kora-ops-mobile`, **sans** `--dart-define=DISTRIBUTION=play` :
ce drapeau coupe la mise à jour intégrée et retire la permission
d'installer.

```powershell
flutter build apk --release --dart-define=ENV=prod --dart-define=TERMINAL_MODE=phone
```

- `ENV` : `prod` pour les terminaux de production, `staging` pour la recette.
  L'APK n'interroge que le serveur de son environnement.
- `TERMINAL_MODE` : `phone` (scan caméra, PDF) ou `p501` (scanner et
  imprimante du P501, valeur par défaut). Le mode est figé dans l'APK.
  **Une release part sur tous les terminaux OPS** : tant que l'app ne
  détecte pas seule le P501, publier le mode qu'utilise le parc.

L'APK sort dans `build/app/outputs/flutter-apk/app-release.apk`. Le
renommer, par exemple `kora-ops-mobile-1.0.1+3-prod.apk`.

Vérifier la signature si besoin :

```powershell
& "$env:LOCALAPPDATA\Android\Sdk\build-tools\<version>\apksigner.bat" verify --print-certs kora-ops-mobile-1.0.1+3-prod.apk
```

### 3. Publier dans le back-office

Sur l'environnement visé (production ou staging, le même que `ENV`) :
**Administration → Releases** (`/administration/releases`).

| Champ | Valeur |
|---|---|
| Application | KORA OPS Mobile (`ops_mobile`) |
| Package APK | le fichier compilé |
| Version | `1.0.1` (même valeur que `pubspec.yaml`) |
| Build number | `3` (même valeur que `pubspec.yaml`) |
| Notes de version | ce qui change, en phrases courtes pour les agents |
| Mise à jour obligatoire | à cocher si les versions antérieures ne doivent plus servir |

La release est publiée dès l'envoi. Une release erronée s'archive depuis
la même page.

### 4. Ce qui se passe sur les terminaux

- L'app interroge `GET /api/v1/apps/ops-mobile/update` au lancement et à
  chaque retour au premier plan.
- Mise à jour **obligatoire** : écran bloquant jusqu'à l'installation.
- Sinon : l'agent peut choisir « Plus tard » ; la proposition revient
  24 h après.
- L'APK est téléchargé, son empreinte vérifiée, puis l'installeur Android
  s'ouvre ; l'agent confirme.

### 5. Contrôler

- Dans le back-office : la page Terminaux montre la version de l'app de
  chaque appareil, remontée par l'app à ses appels suivants.
- Sur un terminal : Paramètres Android → Applications → KORA OPS →
  version. Par USB :
  `adb shell dumpsys package com.koraexpress.ops_mobile | findstr versionName`.

## Quand l'app passera par le Play Store

Le build Play Store se compile avec `--dart-define=DISTRIBUTION=play` : la
mise à jour intégrée y est coupée (Google l'interdit). Si Google re-signe
l'app (Play App Signing) avec une clé différente, les terminaux installés
par APK ne pourront pas être mis à jour par le Play Store : il faudra les
désinstaller et réinstaller depuis le store.
