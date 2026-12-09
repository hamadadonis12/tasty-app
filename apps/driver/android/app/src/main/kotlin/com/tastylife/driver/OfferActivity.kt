package com.tastylife.driver

import android.app.Activity
import android.app.KeyguardManager
import android.content.Context
import android.content.Intent
import android.graphics.Color
import android.graphics.Typeface
import android.os.Build
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.util.TypedValue
import android.view.Gravity
import android.view.WindowManager
import android.widget.Button
import android.widget.LinearLayout
import android.widget.TextView

/**
 * What a locked phone shows when a delivery offer arrives (RM-47; security
 * review M4): the offer's title and text, over the lock screen, and one
 * button that asks for the phone's code before the app opens.
 *
 * Only this screen shows over the lock screen. It holds no driver data
 * beyond the notification's own text, is not exported (only the app's own
 * notification opens it), and the driver app itself never shows while the
 * phone is locked, so a lost phone does not reveal customers' names,
 * numbers or addresses.
 */
class OfferActivity : Activity() {
    private val handler = Handler(Looper.getMainLooper())

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)

        val keyguard = getSystemService(Context.KEYGUARD_SERVICE) as KeyguardManager
        if (!keyguard.isKeyguardLocked) {
            // Unlocked already: straight to the app, where the offer is.
            openApp()
            return
        }

        showOverLockScreen()
        show()
    }

    /**
     * A newer offer while this screen is up (it is singleTop, so it is
     * reused, not opened again): show the new offer's text and give it its
     * own time. The old offer's timer used to close the screen while the new
     * offer was still live (tracker NF-164).
     */
    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        setIntent(intent)

        val keyguard = getSystemService(Context.KEYGUARD_SERVICE) as KeyguardManager
        if (!keyguard.isKeyguardLocked) {
            openApp()
            return
        }

        show()
    }

    /** The current offer's text, and its timer in place of any earlier one. */
    private fun show() {
        setContentView(content())

        // Gone with the offer, like the notification.
        handler.removeCallbacksAndMessages(null)
        val ttlSeconds = intent.getLongExtra(EXTRA_TTL_SECONDS, 0L)
        if (ttlSeconds > 0) handler.postDelayed({ finish() }, ttlSeconds * 1000)
    }

    override fun onDestroy() {
        handler.removeCallbacksAndMessages(null)
        super.onDestroy()
    }

    private fun showOverLockScreen() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O_MR1) {
            setShowWhenLocked(true)
            setTurnScreenOn(true)
        } else {
            @Suppress("DEPRECATION")
            window.addFlags(WindowManager.LayoutParams.FLAG_SHOW_WHEN_LOCKED or WindowManager.LayoutParams.FLAG_TURN_SCREEN_ON)
        }
    }

    /** Unlock first; the app opens once the phone's code was given. */
    private fun unlockAndOpen() {
        val keyguard = getSystemService(Context.KEYGUARD_SERVICE) as KeyguardManager
        if (!keyguard.isKeyguardLocked) {
            openApp()
            return
        }
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            keyguard.requestDismissKeyguard(
                this,
                object : KeyguardManager.KeyguardDismissCallback() {
                    override fun onDismissSucceeded() {
                        openApp()
                    }
                },
            )
        } else {
            // Android 7 and earlier: the app opens behind the lock screen,
            // which asks for the code as usual.
            openApp()
        }
    }

    private fun openApp() {
        startActivity(
            Intent(this, MainActivity::class.java).apply {
                flags = Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP
            },
        )
        finish()
    }

    private fun content(): LinearLayout {
        fun dp(value: Int): Int =
            TypedValue.applyDimension(TypedValue.COMPLEX_UNIT_DIP, value.toFloat(), resources.displayMetrics).toInt()

        val title = TextView(this).apply {
            text = intent.getStringExtra(EXTRA_TITLE) ?: getString(R.string.offer_fallback_title)
            setTextColor(Color.WHITE)
            setTextSize(TypedValue.COMPLEX_UNIT_SP, 26f)
            setTypeface(typeface, Typeface.BOLD)
            gravity = Gravity.CENTER
        }
        val body = TextView(this).apply {
            text = intent.getStringExtra(EXTRA_BODY) ?: getString(R.string.offer_fallback_body)
            setTextColor(Color.WHITE)
            setTextSize(TypedValue.COMPLEX_UNIT_SP, 18f)
            gravity = Gravity.CENTER
            setPadding(0, dp(16), 0, dp(32))
        }
        val answer = Button(this).apply {
            text = getString(R.string.offer_unlock_to_answer)
            setTextSize(TypedValue.COMPLEX_UNIT_SP, 18f)
            minHeight = dp(56)
            setOnClickListener { unlockAndOpen() }
        }

        return LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            gravity = Gravity.CENTER
            setBackgroundColor(Color.parseColor("#1B1B1F"))
            setPadding(dp(32), dp(32), dp(32), dp(32))
            addView(title)
            addView(body)
            addView(answer, LinearLayout.LayoutParams(LinearLayout.LayoutParams.MATCH_PARENT, LinearLayout.LayoutParams.WRAP_CONTENT))
        }
    }

    companion object {
        const val EXTRA_TITLE = "com.tastylife.driver.OFFER_TITLE"
        const val EXTRA_BODY = "com.tastylife.driver.OFFER_BODY"
        const val EXTRA_TTL_SECONDS = "com.tastylife.driver.OFFER_TTL_SECONDS"
    }
}
