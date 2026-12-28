import java.util.Properties

plugins {
    id("com.android.application")
    // The Flutter Gradle Plugin must be applied after the Android and Kotlin Gradle plugins.
    id("dev.flutter.flutter-gradle-plugin")
    id("com.google.gms.google-services")
}

// Security audit (2026-12-12): the release build used to be signed with
// the stock Flutter debug keystore -- a fixed, publicly-known alias/
// password baked into every Android SDK install on Earth. Since this app
// is sideloaded (not distributed via the Play Store, which rejects a
// debug-signed upload outright), that meant anyone could forge an
// "update" APK Android would accept over an already-installed copy, since
// Android only checks that an update's signature matches what's already
// there. android/key.properties (git-ignored, see android/.gitignore --
// never commit it) points at a real keystore generated for this project;
// both this file and key.properties are absent on a fresh clone, so the
// `exists()` check below falls back to debug signing with a loud warning
// rather than a cryptic Gradle failure on a machine that hasn't been
// provisioned with the real keystore yet.
val keystorePropertiesFile = rootProject.file("key.properties")
val keystoreProperties = Properties()
val hasReleaseKeystore = keystorePropertiesFile.exists()
if (hasReleaseKeystore) {
    keystoreProperties.load(keystorePropertiesFile.inputStream())
} else {
    logger.warn(
        "WARNING: android/key.properties not found -- release builds on " +
            "this machine will fall back to debug signing. See CLAUDE.md's " +
            "mobile security-audit entry (2026-12-12) before shipping a " +
            "release build signed this way."
    )
}

android {
    namespace = "com.hotspotfreerad.mobile"
    // flutter_local_notifications needs at least 37 to compile against (2026-12-29).
    compileSdk = maxOf(flutter.compileSdkVersion, 37)
    // Pinned to the NDK version already installed on this machine (Sdk/ndk/)
    // rather than flutter.ndkVersion's default (28.2.13676358) -- letting
    // Gradle auto-download that one via sdkmanager failed here, and nothing
    // in this app actually needs a specific NDK version itself.
    ndkVersion = "30.0.16248370"

    compileOptions {
        // Needed by flutter_local_notifications (2026-12-29).
        isCoreLibraryDesugaringEnabled = true
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }

    // AGP 8+ disables resValue generation by default -- needed for the
    // per-flavor app_name below (confirmed live: omitting this fails the
    // whole Gradle configure step with "Product Flavor ... contains
    // custom resource values, but the feature is disabled").
    buildFeatures {
        resValues = true
    }

    defaultConfig {
        // Overridden per-flavor below -- every real build must pick one via
        // `flutter run --flavor operator` or `--flavor customer`.
        applicationId = "com.hotspotfreerad.mobile"
        minSdk = flutter.minSdkVersion
        targetSdk = flutter.targetSdkVersion
        // Uses the version code from pubspec.yaml. When using split APKs, 1000 * ABI_VERSION
        // is added automatically by Flutter. (https://developer.android.com/studio/build/configure-apk-splits#configure-APK-versions)
        // You can force using the value of versionCode by specifying the `-P force-version-code-ignoring-abi=true`
        // flag during build.
        versionCode = flutter.versionCode
        versionName = flutter.versionName
    }

    // Two genuinely separate, side-by-side-installable apps from one
    // codebase -- the operator/tenant-staff app (unchanged package name,
    // keeping every existing install/Sanctum-session valid) and the new
    // customer app. Each flavor needs its own google-services.json in
    // app/src/<flavorName>/google-services.json for the Google Services
    // plugin applied above to resolve.
    flavorDimensions += "app"
    productFlavors {
        // Direct live report: both flavors showed as "mobile" on the home
        // screen (the one shared AndroidManifest.xml's literal
        // android:label, applied identically regardless of flavor) --
        // indistinguishable even though they're genuinely separate,
        // side-by-side-installable apps with different applicationIds.
        // resValue is the standard per-flavor way to vary a manifest
        // resource without needing a second manifest file; the manifest
        // itself now references @string/app_name instead of a literal.
        create("operator") {
            dimension = "app"
            applicationId = "com.hotspotfreerad.mobile"
            resValue("string", "app_name", "MMS Radius Business")
        }
        create("customer") {
            dimension = "app"
            applicationId = "com.hotspotfreerad.customer"
            resValue("string", "app_name", "MMS Radius Wi-Fi")
        }
    }

    signingConfigs {
        if (hasReleaseKeystore) {
            create("release") {
                keyAlias = keystoreProperties.getProperty("keyAlias")
                keyPassword = keystoreProperties.getProperty("keyPassword")
                storeFile = file(keystoreProperties.getProperty("storeFile"))
                storePassword = keystoreProperties.getProperty("storePassword")
            }
        }
    }

    buildTypes {
        release {
            signingConfig = if (hasReleaseKeystore) {
                signingConfigs.getByName("release")
            } else {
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
    coreLibraryDesugaring("com.android.tools:desugar_jdk_libs:2.1.4")
}
