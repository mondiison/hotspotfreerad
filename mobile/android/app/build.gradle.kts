plugins {
    id("com.android.application")
    // The Flutter Gradle Plugin must be applied after the Android and Kotlin Gradle plugins.
    id("dev.flutter.flutter-gradle-plugin")
    id("com.google.gms.google-services")
}

android {
    namespace = "com.hotspotfreerad.mobile"
    compileSdk = flutter.compileSdkVersion
    // Pinned to the NDK version already installed on this machine (Sdk/ndk/)
    // rather than flutter.ndkVersion's default (28.2.13676358) -- letting
    // Gradle auto-download that one via sdkmanager failed here, and nothing
    // in this app actually needs a specific NDK version itself.
    ndkVersion = "30.0.16248370"

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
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
        create("operator") {
            dimension = "app"
            applicationId = "com.hotspotfreerad.mobile"
        }
        create("customer") {
            dimension = "app"
            applicationId = "com.hotspotfreerad.customer"
        }
    }

    buildTypes {
        release {
            // TODO: Add your own signing config for the release build.
            // Signing with the debug keys for now, so `flutter run --release` works.
            signingConfig = signingConfigs.getByName("debug")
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
