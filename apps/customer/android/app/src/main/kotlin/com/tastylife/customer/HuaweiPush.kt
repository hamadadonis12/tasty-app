package com.tastylife.customer

import android.content.Context
import android.os.Bundle
import com.huawei.hms.push.HmsMessageService
import com.huawei.hms.push.RemoteMessage

/**
 * Huawei Push Kit, for Huawei phones without Google services.
 *
 * The token itself is fetched in MainActivity (channel tastylife/huawei_push).
 * Huawei can also hand the app a new token later, through this service: it is
 * kept on the phone and passed to the Dart side if the app is open, which
 * sends it to the API. Notifications are shown by the phone itself.
 */
object HuaweiPushBridge {
    private const val PREFS = "tastylife.huawei_push"
    private const val TOKEN = "token"

    /** Set by MainActivity while the app is open. */
    @Volatile
    var listener: ((method: String, arguments: Any?) -> Unit)? = null

    fun storeToken(context: Context, token: String) {
        context.getSharedPreferences(PREFS, Context.MODE_PRIVATE).edit().putString(TOKEN, token).apply()
    }

    fun storedToken(context: Context): String? =
        context.getSharedPreferences(PREFS, Context.MODE_PRIVATE).getString(TOKEN, null)
}

class TastyHmsService : HmsMessageService() {
    override fun onNewToken(token: String?) {
        if (token.isNullOrEmpty()) return
        HuaweiPushBridge.storeToken(applicationContext, token)
        HuaweiPushBridge.listener?.invoke("onNewToken", token)
    }

    override fun onNewToken(token: String?, bundle: Bundle?) {
        onNewToken(token)
    }

    override fun onMessageReceived(message: RemoteMessage?) {
        if (message == null) return
        HuaweiPushBridge.listener?.invoke(
            "onMessage",
            mapOf(
                "title" to message.notification?.title,
                "body" to message.notification?.body,
                "data" to (message.dataOfMap ?: emptyMap<String, String>()),
            ),
        )
    }
}
