package com.tastylife.driver

import android.Manifest
import android.content.pm.PackageManager
import android.os.Build
import android.os.Bundle
import androidx.core.app.ActivityCompat
import androidx.core.content.ContextCompat
import com.huawei.hms.aaid.HmsInstanceId
import io.flutter.embedding.android.FlutterActivity
import io.flutter.embedding.engine.FlutterEngine
import io.flutter.plugin.common.MethodChannel

class MainActivity : FlutterActivity() {
    private var huaweiChannel: MethodChannel? = null
    private var pendingPermission: MethodChannel.Result? = null

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        // Before any offer arrives, so Huawei's Push Kit and Firebase find
        // the channels they are told to use (OfferAlerts.kt).
        OfferAlerts.createChannels(this)
    }

    override fun onResume() {
        super.onResume()
        // The app rings for an offer itself while it is on screen.
        OfferAlerts.appVisible = true
        OfferAlerts.cancel(this)
    }

    override fun onPause() {
        OfferAlerts.appVisible = false
        super.onPause()
    }

    // The app itself never shows over the lock screen (security review M4):
    // an offer on a locked phone opens OfferActivity, which asks for the
    // phone's code before this screen appears.

    override fun configureFlutterEngine(flutterEngine: FlutterEngine) {
        super.configureFlutterEngine(flutterEngine)

        // Whether offers can ring and open full screen, and the settings page
        // that fixes it (lib/services/offer_alert_settings.dart).
        MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "tastylife/offer_alerts").setMethodCallHandler { call, result ->
            when (call.method) {
                "status" -> result.success(
                    mapOf(
                        "notifications" to OfferAlerts.notificationsAllowed(this),
                        "fullScreen" to OfferAlerts.fullScreenAllowed(this),
                    ),
                )
                "openSettings" -> {
                    try {
                        startActivity(OfferAlerts.settingsIntent(this))
                        result.success(true)
                    } catch (e: Exception) {
                        result.success(false)
                    }
                }
                else -> result.notImplemented()
            }
        }

        // Whether this build has a Google Maps key (lib/services/maps_key.dart).
        // The key reaches the manifest from android/local.properties; an
        // empty one would draw a grey map, so the app shows its "Map
        // unavailable" card instead.
        MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "tastylife/maps").setMethodCallHandler { call, result ->
            when (call.method) {
                "hasKey" -> result.success(hasMapsKey())
                else -> result.notImplemented()
            }
        }

        // Huawei Push Kit (see HuaweiPush.kt and packages/tastylife_push).
        val channel = MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "tastylife/huawei_push")
        huaweiChannel = channel
        HuaweiPushBridge.listener = { method, arguments ->
            runOnUiThread { huaweiChannel?.invokeMethod(method, arguments) }
        }

        channel.setMethodCallHandler { call, result ->
            when (call.method) {
                "token" -> huaweiToken(call.argument<String>("appId") ?: "", result)
                "requestPermission" -> requestNotificationPermission(result)
                else -> result.notImplemented()
            }
        }
    }

    override fun onDestroy() {
        HuaweiPushBridge.listener = null
        huaweiChannel = null
        super.onDestroy()
    }

    /** The manifest's com.google.android.geo.API_KEY, set and not empty. */
    private fun hasMapsKey(): Boolean =
        try {
            val info = packageManager.getApplicationInfo(packageName, PackageManager.GET_META_DATA)
            val key = info.metaData?.getString("com.google.android.geo.API_KEY")
            !key.isNullOrBlank()
        } catch (e: Exception) {
            false
        }

    /** The HMS SDK blocks while it asks Huawei's servers, so off the main thread. */
    private fun huaweiToken(appId: String, result: MethodChannel.Result) {
        Thread {
            try {
                val token = HmsInstanceId.getInstance(applicationContext).getToken(appId, "HCM")
                // Older Huawei systems deliver the token later, to TastyHmsService.
                val known = if (token.isNullOrEmpty()) HuaweiPushBridge.storedToken(applicationContext) else token
                if (!known.isNullOrEmpty()) HuaweiPushBridge.storeToken(applicationContext, known)
                runOnUiThread { result.success(known) }
            } catch (e: Exception) {
                runOnUiThread { result.error("huawei_token", e.message, null) }
            }
        }.start()
    }

    /** Android 13+ asks; earlier versions allow notifications by default. */
    private fun requestNotificationPermission(result: MethodChannel.Result) {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU ||
            ContextCompat.checkSelfPermission(this, Manifest.permission.POST_NOTIFICATIONS) == PackageManager.PERMISSION_GRANTED
        ) {
            result.success(true)
            return
        }
        pendingPermission?.success(false)
        pendingPermission = result
        ActivityCompat.requestPermissions(this, arrayOf(Manifest.permission.POST_NOTIFICATIONS), PERMISSION_REQUEST)
    }

    override fun onRequestPermissionsResult(requestCode: Int, permissions: Array<out String>, grantResults: IntArray) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults)
        if (requestCode == PERMISSION_REQUEST) {
            pendingPermission?.success(grantResults.firstOrNull() == PackageManager.PERMISSION_GRANTED)
            pendingPermission = null
        }
    }

    private companion object {
        const val PERMISSION_REQUEST = 4711
    }
}
