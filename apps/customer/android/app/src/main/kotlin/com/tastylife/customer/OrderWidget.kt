package com.tastylife.customer

import android.app.PendingIntent
import android.appwidget.AppWidgetManager
import android.appwidget.AppWidgetProvider
import android.content.BroadcastReceiver
import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.net.Uri
import android.text.format.DateFormat
import android.view.View
import android.widget.RemoteViews
import java.util.Date

/**
 * The current order on the home screen, or "No active order" with a button
 * to order.
 *
 * What it shows is kept in the app's own preferences ([OrderWidgetStore]),
 * written by the open app (channel tastylife/order_widget, MainActivity) and,
 * while the app is closed, by the order push itself ([OrderPushReceiver]).
 * Tapping it opens the order (tastylife://open/order/<id>) or the app.
 */
class OrderWidgetProvider : AppWidgetProvider() {
    override fun onUpdate(context: Context, manager: AppWidgetManager, widgetIds: IntArray) {
        for (id in widgetIds) manager.updateAppWidget(id, views(context))
    }

    companion object {
        /** Redraw every TastyLife widget on the home screen. */
        fun refreshAll(context: Context) {
            val manager = AppWidgetManager.getInstance(context)
            val ids = manager.getAppWidgetIds(ComponentName(context, OrderWidgetProvider::class.java))
            if (ids.isEmpty()) return
            val views = views(context)
            for (id in ids) manager.updateAppWidget(id, views)
        }

        private fun views(context: Context): RemoteViews {
            val views = RemoteViews(context.packageName, R.layout.order_widget)
            val order = OrderWidgetStore.current(context)

            if (order == null) {
                views.setViewVisibility(R.id.order_widget_active, View.GONE)
                views.setViewVisibility(R.id.order_widget_empty, View.VISIBLE)
                views.setTextViewText(R.id.order_widget_empty_text, OrderWidgetStore.label(context, "noOrder", R.string.order_widget_no_order))
                views.setTextViewText(R.id.order_widget_order_button, OrderWidgetStore.label(context, "order", R.string.order_widget_order))
                val open = open(context, "tastylife://open/home", 0)
                views.setOnClickPendingIntent(R.id.order_widget_root, open)
                views.setOnClickPendingIntent(R.id.order_widget_order_button, open)
                return views
            }

            views.setViewVisibility(R.id.order_widget_empty, View.GONE)
            views.setViewVisibility(R.id.order_widget_active, View.VISIBLE)
            views.setTextViewText(R.id.order_widget_restaurant, order.restaurant)
            views.setTextViewText(R.id.order_widget_headline, order.headline)
            views.setProgressBar(R.id.order_widget_progress, 100, (order.progress * 100).toInt().coerceIn(0, 100), false)

            val eta = order.etaEpochSeconds
            if (eta != null) {
                val time = DateFormat.getTimeFormat(context).format(Date(eta * 1000))
                val label = OrderWidgetStore.label(context, "arriving", R.string.order_widget_arriving)
                views.setTextViewText(R.id.order_widget_eta, "$label $time")
                views.setViewVisibility(R.id.order_widget_eta, View.VISIBLE)
            } else {
                views.setViewVisibility(R.id.order_widget_eta, View.GONE)
            }

            views.setOnClickPendingIntent(R.id.order_widget_root, open(context, "tastylife://open/order/${Uri.encode(order.orderId)}", 1))
            return views
        }

        /** Opens the app at [link]; Flutter hands the link to OrderDeepLinks. */
        private fun open(context: Context, link: String, requestCode: Int): PendingIntent {
            val intent = Intent(Intent.ACTION_VIEW, Uri.parse(link), context, MainActivity::class.java)
                .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP)
            return PendingIntent.getActivity(
                context,
                requestCode,
                intent,
                PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE,
            )
        }
    }
}

/** What the widget shows, kept between launches. */
object OrderWidgetStore {
    private const val PREFS = "tastylife.order_widget"

    /** After this long without news the order is not shown: it is surely over. */
    private const val STALE_AFTER_MS = 4L * 60 * 60 * 1000

    data class Order(
        val orderId: String,
        val restaurant: String,
        val headline: String,
        val progress: Double,
        val etaEpochSeconds: Long?,
    )

