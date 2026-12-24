package com.tastylife.customer

import android.Manifest
import android.annotation.SuppressLint
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.graphics.Bitmap
import android.graphics.BitmapFactory
import android.net.Uri
import android.os.Build
import android.text.format.DateFormat
import android.view.View
import android.widget.RemoteViews
import androidx.core.app.NotificationCompat
import androidx.core.app.NotificationManagerCompat
import androidx.core.content.ContextCompat
import java.util.Date

/**
 * Fills the order card's views - the home screen widget's (order_widget.xml)
 * and the ongoing notification's (order_card_notification.xml) use the same
 * view ids - in the iPhone Live Activity's layout:
 *
 *   restaurant name                                   TastyLife logo
 *   status sentence
 *   02:29 – 02:44 (large, bold)                       [On time]
 *   [=====][===  ][     ]  three-part bar
 *   driver initial  first name / "model | plate"      [Track order]
 *   (before a driver: restaurant logo  TL-3Z6MEN       [Track order])
 *
 * [glass] is the home screen widget's frosted glass look: "On time" in
 * orange rather than ink.
 */
object OrderCardViews {
    /** Logos are drawn small: a widget and a notification cap their bitmaps. */
    private const val LOGO_PX = 96

    fun fill(context: Context, views: RemoteViews, order: OrderWidgetStore.Order, compact: Boolean = false, glass: Boolean = false) {
        views.setTextViewText(R.id.card_restaurant, order.restaurant)
        views.setTextViewText(R.id.card_headline, order.headline)

        // The arrival window, in the phone's 12- or 24-hour clock.
        val from = order.etaFrom
        val to = order.etaTo
        if (from != null && to != null) {
            val format = DateFormat.getTimeFormat(context)
            views.setTextViewText(R.id.card_window, "${format.format(Date(from * 1000))} – ${format.format(Date(to * 1000))}")
            views.setViewVisibility(R.id.card_window, View.VISIBLE)
        } else {
            views.setViewVisibility(R.id.card_window, View.GONE)
        }

        when (order.onTime) {
            true -> {
                views.setTextViewText(R.id.card_chip, OrderWidgetStore.label(context, "onTime", R.string.order_card_on_time))
                views.setInt(R.id.card_chip, "setBackgroundResource", if (glass) R.drawable.order_widget_chip_on_time else R.drawable.order_card_chip_on_time)
                if (glass) views.setTextColor(R.id.card_chip, 0xFF0A0A0A.toInt())
                views.setViewVisibility(R.id.card_chip, View.VISIBLE)
            }
            false -> {
                views.setTextViewText(R.id.card_chip, OrderWidgetStore.label(context, "late", R.string.order_card_late))
                views.setInt(R.id.card_chip, "setBackgroundResource", R.drawable.order_card_chip_late)
                if (glass) views.setTextColor(R.id.card_chip, 0xFFFFFFFF.toInt())
                views.setViewVisibility(R.id.card_chip, View.VISIBLE)
            }
            null -> views.setViewVisibility(R.id.card_chip, View.GONE)
        }

        // Parts before the current one are full, the current one partly.
        val segments = intArrayOf(R.id.card_segment_1, R.id.card_segment_2, R.id.card_segment_3)
        for ((index, id) in segments.withIndex()) {
            val filled = when {
                index < order.step -> 100
                index == order.step -> (order.stepFraction * 100).toInt().coerceIn(0, 100)
                else -> 0
            }
            views.setProgressBar(id, 100, filled, false)
        }

        if (compact) return

        logo(context, order.appLogoAsset)?.let { views.setImageViewBitmap(R.id.card_app_logo, it) }

        val driver = order.driverName
        if (!driver.isNullOrBlank()) {
            // The driver: an initial in a circle (no driver photos yet),
            // first name, and "model | plate" when on file.
            views.setTextViewText(R.id.card_avatar, driver.take(1).uppercase())
            views.setViewVisibility(R.id.card_avatar, View.VISIBLE)
            views.setViewVisibility(R.id.card_restaurant_logo, View.GONE)
            views.setTextViewText(R.id.card_person, driver)
            val vehicle = listOfNotNull(order.vehicleModel?.takeIf { it.isNotBlank() }, order.plate?.takeIf { it.isNotBlank() })
                .joinToString(" | ")
            views.setTextViewText(R.id.card_detail, vehicle)
            views.setViewVisibility(R.id.card_detail, if (vehicle.isEmpty()) View.GONE else View.VISIBLE)
        } else {
            // Before a driver: the restaurant's logo and the order reference.
            views.setViewVisibility(R.id.card_avatar, View.GONE)
            val restaurantLogo = logo(context, order.logoAsset) ?: logo(context, order.appLogoAsset)
            if (restaurantLogo != null) {
                views.setImageViewBitmap(R.id.card_restaurant_logo, restaurantLogo)
                views.setViewVisibility(R.id.card_restaurant_logo, View.VISIBLE)
            } else {
                views.setViewVisibility(R.id.card_restaurant_logo, View.GONE)
            }
            views.setTextViewText(R.id.card_person, order.reference)
            views.setViewVisibility(R.id.card_detail, View.GONE)
        }

        views.setTextViewText(R.id.card_track, OrderWidgetStore.label(context, "track", R.string.order_card_track))
        views.setOnClickPendingIntent(R.id.card_track, open(context, order.deepLink, 2))
    }

