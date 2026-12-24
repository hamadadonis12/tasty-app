package com.tastylife.customer

import android.appwidget.AppWidgetManager
import android.appwidget.AppWidgetProvider
import android.content.BroadcastReceiver
import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.view.View
import android.widget.RemoteViews

/**
 * The current order on the home screen, or "No active order" with a button
 * to order.
 *
 * The same layout as the iPhone Live Activity and the ongoing notification
 * ([OrderCardViews]): restaurant and TastyLife logo, the status sentence, the
 * arrival window in large type with "On time" / "Running late", a three-part
 * progress bar, and the driver (or, before one, the restaurant's logo and the
 * order reference) with a "Track order" button.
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
                val open = OrderCardViews.open(context, "tastylife://open/home", 0)
                views.setOnClickPendingIntent(R.id.order_widget_root, open)
                views.setOnClickPendingIntent(R.id.order_widget_order_button, open)
                return views
            }

            views.setViewVisibility(R.id.order_widget_empty, View.GONE)
            views.setViewVisibility(R.id.order_widget_active, View.VISIBLE)
            OrderCardViews.fill(context, views, order, glass = true)
            views.setOnClickPendingIntent(R.id.order_widget_root, OrderCardViews.open(context, order.deepLink, 1))
            return views
        }
    }
}

/** What the widget and the ongoing notification show, kept between launches. */
object OrderWidgetStore {
    private const val PREFS = "tastylife.order_widget"

    /** After this long without news the order is not shown: it is surely over. */
    private const val STALE_AFTER_MS = 4L * 60 * 60 * 1000

    /**
     * One order on the card. The fields are the iPhone Live Activity's
     * (LiveOrderCardContent.toActivityState in the app, LiveActivities::
     * contentState in the API), plus the logos bundled with the app.
     */
    data class Order(
        val orderId: String,
        val restaurant: String,
        val headline: String,
        val status: String,
        val step: Int,
        val stepFraction: Double,
        val etaFrom: Long?,
        val etaTo: Long?,
        val onTime: Boolean?,
        val driverName: String?,
        val vehicleModel: String?,
        val plate: String?,
        val reference: String,
        val deepLink: String,
        val logoAsset: String?,
        val appLogoAsset: String?,
    )

    /** Everything the open app sent (MainActivity, channel tastylife/order_widget). */
    fun save(context: Context, order: Order, labels: Map<String, String>? = null) {
        val edit = context.getSharedPreferences(PREFS, Context.MODE_PRIVATE).edit()
            .putString("order_id", order.orderId)
            .putString("restaurant", order.restaurant)
            .putString("headline", order.headline)
            .putString("status", order.status)
            .putInt("step", order.step)
            .putFloat("step_fraction", order.stepFraction.toFloat())
            .putString("reference", order.reference)
            .putString("deep_link", order.deepLink)
            .putLong("updated_at", System.currentTimeMillis())
        putOrRemove(edit, "eta_from", order.etaFrom)
        putOrRemove(edit, "eta_to", order.etaTo)
        if (order.onTime != null) edit.putBoolean("on_time", order.onTime) else edit.remove("on_time")
        putOrRemove(edit, "driver_name", order.driverName)
        putOrRemove(edit, "vehicle_model", order.vehicleModel)
        putOrRemove(edit, "plate", order.plate)
        putOrRemove(edit, "logo_asset", order.logoAsset)
        putOrRemove(edit, "app_logo_asset", order.appLogoAsset)
        labels?.forEach { (key, value) -> edit.putString("label_$key", value) }
        edit.apply()
    }

    fun clear(context: Context, labels: Map<String, String>? = null) {
        val edit = context.getSharedPreferences(PREFS, Context.MODE_PRIVATE).edit()
        for (key in ORDER_KEYS) edit.remove(key)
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
            status = prefs.getString("status", null) ?: "",
            step = prefs.getInt("step", 0),
            stepFraction = prefs.getFloat("step_fraction", 0f).toDouble(),
            etaFrom = if (prefs.contains("eta_from")) prefs.getLong("eta_from", 0) else null,
            etaTo = if (prefs.contains("eta_to")) prefs.getLong("eta_to", 0) else null,
            onTime = if (prefs.contains("on_time")) prefs.getBoolean("on_time", true) else null,
            driverName = prefs.getString("driver_name", null),
            vehicleModel = prefs.getString("vehicle_model", null),
            plate = prefs.getString("plate", null),
            reference = prefs.getString("reference", null) ?: "",
            deepLink = prefs.getString("deep_link", null) ?: "tastylife://open/order/$orderId",
            logoAsset = prefs.getString("logo_asset", null),
            appLogoAsset = prefs.getString("app_logo_asset", null),
        )
    }

    /** The widget's own words: the app's language when the app sent them, the phone's otherwise. */
    fun label(context: Context, key: String, fallback: Int): String =
        context.getSharedPreferences(PREFS, Context.MODE_PRIVATE).getString("label_$key", null)
            ?: context.getString(fallback)

    private fun putOrRemove(edit: android.content.SharedPreferences.Editor, key: String, value: Long?) {
        if (value != null) edit.putLong(key, value) else edit.remove(key)
    }

    private fun putOrRemove(edit: android.content.SharedPreferences.Editor, key: String, value: String?) {
        if (!value.isNullOrBlank()) edit.putString(key, value) else edit.remove(key)
    }

    private val ORDER_KEYS = listOf(
        "order_id", "restaurant", "headline", "status", "step", "step_fraction", "eta_from", "eta_to",
        "on_time", "driver_name", "vehicle_model", "plate", "reference", "deep_link", "logo_asset",
        "app_logo_asset", "updated_at",
        // Written by earlier versions of the app.
        "progress", "eta",
    )
}

