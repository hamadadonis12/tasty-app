package com.tastylife.driver

import android.Manifest
import android.annotation.SuppressLint
import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.media.AudioAttributes
import android.media.RingtoneManager
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.provider.Settings
import androidx.core.app.NotificationCompat
import androidx.core.app.NotificationManagerCompat
import androidx.core.content.ContextCompat

/**
 * New delivery offers that a driver cannot miss (RM-47).
 *
 * The API sends an offer to Android phones as a high-priority data message
 * (apps/push-notifications/src/senders/fcm.ts) and this builds the
 * notification itself, because one that Firebase displays can do none of
 * the following:
 * - its own channel, at high importance, with sound and a long vibration;
 * - the sound repeats until the driver looks (FLAG_INSISTENT), and the
 *   notification goes away when the offer runs out;
 * - full screen over the lock screen, turning the screen on, where Android
 *   allows it: always up to Android 13, and from Android 14 once the driver
 *   has allowed it (the dashboard asks);
 * - tapping it opens the app, which shows the offer.
 *
 * While the app is on screen nothing is posted: the app rings for the offer
 * itself (OfferAlert in Dart), and a second sound on top would only confuse.
 * Huawei phones without Google services get the offer from Push Kit, which
 * displays it on the same channel.
 */
object OfferAlerts {
    const val OFFERS_CHANNEL = "delivery_offers"
    const val UPDATES_CHANNEL = "driver_updates"

    private const val OFFER_TYPE = "offer.created"

    /** One offer at a time: a newer one replaces the older. */
    private const val NOTIFICATION_ID = 4712

    private val VIBRATION = longArrayOf(0, 800, 400, 800, 400, 800)

    /** Set by MainActivity: true while the app is on screen. */
    @Volatile
    var appVisible = false

    /** Safe to call again: Android keeps a channel's first settings, and the driver's changes to them. */
    fun createChannels(context: Context) {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.O) return
        val manager = notificationManager(context) ?: return

        val offers = NotificationChannel(
            OFFERS_CHANNEL,
            context.getString(R.string.offers_channel_name),
            NotificationManager.IMPORTANCE_HIGH,
        ).apply {
            description = context.getString(R.string.offers_channel_description)
            enableVibration(true)
            vibrationPattern = VIBRATION
            enableLights(true)
            lockscreenVisibility = Notification.VISIBILITY_PUBLIC
            setSound(
                RingtoneManager.getDefaultUri(RingtoneManager.TYPE_NOTIFICATION),
                AudioAttributes.Builder()
                    .setUsage(AudioAttributes.USAGE_NOTIFICATION)
                    .setContentType(AudioAttributes.CONTENT_TYPE_SONIFICATION)
                    .build(),
            )
        }

        // Everything else Firebase displays (a cancelled delivery, a document
        // to renew), named in the manifest as Firebase's default channel.
        val updates = NotificationChannel(
            UPDATES_CHANNEL,
            context.getString(R.string.updates_channel_name),
            NotificationManager.IMPORTANCE_DEFAULT,
        ).apply {
            description = context.getString(R.string.updates_channel_description)
        }

