package ru.caid.digitalhealth

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import com.google.firebase.FirebaseApp
import com.google.firebase.FirebaseOptions
import com.google.firebase.messaging.FirebaseMessaging
import com.google.firebase.messaging.FirebaseMessagingService
import com.google.firebase.messaging.RemoteMessage
import org.json.JSONObject

class PushService : FirebaseMessagingService() {
    override fun onNewToken(token: String) {
        Store(this).connection()?.let { active ->
            try { register(active, token) } catch (_: Exception) { /* Подписку можно повторить в приложении. */ }
        }
    }

    override fun onMessageReceived(message: RemoteMessage) {
        createChannel(this)
        val open = PendingIntent.getActivity(this, 0, Intent(this, MainActivity::class.java), PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT)
        val notification = Notification.Builder(this, "updates")
            .setSmallIcon(R.drawable.dh_icon)
            .setContentTitle("Digital Health")
            .setContentText(message.notification?.body ?: "Появилось новое событие.")
            .setAutoCancel(true).setContentIntent(open).build()
        try {
            getSystemService(NotificationManager::class.java).notify(message.data["event"]?.hashCode() ?: 1, notification)
        } catch (_: SecurityException) { /* Пользователь отключил уведомления. */ }
        HealthWidget.reload(this)
    }

    companion object {
        fun createChannel(context: Context) {
            context.getSystemService(NotificationManager::class.java)
                .createNotificationChannel(NotificationChannel("updates", "События Digital Health", NotificationManager.IMPORTANCE_HIGH))
        }

        private fun register(connection: Connection, token: String) {
            Api.request(connection.server, "push", JSONObject().put("push_platform", "fcm").put("token", token), connection.token)
        }

        fun setup(context: Context, connection: Connection, feedback: (String) -> Unit) {
            Thread {
                try {
                    val settings = Api.request(connection.server, "client-config", token = connection.token).getJSONObject("firebase")
                    check(settings.has("app_id")) { "В установке ещё не настроен Firebase." }
                    val current = FirebaseApp.getApps(context).firstOrNull { it.name == FirebaseApp.DEFAULT_APP_NAME }
                    if (current != null && current.options.applicationId != settings.getString("app_id")) current.delete()
                    if (FirebaseApp.getApps(context).none { it.name == FirebaseApp.DEFAULT_APP_NAME }) {
                        val options = FirebaseOptions.Builder().setApplicationId(settings.getString("app_id"))
                            .setApiKey(settings.getString("api_key")).setProjectId(settings.getString("project_id"))
                            .setGcmSenderId(settings.getString("sender_id")).build()
                        FirebaseApp.initializeApp(context, options)
                    }
                    FirebaseMessaging.getInstance().token.addOnSuccessListener { token ->
                        Thread {
                            try { register(connection, token); feedback("Push подключены.") }
                            catch (error: Exception) { feedback(error.message ?: "Не удалось подключить push.") }
                        }.start()
                    }.addOnFailureListener { feedback("Firebase не выдал токен устройства.") }
                } catch (error: Exception) {
                    feedback(error.message ?: "Push недоступны.")
                }
            }.start()
        }
    }
}
