import java.util.Properties

plugins {
    id("com.android.application")
    id("kotlin-android")
    // The Flutter Gradle Plugin must be applied after the Android and Kotlin Gradle plugins.
    id("dev.flutter.flutter-gradle-plugin")
}

/*
 * The Google Maps key, read from android/local.properties (or the
 * GOOGLE_MAPS_API_KEY environment variable), as in the customer app.
 *
 * Not committed, and not in the manifest in source: a key baked into a
 * manifest is extractable from every APK ever built, and an unrestricted one
 * is a billable resource somebody else can spend. Empty when absent, which is
 * the normal case - the app then shows its own drawn map instead of a grey
 * watermarked rectangle. See docs/map-first.md.
 */
val localProperties = Properties().apply {
    val file = rootProject.file("local.properties")
    if (file.exists()) file.inputStream().use { load(it) }
}

val googleMapsApiKey: String =
    (localProperties.getProperty("GOOGLE_MAPS_API_KEY") ?: System.getenv("GOOGLE_MAPS_API_KEY") ?: "")

/*
 * Firebase from android/app/google-services.json, as in the customer app
 * (QA TL-023), so push, Crashlytics and Analytics start (close-out B3) when
 * the build was given one: from CI (the DRIVER_GOOGLE_SERVICES_JSON_BASE64
 * secret) or put there by hand on a developer's machine. Never committed
 * (android/.gitignore).
 *
 * Read here rather than with the com.google.gms.google-services plugin, so
 * the build needs no extra plugin: the same string resources the plugin
 * writes (google_app_id, google_api_key, gcm_defaultSenderId, project_id,
 * google_storage_bucket) for this app's package, which Firebase starts from
 * when the app has no --dart-define Firebase settings
 * (packages/tastylife_push FirebaseSettings.start).
 */
val firebaseResources: Map<String, String> = run {
    val file = project.file("google-services.json")
    if (!file.exists()) return@run emptyMap()

    @Suppress("UNCHECKED_CAST")
    val json = groovy.json.JsonSlurper().parse(file) as Map<String, Any?>
    val projectInfo = json["project_info"] as? Map<String, Any?> ?: emptyMap()
    val clients = json["client"] as? List<Map<String, Any?>> ?: emptyList()
    val client = clients.firstOrNull { c ->
        val info = c["client_info"] as? Map<String, Any?>
        val android = info?.get("android_client_info") as? Map<String, Any?>
        android?.get("package_name") == "com.tastylife.driver"
    } ?: throw GradleException(
        "android/app/google-services.json has no Android app com.tastylife.driver. " +
            "Download the file of the driver app from the Firebase console.",
    )
    val info = client["client_info"] as Map<String, Any?>
    val apiKey = (client["api_key"] as? List<Map<String, Any?>>)?.firstOrNull()?.get("current_key") as? String

    listOfNotNull(
        (info["mobilesdk_app_id"] as? String)?.let { "google_app_id" to it },
        apiKey?.let { "google_api_key" to it },
        apiKey?.let { "google_crash_reporting_api_key" to it },
        (projectInfo["project_number"] as? String)?.let { "gcm_defaultSenderId" to it },
        (projectInfo["project_id"] as? String)?.let { "project_id" to it },
        (projectInfo["storage_bucket"] as? String)?.let { "google_storage_bucket" to it },
    ).toMap()
}

android {
    namespace = "com.tastylife.driver"
    compileSdk = flutter.compileSdkVersion
    ndkVersion = flutter.ndkVersion

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }

    defaultConfig {
        // The store identity; never change it after the first release.
        applicationId = "com.tastylife.driver"
        // You can update the following values to match your application needs.
        // For more information, see: https://flutter.dev/to/review-gradle-config.
        minSdk = flutter.minSdkVersion
        targetSdk = flutter.targetSdkVersion
        versionCode = flutter.versionCode
        versionName = flutter.versionName
        manifestPlaceholders["googleMapsApiKey"] = googleMapsApiKey

        // Firebase from google-services.json, when there is one.
        firebaseResources.forEach { (name, value) -> resValue("string", name, value) }
    }

    // Needed for the Firebase resources above.
    buildFeatures {
        resValues = true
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

// Kotlin 2.3 (needed by the Firebase Analytics library) refuses the old
// kotlinOptions.jvmTarget string, as in the customer app.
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

/*
 * Push needs Firebase (staging QA P13, S8). The staging builds had no
 * Firebase settings, so the app never asked to send notifications and no
 * phone token reached the server ("0 with a phone that can receive
 * messages"). A release build now stops when it has none, or when they are
 * for the other environment than APP_ENVIRONMENT says (staging settings in
 * a production build, or the other way round). Put the right files in place
 * with scripts/mobile/firebase-config.sh staging|production first. For a
 * local test build without push only: -PallowNoFirebase.
 */
val firebaseOptional = project.hasProperty("allowNoFirebase")
val firebaseProblem: String? = run {
    val defines: Map<String, String> =
        (project.findProperty("dart-defines") as String?)
            ?.split(",")
            ?.mapNotNull { entry ->
                runCatching { String(java.util.Base64.getDecoder().decode(entry), Charsets.UTF_8) }.getOrNull()
            }
            ?.mapNotNull { pair -> pair.split("=", limit = 2).takeIf { it.size == 2 }?.let { it[0] to it[1] } }
            ?.toMap()
            ?: emptyMap()
    val firebaseProject = firebaseResources["project_id"] ?: defines["FIREBASE_PROJECT_ID"]?.takeIf { it.isNotBlank() }
    val environment = defines["APP_ENVIRONMENT"] ?: ""
    val expected = mapOf("staging" to "tastylife-staging", "production" to "tastylife-prod")[environment]
    when {
        firebaseProject == null ->
            "No Firebase settings: this build would have no push notifications (staging QA P13). " +
                "Run scripts/mobile/firebase-config.sh staging (or production) before building."
        expected != null && firebaseProject != expected ->
            "The Firebase settings are for $firebaseProject, but this is a $environment build (APP_ENVIRONMENT). " +
                "Run scripts/mobile/firebase-config.sh $environment before building."
        else -> null
    }
}
tasks.configureEach {
    if ((name == "packageRelease" || name == "signReleaseBundle") && firebaseProblem != null && !firebaseOptional) {
        doFirst {
            throw GradleException(
                "$firebaseProblem See docs/ops/mobile-release.md. For a local test build without push only: -PallowNoFirebase.",
            )
        }
    }
}
