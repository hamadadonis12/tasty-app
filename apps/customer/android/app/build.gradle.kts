import java.util.Properties

plugins {
    id("com.android.application")
    id("kotlin-android")
    // The Flutter Gradle Plugin must be applied after the Android and Kotlin Gradle plugins.
    id("dev.flutter.flutter-gradle-plugin")
}

/*
 * The Google Maps key, read from android/local.properties.
 *
 * Not committed, and not in the manifest in source: a key baked into a
 * manifest is extractable from every APK ever built, and an unrestricted one
 * is a billable resource somebody else can spend. Empty when the file is
 * absent, which is the normal case - the app then renders its honest map
 * fallback instead of a grey watermarked rectangle.
 *
 * See docs/demo/google-maps-setup.md.
 */
val localProperties = Properties().apply {
    val file = rootProject.file("local.properties")
    if (file.exists()) file.inputStream().use { load(it) }
}

val googleMapsApiKey: String =
    (localProperties.getProperty("GOOGLE_MAPS_API_KEY") ?: System.getenv("GOOGLE_MAPS_API_KEY") ?: "")

android {
    namespace = "com.tastylife.customer"
    compileSdk = flutter.compileSdkVersion
    ndkVersion = flutter.ndkVersion

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }

    kotlinOptions {
        jvmTarget = JavaVersion.VERSION_17.toString()
    }

    defaultConfig {
        // TODO: Specify your own unique Application ID (https://developer.android.com/studio/build/application-id.html).
        applicationId = "com.tastylife.customer"
        // You can update the following values to match your application needs.
        // For more information, see: https://flutter.dev/to/review-gradle-config.
        minSdk = flutter.minSdkVersion
        targetSdk = flutter.targetSdkVersion
        versionCode = flutter.versionCode
        versionName = flutter.versionName

        // Substituted into AndroidManifest.xml, so the key is never in source.
        manifestPlaceholders["googleMapsApiKey"] = googleMapsApiKey
    }

    buildTypes {
        release {
            /*
             * A release build that says it has Maps must actually have a key.
             *
             * Shipping without one produces a grey rectangle with a
             * watermark, which reads as a broken app rather than a missing
             * setup step - so this fails the build instead, loudly, at the
             * one moment somebody can still fix it. A build that intends to
             * run without Maps simply does not pass the dart-define, and the
             * app renders its fallback.
             */
            if (project.hasProperty("requireGoogleMaps") && googleMapsApiKey.isEmpty()) {
                throw GradleException(
                    "GOOGLE_MAPS_API_KEY is missing. Put it in android/local.properties " +
                        "or the environment. See docs/demo/google-maps-setup.md."
                )
            }

            // TODO: Add your own signing config for the release build.
            // Signing with the debug keys for now, so `flutter run --release` works.
            signingConfig = signingConfigs.getByName("debug")
        }
    }
}

flutter {
    source = "../.."
}