/**
 * The order push, read while the app is closed: the widget and the ongoing
 * notification follow the order without the app opening. Firebase delivers
 * every message to every receiver of this broadcast; this one only reads it.
 *
 * What the push does not carry - the logos, and the driver's vehicle when it
 * was sent earlier - is kept from what the app last wrote for the same
 * order. The sentence is the app's own words when the app has sent them
 * (labels "sentence..."), the phone's language otherwise.
 */
class OrderPushReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        val extras = intent.extras ?: return
        // "order.card" is the silent update sent when the arrival window,
        // "running late" or the driver changed without a new status
        // (docs/ops/live-updates.md).
        val type = extras.getString("type")
        if (type != "order.changed" && type != "order.card") return
        val orderId = extras.getString("order_id") ?: return
        val status = extras.getString("status") ?: return

        if (status == "delivered" || status == "cancelled") {
            OrderWidgetStore.clear(context)
            OrderCardNotification.cancel(context)
        } else {
            val before = OrderWidgetStore.current(context)?.takeIf { it.orderId == orderId }
            val restaurant = extras.getString("restaurant") ?: before?.restaurant ?: ""
            val step = stepFor(status)
            val window = extras.getString("eta_at")?.let { parseIso(it) }?.let { arrivalWindow(it) }
            val driver = extras.getString("driver")

            OrderWidgetStore.save(
                context,
                OrderWidgetStore.Order(
                    orderId = orderId,
                    restaurant = restaurant,
                    headline = sentenceFor(context, status, restaurant),
                    status = status,
                    step = step.part,
                    stepFraction = step.fraction,
                    etaFrom = window?.first,
                    etaTo = window?.second,
                    onTime = window?.let { System.currentTimeMillis() / 1000 <= it.second },
                    driverName = driver,
                    vehicleModel = extras.getString("vehicle_model") ?: before?.vehicleModel.takeIf { driver != null },
                    plate = extras.getString("plate") ?: before?.plate.takeIf { driver != null },
                    reference = extras.getString("reference") ?: before?.reference ?: "",
                    deepLink = "tastylife://open/order/$orderId",
                    logoAsset = before?.logoAsset,
                    appLogoAsset = before?.appLogoAsset,
                ),
            )
            OrderCardNotification.refresh(context, alert = false)
        }
        OrderWidgetProvider.refreshAll(context)
    }

    /** One part of the three-part bar and how much of it is filled. */
    data class Step(val part: Int, val fraction: Double)

    companion object {
        /**
         * The order card's sentence (ActiveOrderCard.sentence in the app):
         * the app's words when it sent them, the phone's otherwise.
         */
        fun sentenceFor(context: Context, status: String, restaurant: String): String {
            val (key, fallback) = when (status) {
                "placed" -> "sentencePlaced" to R.string.order_sentence_placed
                "accepted", "preparing" -> "sentencePreparing" to R.string.order_sentence_preparing
                "ready" -> "sentenceReady" to R.string.order_sentence_ready
                "dispatched" -> "sentenceDispatched" to R.string.order_sentence_dispatched
                "picked_up" -> "sentencePickedUp" to R.string.order_sentence_picked_up
                else -> "sentenceOther" to R.string.order_sentence_following
            }
            val name = restaurant.ifBlank { OrderWidgetStore.label(context, "theRestaurant", R.string.order_the_restaurant) }
            return OrderWidgetStore.label(context, key, fallback).replace("{restaurant}", name)
        }

        /**
         * The three-part bar: sent -> preparing -> on the way -> delivered.
         * The same table as the app (LiveOrderCard.stepFor) and the API
         * (LiveActivities::step), by status only: the push has no stage.
         */
        fun stepFor(status: String): Step = when (status) {
            "scheduled" -> Step(0, 0.1)
            "placed" -> Step(0, 0.35)
            "accepted" -> Step(0, 0.7)
            "preparing" -> Step(1, 0.3)
            "ready" -> Step(1, 0.65)
            "dispatched" -> Step(1, 0.85)
            "picked_up" -> Step(2, 0.25)
            else -> Step(0, 0.35)
        }

        /**
         * The arrival window from the estimate, the server's rule
         * (OrderArrival): from the five-minute mark at or before the estimate
         * minus five minutes, for fifteen minutes. Seconds since 1970.
         */
        fun arrivalWindow(etaSeconds: Long): Pair<Long, Long> {
            val start = etaSeconds - 5 * 60
            val from = start - (start % (5 * 60))
            return from to from + 15 * 60
        }

        /** "2026-12-10T12:45:00+00:00" (the API's ISO 8601) to seconds. */
        private fun parseIso(value: String): Long? = try {
            java.text.SimpleDateFormat("yyyy-MM-dd'T'HH:mm:ssXXX", java.util.Locale.US).parse(value)?.time?.div(1000)
        } catch (e: Exception) {
            null
        }
    }
}
