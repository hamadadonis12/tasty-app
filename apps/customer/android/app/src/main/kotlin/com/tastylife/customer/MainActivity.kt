package com.tastylife.customer

import android.Manifest
import android.content.pm.PackageManager
import android.os.Build
import androidx.core.app.ActivityCompat
import androidx.core.content.ContextCompat
import com.huawei.hms.aaid.HmsInstanceId
import io.flutter.embedding.android.FlutterActivity
import io.flutter.embedding.engine.FlutterEngine
import io.flutter.plugin.common.MethodCall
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

        // The home screen widget (OrderWidget.kt, lib/services/order_widget.dart).
        MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "tastylife/order_widget").setMethodCallHandler { call, result ->
            val labels = labelsOf(call.argument<Map<String, Any?>>("labels"))
            when (call.method) {
                "update" -> {
                    val order = orderOf(call)
                    if (order == null) {
                        result.error("order_widget", "orderId missing", null)
                        return@setMethodCallHandler
                    }
                    OrderWidgetStore.save(applicationContext, order, labels)
                    OrderWidgetProvider.refreshAll(applicationContext)
                    result.success(null)
                }
                "clear" -> {
                    OrderWidgetStore.clear(applicationContext, labels)
                    OrderWidgetProvider.refreshAll(applicationContext)
                    result.success(null)
                }
                else -> result.notImplemented()
            }
        }

        // The ongoing order notification in the card's layout (OrderCardViews.kt,
        // lib/services/live_order_notification.dart). "show" answers false when
        // the phone does not allow it; the app then shows its plain one.
        MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "tastylife/order_card").setMethodCallHandler { call, result ->
            when (call.method) {
                "show" -> {
                    val order = orderOf(call)
                    if (order == null) {
                        result.success(false)
                        return@setMethodCallHandler
                    }
                    OrderWidgetStore.save(applicationContext, order, labelsOf(call.argument<Map<String, Any?>>("labels")))
                    OrderWidgetProvider.refreshAll(applicationContext)
                    result.success(OrderCardNotification.refresh(applicationContext, call.argument<Boolean>("alert") == true))
                }
                "clear" -> {
                    OrderCardNotification.cancel(applicationContext)
                    result.success(null)
                }
                else -> result.notImplemented()
            }
        }
    }

    /**
     * The card's fields as the app sends them: the Live Activity's state
     * (LiveOrderCardContent.toActivityState) plus orderId and the logos.
     */
    private fun orderOf(call: MethodCall): OrderWidgetStore.Order? {
        val orderId = call.argument<String>("orderId")
        if (orderId.isNullOrEmpty()) return null
        return OrderWidgetStore.Order(
            orderId = orderId,
            restaurant = call.argument<String>("restaurant") ?: "",
            headline = call.argument<String>("headline") ?: "",
            status = call.argument<String>("status") ?: "",
            step = call.argument<Number>("step")?.toInt() ?: 0,
            stepFraction = call.argument<Number>("stepFraction")?.toDouble() ?: 0.0,
            etaFrom = call.argument<Number>("etaFrom")?.toLong(),
            etaTo = call.argument<Number>("etaTo")?.toLong(),
            onTime = call.argument<Boolean>("onTime"),
            driverName = call.argument<String>("driverName"),
            vehicleModel = call.argument<String>("vehicleModel"),
            plate = call.argument<String>("plate"),
            reference = call.argument<String>("reference") ?: "",
            deepLink = call.argument<String>("deepLink") ?: "tastylife://open/order/$orderId",
            logoAsset = call.argument<String>("logoAsset"),
            appLogoAsset = call.argument<String>("appLogoAsset"),
        )
    }

    private fun labelsOf(raw: Map<String, Any?>?): Map<String, String>? =
        raw?.mapNotNull { (key, value) -> (value as? String)?.let { key to it } }?.toMap()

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
