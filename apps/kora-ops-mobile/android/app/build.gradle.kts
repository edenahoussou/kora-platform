import java.util.Base64
import java.util.Properties
import java.io.FileInputStream









plugins {
    id("com.android.application")
    // The Flutter Gradle Plugin must be applied after the Android and Kotlin Gradle plugins.
    id("dev.flutter.flutter-gradle-plugin")
    id("com.google.gms.google-services")
}


val keystoreProperties = Properties()
val keystorePropertiesFile = rootProject.file("key.properties")
if (keystorePropertiesFile.exists()) {
    keystoreProperties.load(FileInputStream(keystorePropertiesFile))
}




// Build Play Store : `--dart-define=DISTRIBUTION=play` (voir
// AppConfig.isPlayStore). Flutter transmet les dart-defines à Gradle en
// base64, séparés par des virgules.
val isPlayStoreBuild: Boolean = (project.findProperty("dart-defines") as String?)
    ?.split(",")
    ?.map { String(Base64.getDecoder().decode(it)) }
    ?.contains("DISTRIBUTION=play")
    ?: false

android {
    namespace = "com.koraexpress.ops_mobile"
    compileSdk = flutter.compileSdkVersion
    ndkVersion = flutter.ndkVersion

    compileOptions {
        isCoreLibraryDesugaringEnabled = true
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }

    defaultConfig {
        // TODO: Specify your own unique Application ID (https://developer.android.com/studio/build/application-id.html).
        // Le Play Store a son propre identifiant ; les APK hors store
        // (P501, staging) gardent l'ancien pour continuer à se mettre à jour.
        applicationId =
            if (isPlayStoreBuild) "com.koraexpress.opsmobile" else "com.koraexpress.ops_mobile"
        // You can update the following values to match your application needs.
        // For more information, see: https://flutter.dev/to/review-gradle-config.
        minSdk = flutter.minSdkVersion
        targetSdk = flutter.targetSdkVersion
        versionCode = flutter.versionCode
        versionName = flutter.versionName
    }

    signingConfigs {
        create("release") {
            keyAlias = keystoreProperties.getProperty("keyAlias")
            keyPassword = keystoreProperties.getProperty("keyPassword")
            storeFile = keystoreProperties.getProperty("storeFile")?.let { file(it) }
            storePassword = keystoreProperties.getProperty("storePassword")
        }
    }

    if (isPlayStoreBuild) {
        // Retire REQUEST_INSTALL_PACKAGES, interdit sans mise à jour hors store.
        sourceSets.getByName("release").manifest.srcFile("src/play/AndroidManifest.xml")
    }

    buildTypes {
        release {
            // TODO: Add your own signing config for the release build.
            // Signing with the debug keys for now, so `flutter run --release` works.
            signingConfig = signingConfigs.getByName("release")
        }
    }
}

kotlin {
    compilerOptions {
        jvmTarget = org.jetbrains.kotlin.gradle.dsl.JvmTarget.JVM_17
    }
}

dependencies {
    // ContextCompat.registerReceiver(..., flags) — utilisé par
    // MainActivity pour le canal natif du scanner P501 (voir sa
    // docstring). Version explicite plutôt que de compter sur ce que
    // Flutter apporte transitivement, pour être sûr que cette surcharge
    // (androidx.core 1.9.0+) est bien disponible.
    implementation("androidx.core:core-ktx:1.13.1")
    // Requis par flutter_local_notifications.
    coreLibraryDesugaring("com.android.tools:desugar_jdk_libs:2.1.4")
}

flutter {
    source = "../.."
}
