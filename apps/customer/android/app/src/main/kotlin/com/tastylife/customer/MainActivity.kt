package com.tastylife.customer

import android.Manifest
import android.content.pm.PackageManager
import android.os.Build
import androidx.core.app.ActivityCompat
import androidx.core.content.ContextCompat
import com.huawei.hms.aaid.HmsInstanceId
import io.flutter.embedding.android.FlutterActivity
import io.flutter.embedding.engine.FlutterEngine
import io.flutter.plugin.common.MethodChannel

class MainActivity : FlutterActivity() {
    private var huaweiChannel: MethodChannel? = null
    private var pendingPermission: MethodChannel.Result? = null

    override fun configureFlutterEngine(flutterEngine: FlutterEngine) {
        super.configureFlutterEngine(flutterEngine)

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
