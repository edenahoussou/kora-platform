# KORA OPS Mobile (P501)

Application Flutter terrain pour chauffeurs bus, convoyeurs et agences KORA EXPRESS (manifestes, embarquement, impression, synchronisation). Ce n'est pas KORA Driver (Ride).

Documentation complète : voir **[document.md](document.md)**.

## Démarrage rapide

```bash
flutter --version   # Flutter 3.x / Dart 3.x requis
flutter pub get

# Génération de code (si des modèles Freezed/json_serializable sont ajoutés)
dart run build_runner build --delete-conflicting-outputs

flutter analyze
flutter test
flutter run --dart-define=ENV=dev
```

## Widgetbook

```bash
cd widgetbook
flutter pub get
flutter run -t lib/main.dart
```

## Environnements

```bash
flutter run --dart-define=ENV=dev
flutter run --dart-define=ENV=staging
flutter run --dart-define=ENV=prod
```

## Builds installables en parallèle

Deux `productFlavors` Android (voir `android/app/build.gradle.kts`) donnent
deux identifiants distincts, donc **deux installations coexistantes** sur un
même appareil, avec des libellés différents sur le lanceur :

| Flavor | `applicationId` | Libellé |
| --- | --- | --- |
| `prod` | `com.koraexpress.ops_mobile` | KORA OPS |
| `staging` | `com.koraexpress.ops_mobile.staging` | KORA OPS Staging |

Le flavor ne choisit que l'identité Android : l'URL d'API vient de
`--dart-define=ENV=...`. **Les deux doivent être cohérents**, sans quoi on
obtient une app étiquetée « Staging » qui tape sur la production.

```bash
# Staging — terminal téléphone (scan caméra, PDF de confirmation)
flutter build apk --release --flavor staging \
  --dart-define=ENV=staging --dart-define=TERMINAL_MODE=phone

# Production — terminal P501 (scan gâchette, imprimante thermique)
flutter build apk --release --flavor prod --dart-define=ENV=prod
```

Les APK sortent dans `build/app/outputs/flutter-apk/app-<flavor>-release.apk`.

### Firebase

Chaque `applicationId` doit avoir son client déclaré, sinon le build échoue
sur `processStagingReleaseGoogleServices` (`No matching client found for
package name`). `android/app/google-services.json` ne couvre aujourd'hui que
`com.koraexpress.ops_mobile` (projet `kora-express-10daf`).

**Voie recommandée — même projet Firebase.** Enregistrer
`com.koraexpress.ops_mobile.staging` comme seconde app Android du projet
`kora-express-10daf`, puis **retélécharger** `google-services.json` : le
fichier contient alors les deux clients, le plugin Gradle choisit celui qui
correspond au flavor. Un seul fichier, à sa place actuelle
(`android/app/google-services.json`), et rien à changer côté backend — les
identifiants de service du serveur restent ceux du même projet.

**Voie alternative — projet Firebase séparé pour staging.** Meilleure
isolation (jetons push, Analytics et Crashlytics de test hors de la
production), mais le `google-services.json` du projet de staging va alors
dans `android/app/src/staging/google-services.json`, et le backend de
staging doit utiliser le compte de service de CE projet, sinon ses pushs
partent vers des jetons inconnus.

Empreintes du certificat de signature, à renseigner dans Firebase si
Google Sign-In / Dynamic Links / Phone Auth sont utilisés (inutile pour FCM
seul) — keystore de release `kora-ops` :

```
SHA-1    5C:3C:27:F8:21:BF:3F:99:AD:43:09:AF:A1:C4:21:73:0A:10:C9:45
SHA-256  22:5C:EB:65:BE:3F:BD:47:B0:ED:1A:E2:EE:98:8F:C1:AA:84:54:50:38:75:DB:74:CE:40:C4:2C:C8:9C:6A:6F
```