    /** Opens the app at [link]; Flutter hands the link to OrderDeepLinks. */
    fun open(context: Context, link: String, requestCode: Int): PendingIntent {
        val intent = Intent(Intent.ACTION_VIEW, Uri.parse(link), context, MainActivity::class.java)
            .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP)
        return PendingIntent.getActivity(
            context,
            requestCode,
            intent,
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE,
        )
    }

    private val logos = HashMap<String, Bitmap>()

    /**
     * A logo bundled with the app ("assets/logos/burger-lab.png"), read from
     * the app's own Flutter assets and made small; null when missing.
     */
    fun logo(context: Context, asset: String?): Bitmap? {
        if (asset.isNullOrBlank()) return null
        logos[asset]?.let { return it }
        return try {
            val path = "flutter_assets/$asset"
            val bounds = BitmapFactory.Options().apply { inJustDecodeBounds = true }
            context.assets.open(path).use { BitmapFactory.decodeStream(it, null, bounds) }
            var sample = 1
            while (bounds.outWidth / (sample * 2) >= LOGO_PX && bounds.outHeight / (sample * 2) >= LOGO_PX) sample *= 2
            val decoded = context.assets.open(path).use {
                BitmapFactory.decodeStream(it, null, BitmapFactory.Options().apply { inSampleSize = sample })
            } ?: return null
            val side = maxOf(decoded.width, decoded.height).coerceAtLeast(1)
            val scale = LOGO_PX.toFloat() / side
            val small = if (scale < 1f) {
                Bitmap.createScaledBitmap(decoded, (decoded.width * scale).toInt().coerceAtLeast(1), (decoded.height * scale).toInt().coerceAtLeast(1), true)
            } else {
                decoded
            }
            logos[asset] = small
            small
        } catch (e: Exception) {
            null
        }
    }
}

/**
 * The ongoing order notification in the card's layout: a custom view (the
 * compact one in the shade, the full card when expanded and on the lock
 * screen). Drawn here for the open app (channel tastylife/order_card from
 * lib/services/live_order_notification.dart) and for order pushes while the
 * app is closed ([OrderPushReceiver]), from what [OrderWidgetStore] holds.
 *
 * The same channel and id as the app's plugin notification
 * (live_order_tracking, 7001), so one replaces the other and the app's
 * "clear" removes either.
 */
object OrderCardNotification {
    const val CHANNEL_ID = "live_order_tracking"
    const val NOTIFICATION_ID = 7001

    /** Show or update the card for the stored order. False when it cannot be shown. */
    @SuppressLint("MissingPermission") // Checked in allowed().
    fun refresh(context: Context, alert: Boolean): Boolean {
        val order = OrderWidgetStore.current(context) ?: return false
        if (!allowed(context)) return false
        ensureChannel(context)

        val small = RemoteViews(context.packageName, R.layout.order_card_notification_small)
        OrderCardViews.fill(context, small, order, compact = true)
        val big = RemoteViews(context.packageName, R.layout.order_card_notification)
        OrderCardViews.fill(context, big, order)

        val window = listOfNotNull(order.etaFrom, order.etaTo).takeIf { it.size == 2 }?.let {
            val format = DateFormat.getTimeFormat(context)
            "${format.format(Date(it[0] * 1000))} – ${format.format(Date(it[1] * 1000))}"
        }

        val notification = NotificationCompat.Builder(context, CHANNEL_ID)
            .setSmallIcon(R.mipmap.ic_launcher)
            .setColor(0xFFFF9930.toInt()) // TastyLife orange
            // Read aloud and shown where custom views are not.
            .setContentTitle(order.headline)
            .setContentText(window ?: order.restaurant)
            .setSubText(order.restaurant)
            .setStyle(NotificationCompat.DecoratedCustomViewStyle())
            .setCustomContentView(small)
            .setCustomBigContentView(big)
            .setCustomHeadsUpContentView(small)
            .setContentIntent(OrderCardViews.open(context, order.deepLink, 3))
            // Pinned for the life of the delivery; a stray swipe does not remove it.
            .setOngoing(true)
            .setAutoCancel(false)
            .setOnlyAlertOnce(!alert)
            .setSilent(!alert)
            .setPriority(NotificationCompat.PRIORITY_HIGH)
            .setCategory(NotificationCompat.CATEGORY_PROGRESS)
            // Lock-screen content fully visible: this is the whole point.
            .setVisibility(NotificationCompat.VISIBILITY_PUBLIC)
            .build()

        return try {
            NotificationManagerCompat.from(context).notify(NOTIFICATION_ID, notification)
            true
        } catch (e: SecurityException) {
            false
        }
    }

    fun cancel(context: Context) {
        NotificationManagerCompat.from(context).cancel(NOTIFICATION_ID)
    }

    private fun allowed(context: Context): Boolean {
        if (!NotificationManagerCompat.from(context).areNotificationsEnabled()) return false
        return Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU ||
            ContextCompat.checkSelfPermission(context, Manifest.permission.POST_NOTIFICATIONS) == PackageManager.PERMISSION_GRANTED
    }

    /** The app's plugin makes this channel; made here too when a push comes first. */
    private fun ensureChannel(context: Context) {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.O) return
        val manager = context.getSystemService(NotificationManager::class.java) ?: return
        if (manager.getNotificationChannel(CHANNEL_ID) != null) return
        val channel = NotificationChannel(CHANNEL_ID, context.getString(R.string.order_card_channel), NotificationManager.IMPORTANCE_HIGH).apply {
            description = context.getString(R.string.order_card_channel_description)
            setSound(null, null)
        }
        manager.createNotificationChannel(channel)
    }
}
