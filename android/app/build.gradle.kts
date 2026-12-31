import java.util.Properties

plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.android")
    id("org.jetbrains.kotlin.plugin.compose")
}

// An organisation's own builds: android/private.properties (git-ignored; see README.md, "Building your
// own apps") overrides any cms.* key in gradle.properties, and android/private-res/ (also git-ignored)
// replaces resources such as the launcher icon (mipmap-*/ic_launcher.png).
val privateProps = Properties().apply {
    val f = rootProject.file("private.properties")
    if (f.exists()) f.inputStream().use { load(it) }
}
// The version (cms.versionName, cms.versionCode) always comes from gradle.properties, so each release moves it on.
fun cms(key: String): String = privateProps.getProperty("cms.$key")?.takeUnless { key.startsWith("version") }
    ?: (project.findProperty("cms.$key") as String?) ?: ""
val privateRes = rootProject.file("private-res")

// The Play Store upload key: android/keystore.properties (never committed; see PLAY_STORE.md)
// names the key file and its passwords. Without it a release build is made unsigned.
val keystoreProps = Properties().apply {
    val f = rootProject.file("keystore.properties")
    if (f.exists()) f.inputStream().use { load(it) }
}
fun quoted(s: String): String = "\"" + s.replace("\\", "\\\\").replace("\"", "\\\"") + "\""
// An Android string resource treats ' and " specially: "St. Mary's" must be written St. Mary\'s.
fun resString(s: String): String = s.replace("\\", "\\\\").replace("'", "\\'").replace("\"", "\\\"")

android {
    namespace = "org.casemanagement.app"
    compileSdk = 36

    defaultConfig {
        applicationId = cms("appId")
        minSdk = 26
        targetSdk = 36
        versionCode = cms("versionCode").toInt()
        versionName = cms("versionName")
        buildConfigField("String", "DEFAULT_SERVER", quoted(cms("defaultServer")))
        buildConfigField("String", "SPOKEN_NAME", quoted(cms("spokenName")))
        buildConfigField("String", "SIGNIN_TITLE", quoted(cms("signinTitle")))
        resValue("string", "app_name", resString(cms("displayName")))
        // 4.39.0: Sign in with Microsoft returns to <app id>://sso (lower-case, as the website requires).
        val ssoScheme = cms("appId").lowercase()
        // The website refuses any other app id (sso.php), so a build that could never sign in with Microsoft stops here.
        if (ssoScheme.length > 100 || !Regex("^[a-z][a-z0-9-]*(\\.[a-z0-9-]+)+$").matches(ssoScheme)) {
            throw GradleException("cms.appId (gradle.properties or private.properties) cannot be used: in lower case it must match ^[a-z][a-z0-9-]*(\\.[a-z0-9-]+)+\$ " +
                "(letters, digits and hyphens in parts joined by dots, starting with a letter; no underscores) and be at most 100 characters, " +
                "or Sign in with Microsoft cannot return to the app.")
        }
        manifestPlaceholders["ssoScheme"] = ssoScheme
        buildConfigField("String", "SSO_SCHEME", quoted(ssoScheme))
        testInstrumentationRunner = "androidx.test.runner.AndroidJUnitRunner"
    }

    signingConfigs {
        if (keystoreProps.getProperty("storeFile") != null) {
            create("upload") {
                storeFile = rootProject.file(keystoreProps.getProperty("storeFile"))
                storePassword = keystoreProps.getProperty("storePassword")
                keyAlias = keystoreProps.getProperty("keyAlias")
                keyPassword = keystoreProps.getProperty("keyPassword")
            }
        }
    }

    buildTypes {
        release {
            signingConfigs.findByName("upload")?.let { signingConfig = it }
            isMinifyEnabled = true
            isShrinkResources = true
            proguardFiles(getDefaultProguardFile("proguard-android-optimize.txt"), "proguard-rules.pro")
        }
    }
    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }
    kotlinOptions { jvmTarget = "17" }
    buildFeatures {
        compose = true
        buildConfig = true
    }
    testOptions {
        unitTests.isReturnDefaultValues = true
        // 4.49.0: times are shown in the phone's own zone; the tests that leave the zone to the machine are run
        // with the site's default zone, so they give the same answer on any machine (CI runs in UTC).
        unitTests.all { it.systemProperty("user.timezone", "America/Chicago") }
    }
    // The build types' resources win over main's, so a private icon replaces the built-in one.
    if (privateRes.isDirectory) {
        sourceSets.getByName("debug").res.srcDir(privateRes)
        sourceSets.getByName("release").res.srcDir(privateRes)
    }
}

dependencies {
    val composeBom = platform("androidx.compose:compose-bom:2024.06.00")
    implementation(composeBom)
    implementation("androidx.core:core-ktx:1.13.1")
    implementation("androidx.activity:activity-compose:1.9.2")
    implementation("androidx.lifecycle:lifecycle-viewmodel-compose:2.8.2")
    implementation("androidx.lifecycle:lifecycle-runtime-compose:2.8.2")
    implementation("androidx.navigation:navigation-compose:2.8.0")
    implementation("androidx.compose.ui:ui")
    implementation("androidx.compose.material3:material3")
    implementation("androidx.compose.material:material-icons-core")
    implementation("androidx.security:security-crypto:1.1.0")
    implementation("androidx.biometric:biometric:1.1.0")
    // 4.39.0: Sign in with Microsoft opens in a Custom Tab.
    implementation("androidx.browser:browser:1.9.0")
    implementation("org.jetbrains.kotlinx:kotlinx-coroutines-android:1.8.1")
    // 4.49.1: the equipment label scanner. The camera is AndroidX CameraX and the QR code is read by
    // ZXing's core, on the phone (both Apache 2.0): no Google Play services and no ML Kit, so another
    // organisation can build the app from open libraries alone.
    implementation("androidx.camera:camera-camera2:1.7.0")
    implementation("androidx.camera:camera-lifecycle:1.7.0")
    implementation("androidx.camera:camera-view:1.7.0")
    implementation("com.google.zxing:core:3.5.4")
    testImplementation("junit:junit:4.13.2")
    testImplementation("org.json:json:20240303")
}
