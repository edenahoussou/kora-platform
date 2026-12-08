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




android {
    namespace = "com.koraexpress.ops_mobile"
    compileSdk = flutter.compileSdkVersion
    ndkVersion = flutter.ndkVersion

    compileOptions {
        isCoreLibraryDesugaringEnabled = true
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }

    // AGP 9 désactive `resValues` par défaut : sans cette ligne, le
    // `resValue("string", "app_name", ...)` des productFlavors ci-dessous
    // échoue à la configuration (« contains custom resource values, but
    // the feature is disabled »).
    buildFeatures {
        resValues = true
    }

    defaultConfig {
        // TODO: Specify your own unique Application ID (https://developer.android.com/studio/build/application-id.html).
        applicationId = "com.koraexpress.ops_mobile"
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

    buildTypes {
        release {
            // TODO: Add your own signing config for the release build.
            // Signing with the debug keys for now, so `flutter run --release` works.
            signingConfig = signingConfigs.getByName("release")
        }
    }

    // Deux variantes installables EN PARALLÈLE sur un même appareil : un
    // convoyeur qui teste staging ne doit pas perdre l'app de production
    // (identifiants différents = deux installations distinctes, deux jeux
    // de données, deux icônes différenciées par `app_name`).
    //
    // Le `--flavor` ne choisit QUE l'identité Android. L'URL d'API reste
    // portée par `--dart-define=ENV=...` (voir AppConfig) : les deux
    // doivent être cohérents à chaque build, d'où les commandes de
    // référence dans README.md § Builds installables en parallèle.
    flavorDimensions += "env"

    productFlavors {
        create("prod") {
            dimension = "env"
            // applicationId INCHANGÉ (`com.koraexpress.ops_mobile`) : c'est
            // l'identité déjà enregistrée dans Firebase et déjà installée
            // sur les terminaux. La suffixer forcerait une réinstallation
            // de tout le parc et un nouveau client Firebase.
            resValue("string", "app_name", "KORA OPS")
        }
        create("staging") {
            dimension = "env"
            applicationIdSuffix = ".staging"
            resValue("string", "app_name", "KORA OPS Staging")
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
