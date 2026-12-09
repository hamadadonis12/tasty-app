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
    // flutter_local_notifications 23 is built against Android 17 (API 37).
    compileSdk = 37
    ndkVersion = flutter.ndkVersion

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
        // Required by flutter_local_notifications (the lock-screen order card).
        isCoreLibraryDesugaringEnabled = true
    }

    defaultConfig {
        // The store identity; never change it after the first release.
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

    /*
     * Store builds are signed with the TastyLife upload key (audits CA-12,
     * DA-02), read from android/key.properties - which is never committed.
     * Without that file a release build falls back to the debug key so
     * `flutter run --release` still works on a laptop, and says so.
     */
    // `java` inside android {} is the Java extension, not the package.
    val keyProperties = Properties()
    val keyFile = rootProject.file("key.properties")
    if (keyFile.exists()) {
        keyFile.inputStream().use { keyProperties.load(it) }
    }

    signingConfigs {
        if (keyFile.exists()) {
            create("release") {
                keyAlias = keyProperties.getProperty("keyAlias")
                keyPassword = keyProperties.getProperty("keyPassword")
                storeFile = file(keyProperties.getProperty("storeFile"))
                storePassword = keyProperties.getProperty("storePassword")
            }
        }
    }

    buildTypes {
        release {
            signingConfig = if (keyFile.exists()) {
                signingConfigs.getByName("release")
            } else {
                logger.warn("android/key.properties is missing: this release build is signed with the DEBUG key and cannot go to the store.")
                signingConfigs.getByName("debug")
            }
        }
    }
}

kotlin {
    compilerOptions {
        jvmTarget = org.jetbrains.kotlin.gradle.dsl.JvmTarget.JVM_17
    }
}

flutter {
    source = "../.."
}

dependencies {
    // Huawei Push Kit, for Huawei phones without Google services
    // (HuaweiPush.kt). Firebase comes in through the Flutter plugin.
    implementation("com.huawei.hms:push:6.12.0.300")
    implementation("androidx.core:core-ktx:1.13.1")
    coreLibraryDesugaring("com.android.tools:desugar_jdk_libs:2.1.4")
}

// A release build without the upload key stops instead of quietly signing
// with the debug key, whose private half is public: anyone could then ship
// an "update" to phones that installed it (security review L2). Building one
// on purpose, for a local test only: flutter build apk --release
// -PallowDebugSigning (Gradle property). Debug builds are unaffected.
val releaseKeyMissing = !rootProject.file("key.properties").exists()
val debugSigningAllowed = project.hasProperty("allowDebugSigning")
tasks.configureEach {
    if ((name == "packageRelease" || name == "signReleaseBundle") && releaseKeyMissing && !debugSigningAllowed) {
        doFirst {
            throw GradleException(
                "android/key.properties is missing: a release build would be signed with the public debug key. " +
                    "Add the upload key (docs/ops/mobile-release.md) or pass -PallowDebugSigning for a local test build.",
            )
        }
    }
}
