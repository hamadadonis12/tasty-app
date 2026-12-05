package com.tastylife.driver

import android.Manifest
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Build
import android.os.Bundle
import android.view.WindowManager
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
        showOverLockScreenFor(intent)
    }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        setIntent(intent)
        showOverLockScreenFor(intent)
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

    override fun onStop() {
        super.onStop()
        // Over the lock screen for that one offer only: the next time the
        // phone is locked, it asks for the code as usual.
        showOverLockScreen(false)
    }

    /**
     * Opened from an offer's full-screen notification on a locked phone: the
     * offer shows over the lock screen and the screen turns on, so the driver
     * can answer in time.
     */
    private fun showOverLockScreenFor(intent: Intent?) {
        if (intent == null || !intent.getBooleanExtra(OfferAlerts.EXTRA_OFFER, false)) return
        intent.removeExtra(OfferAlerts.EXTRA_OFFER)
        showOverLockScreen(true)
    }

    private fun showOverLockScreen(on: Boolean) {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O_MR1) {
            setShowWhenLocked(on)
            setTurnScreenOn(on)
        } else {
            @Suppress("DEPRECATION")
            val flags = WindowManager.LayoutParams.FLAG_SHOW_WHEN_LOCKED or WindowManager.LayoutParams.FLAG_TURN_SCREEN_ON
            if (on) window.addFlags(flags) else window.clearFlags(flags)
        }
    }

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
