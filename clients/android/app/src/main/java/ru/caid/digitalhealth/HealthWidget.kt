package ru.caid.digitalhealth

import android.app.PendingIntent
import android.appwidget.AppWidgetManager
import android.appwidget.AppWidgetProvider
import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.widget.RemoteViews
import java.text.DateFormat
import java.util.Date

class HealthWidget : AppWidgetProvider() {
    override fun onUpdate(context: Context, manager: AppWidgetManager, ids: IntArray) {
        render(context)
        val pending = goAsync()
        Thread {
            try { reload(context) } finally { pending.finish() }
        }.start()
    }

    companion object {
        fun reload(context: Context) {
            try {
                val store = Store(context)
                val connection = store.connection() ?: return
                val snapshot = Api.overview(connection)
                val services = snapshot.getJSONArray("services")
                val down = (0 until services.length()).count { services.getJSONObject(it).optString("state") == "down" }
                store.widget(down, System.currentTimeMillis())
            } catch (_: Exception) { /* Сохраняем время последнего удачного обновления. */ }
            render(context)
        }

        fun render(context: Context) {
            val (issues, at) = Store(context).summary()
            val widget = RemoteViews(context.packageName, R.layout.health_widget)
            widget.setTextViewText(R.id.widgetSummary, if (at > 0) "Сбоев · $issues" else "Откройте приложение")
            widget.setTextViewText(R.id.widgetTime, if (at > 0) "Данные " + DateFormat.getDateTimeInstance(DateFormat.SHORT, DateFormat.SHORT).format(Date(at)) else "")
            val show = PendingIntent.getActivity(context, 2, Intent(context, MainActivity::class.java), PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT)
            widget.setOnClickPendingIntent(R.id.widgetRoot, show)
            AppWidgetManager.getInstance(context).updateAppWidget(ComponentName(context, HealthWidget::class.java), widget)
        }
    }
}