    fun save(
        context: Context,
        orderId: String,
        restaurant: String,
        headline: String,
        progress: Double,
        etaEpochSeconds: Long?,
        labels: Map<String, String>? = null,
    ) {
        val edit = context.getSharedPreferences(PREFS, Context.MODE_PRIVATE).edit()
            .putString("order_id", orderId)
            .putString("restaurant", restaurant)
            .putString("headline", headline)
            .putFloat("progress", progress.toFloat())
            .putLong("updated_at", System.currentTimeMillis())
        if (etaEpochSeconds != null) edit.putLong("eta", etaEpochSeconds) else edit.remove("eta")
        labels?.forEach { (key, value) -> edit.putString("label_$key", value) }
        edit.apply()
    }

    fun clear(context: Context, labels: Map<String, String>? = null) {
        val edit = context.getSharedPreferences(PREFS, Context.MODE_PRIVATE).edit()
            .remove("order_id").remove("restaurant").remove("headline").remove("progress").remove("eta").remove("updated_at")
        labels?.forEach { (key, value) -> edit.putString("label_$key", value) }
        edit.apply()
    }

    fun current(context: Context): Order? {
        val prefs = context.getSharedPreferences(PREFS, Context.MODE_PRIVATE)
        val orderId = prefs.getString("order_id", null) ?: return null
        if (System.currentTimeMillis() - prefs.getLong("updated_at", 0) > STALE_AFTER_MS) return null
        return Order(
            orderId = orderId,
            restaurant = prefs.getString("restaurant", null) ?: "",
            headline = prefs.getString("headline", null) ?: "",
            progress = prefs.getFloat("progress", 0f).toDouble(),
            etaEpochSeconds = if (prefs.contains("eta")) prefs.getLong("eta", 0) else null,
        )
    }

    /** The widget's own words: the app's language when the app sent them, the phone's otherwise. */
    fun label(context: Context, key: String, fallback: Int): String =
        context.getSharedPreferences(PREFS, Context.MODE_PRIVATE).getString("label_$key", null)
            ?: context.getString(fallback)
}

/**
 * The order push, read while the app is closed: the widget follows the order
 * without the app opening. Firebase delivers every message to every receiver
 * of this broadcast; this one only reads it. The lock-screen card is updated
 * from the same push on the Dart side (customerBackgroundMessage).
 */
class OrderPushReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        val extras = intent.extras ?: return
        if (extras.getString("type") != "order.changed") return
        val orderId = extras.getString("order_id") ?: return
        val status = extras.getString("status") ?: return

        if (status == "delivered" || status == "cancelled") {
            OrderWidgetStore.clear(context)
        } else {
            OrderWidgetStore.save(
                context,
                orderId = orderId,
                restaurant = extras.getString("restaurant") ?: "",
                headline = context.getString(headlineFor(status)),
                progress = progressFor(status),
                etaEpochSeconds = extras.getString("eta_at")?.let { parseIso(it) },
            )
        }
        OrderWidgetProvider.refreshAll(context)
    }

    companion object {
        /** The tracking screen's words for each status (TrackingController.orderStatusLabel). */
        fun headlineFor(status: String): Int = when (status) {
            "scheduled" -> R.string.order_status_scheduled
            "placed" -> R.string.order_status_placed
            "accepted" -> R.string.order_status_accepted
            "preparing" -> R.string.order_status_preparing
            "ready" -> R.string.order_status_ready
            "dispatched" -> R.string.order_status_dispatched
            "picked_up" -> R.string.order_status_picked_up
            else -> R.string.order_status_following
        }

        /** The same fixed steps as the app's progress bar (LiveOrderCard). */
        fun progressFor(status: String): Double = when (status) {
            "scheduled" -> 0.05
            "placed" -> 0.1
            "accepted" -> 0.25
            "preparing" -> 0.4
            "ready" -> 0.55
            "dispatched" -> 0.65
            "picked_up" -> 0.8
            else -> 0.1
        }

        /** "2026-12-10T12:45:00+00:00" (the API's ISO 8601) to seconds. */
        private fun parseIso(value: String): Long? = try {
            java.text.SimpleDateFormat("yyyy-MM-dd'T'HH:mm:ssXXX", java.util.Locale.US).parse(value)?.time?.div(1000)
        } catch (e: Exception) {
            null
        }
    }
}