        manager.createNotificationChannels(listOf(offers, updates))
    }

    /** A Firebase message, as OfferPushReceiver hears it. Only offers are acted on. */
    fun onPush(context: Context, extras: Bundle) {
        if (extras.getString("type") != OFFER_TYPE) return

        // Sent with a notification block (an older server): Firebase displays
        // it, and a second one here would ring twice.
        if (extras.keySet().any { it.startsWith("gcm.notification.") || it.startsWith("gcm.n.") }) return

        if (appVisible) return

        show(
            context,
            title = extras.getString("title"),
            body = extras.getString("body"),
            ttlSeconds = extras.getString("ttl_seconds")?.toLongOrNull(),
        )
    }

    // The permission is checked first, in notificationsAllowed().
    @SuppressLint("MissingPermission")
    fun show(context: Context, title: String?, body: String?, ttlSeconds: Long?) {
        if (!notificationsAllowed(context)) return
        createChannels(context)

        // OfferActivity, not the app: only it may show over the lock screen,
        // and it asks for the phone's code before the app opens.
        val open = Intent(context, OfferActivity::class.java).apply {
            flags = Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP
            putExtra(OfferActivity.EXTRA_TITLE, title)
            putExtra(OfferActivity.EXTRA_BODY, body)
            if (ttlSeconds != null) putExtra(OfferActivity.EXTRA_TTL_SECONDS, ttlSeconds)
        }
        val pending = PendingIntent.getActivity(
            context,
            NOTIFICATION_ID,
            open,
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE,
        )

        val heading = title ?: context.getString(R.string.offer_fallback_title)
        val text = body ?: context.getString(R.string.offer_fallback_body)

        val builder = NotificationCompat.Builder(context, OFFERS_CHANNEL)
            .setSmallIcon(R.drawable.ic_notification)
            .setColor(ContextCompat.getColor(context, R.color.notification_accent))
            .setContentTitle(heading)
            .setContentText(text)
            .setStyle(NotificationCompat.BigTextStyle().bigText(text))
            // Android 7 and earlier read these from the notification, not a channel.
            .setPriority(NotificationCompat.PRIORITY_MAX)
            .setVibrate(VIBRATION)
            .setSound(RingtoneManager.getDefaultUri(RingtoneManager.TYPE_NOTIFICATION))
            .setVisibility(NotificationCompat.VISIBILITY_PUBLIC)
            .setAutoCancel(true)
            .setContentIntent(pending)
            // Ignored, and shown as an ordinary heads-up notification, where
            // Android does not allow it.
            .setFullScreenIntent(pending, true)

        // Gone, and silent, when the offer is.
        if (ttlSeconds != null && ttlSeconds > 0) builder.setTimeoutAfter(ttlSeconds * 1000)

        val notification = builder.build().apply { flags = flags or Notification.FLAG_INSISTENT }

        try {
            NotificationManagerCompat.from(context).notify(NOTIFICATION_ID, notification)
        } catch (e: SecurityException) {
            // Notifications were turned off between the check and now.
        }
    }

    /** Stops the ringing: the driver has the app open and sees the offer there. */
    fun cancel(context: Context) {
        NotificationManagerCompat.from(context).cancel(NOTIFICATION_ID)
    }

    fun notificationsAllowed(context: Context): Boolean {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU &&
            ContextCompat.checkSelfPermission(context, Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED
        ) {
            return false
        }
        if (!NotificationManagerCompat.from(context).areNotificationsEnabled()) return false

        // The driver may have silenced the offers channel itself.
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            val channel = notificationManager(context)?.getNotificationChannel(OFFERS_CHANNEL)
            if (channel != null && channel.importance < NotificationManager.IMPORTANCE_DEFAULT) return false
        }
        return true
    }

    /** Android 14 and later only lets an app open full screen once the person allows it. */
    fun fullScreenAllowed(context: Context): Boolean {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.UPSIDE_DOWN_CAKE) return true
        return notificationManager(context)?.canUseFullScreenIntent() ?: true
    }

    private fun notificationManager(context: Context): NotificationManager? =
        context.getSystemService(Context.NOTIFICATION_SERVICE) as? NotificationManager

    /** The settings page that fixes what stops offers from ringing. */
    fun settingsIntent(context: Context): Intent {
        val intent = when {
            !notificationsAllowed(context) && Build.VERSION.SDK_INT >= Build.VERSION_CODES.O ->
                Intent(Settings.ACTION_APP_NOTIFICATION_SETTINGS)
                    .putExtra(Settings.EXTRA_APP_PACKAGE, context.packageName)
            !fullScreenAllowed(context) && Build.VERSION.SDK_INT >= Build.VERSION_CODES.UPSIDE_DOWN_CAKE ->
                Intent(Settings.ACTION_MANAGE_APP_USE_FULL_SCREEN_INTENT, Uri.parse("package:${context.packageName}"))
            else ->
                Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.parse("package:${context.packageName}"))
        }
        return intent.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
    }
}

/**
 * Hears every Firebase message, as Firebase's own receivers do (declared
 * the same way in the manifest), including with the app closed: Android
 * starts the app's process for it. Only offers are acted on.
 */
class OfferPushReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        val extras = intent.extras ?: return
        OfferAlerts.onPush(context, extras)
    }
}
