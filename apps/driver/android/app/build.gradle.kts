import java.util.Base64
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

/*
 * The CPU types this APK carries native code for (staging report P1, as the
 * customer app since QA TL-013).
 *
 * Exactly the ones Flutter built its engine for (`--target-platform`; by
 * default arm, arm64 and x64). Driver build 11 had an x86_64 folder holding
 * only a plugin's libraries, without libflutter.so and libapp.so, so it would
 * close at once on 64-bit x86 devices (some Chromebooks, emulators). Now such
 * an APK has no x86_64 folder and those devices run its ARM code; the
 * default build includes x86_64 in full.
 */
val flutterAbis: List<String> = run {
    val abiFor = mapOf("android-arm" to "armeabi-v7a", "android-arm64" to "arm64-v8a", "android-x64" to "x86_64")
    val targets = (project.findProperty("target-platform") as String?)
        ?.split(",")?.map { it.trim() }?.filter { it.isNotEmpty() }
        ?: listOf("android-arm", "android-arm64", "android-x64")
    targets.mapNotNull { abiFor[it] }.ifEmpty { abiFor.values.toList() }
}
val splitPerAbi = (project.findProperty("split-per-abi") as String?) == "true"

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

        // Native code only for the CPUs Flutter built for (P1). Not with
        // --split-per-abi, where Flutter makes one APK per CPU itself.
        if (!splitPerAbi) {
            ndk {
                abiFilters.clear()
                abiFilters.addAll(flutterAbis)
            }
        }
    }

    // Needed for the Firebase resources above.
    buildFeatures {
        resValues = true
    }

    /*
     * One TastyLife upload key signs every release build of both apps
     * (staging report P7: builds 11 and 15 were each signed with a debug
     * key, so build 15 would not install over build 11). The key comes from
     * android/key.properties or, when there is none, from the environment:
     * TASTYLIFE_ANDROID_KEYSTORE (the .jks path), TASTYLIFE_ANDROID_KEYSTORE_PASSWORD,
     * TASTYLIFE_ANDROID_KEY_ALIAS and TASTYLIFE_ANDROID_KEY_PASSWORD. Neither
     * is ever committed. A release build without it stops (below), rather
     * than quietly signing with the public debug key. docs/ops/mobile-release.md.
     */
    // `java` inside android {} is the Java extension, not the package.
    val keyProperties = Properties()
    val keyFile = rootProject.file("key.properties")
    if (keyFile.exists()) {
        keyFile.inputStream().use { keyProperties.load(it) }
    }
    val signing: Map<String, String?> = mapOf(
        "storeFile" to (keyProperties.getProperty("storeFile") ?: System.getenv("TASTYLIFE_ANDROID_KEYSTORE")),
        "storePassword" to (keyProperties.getProperty("storePassword") ?: System.getenv("TASTYLIFE_ANDROID_KEYSTORE_PASSWORD")),
        "keyAlias" to (keyProperties.getProperty("keyAlias") ?: System.getenv("TASTYLIFE_ANDROID_KEY_ALIAS")),
        "keyPassword" to (
            keyProperties.getProperty("keyPassword")
                ?: System.getenv("TASTYLIFE_ANDROID_KEY_PASSWORD")
                ?: System.getenv("TASTYLIFE_ANDROID_KEYSTORE_PASSWORD")
            ),
    )
    val releaseKeyGiven = keyFile.exists() || !System.getenv("TASTYLIFE_ANDROID_KEYSTORE").isNullOrBlank()

    if (releaseKeyGiven) {
        // A value missing, or a path to no file, says so plainly (QA TL-022)
        // instead of an obscure signing error.
        val from = if (keyFile.exists()) "android/key.properties" else "the TASTYLIFE_ANDROID_* settings"
        val missing = signing.filterValues { it.isNullOrBlank() }.keys
        if (missing.isNotEmpty()) {
            throw GradleException("$from is missing ${missing.joinToString()}. See docs/ops/mobile-release.md.")
        }
        val store = file(signing.getValue("storeFile")!!)
        if (!store.exists()) {
            throw GradleException("$from points at ${store.path}, which does not exist. See docs/ops/mobile-release.md.")
        }
    }

    signingConfigs {
        if (releaseKeyGiven) {
            create("release") {
                keyAlias = signing.getValue("keyAlias")
                keyPassword = signing.getValue("keyPassword")
                storeFile = file(signing.getValue("storeFile")!!)
                storePassword = signing.getValue("storePassword")
            }
        }
    }

    buildTypes {
        release {
            signingConfig = if (releaseKeyGiven) {
                signingConfigs.getByName("release")
            } else {
                logger.warn("No upload key (android/key.properties or TASTYLIFE_ANDROID_KEYSTORE): this release build is signed with the DEBUG key and cannot go to the store.")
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
val releaseKeyMissing = !rootProject.file("key.properties").exists() &&
    System.getenv("TASTYLIFE_ANDROID_KEYSTORE").isNullOrBlank()
val debugSigningAllowed = project.hasProperty("allowDebugSigning")
tasks.configureEach {
    if ((name == "packageRelease" || name == "signReleaseBundle") && releaseKeyMissing && !debugSigningAllowed) {
        doFirst {
            throw GradleException(
                "No upload key (android/key.properties or TASTYLIFE_ANDROID_KEYSTORE): a release build would be signed with the public debug key. " +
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
                runCatching { String(Base64.getDecoder().decode(entry), Charsets.UTF_8) }.getOrNull()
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
