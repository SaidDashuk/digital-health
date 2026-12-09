package ru.caid.digitalhealth

import android.Manifest
import android.app.Activity
import android.app.AlertDialog
import android.content.Intent
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.text.InputType
import android.view.ViewGroup
import android.widget.Button
import android.widget.EditText
import android.widget.LinearLayout
import android.widget.ScrollView
import android.widget.TextView
import org.json.JSONArray
import org.json.JSONObject
import java.time.LocalTime
import java.time.format.DateTimeFormatter
import java.util.concurrent.Executors

class MainActivity : Activity() {
    private val executor = Executors.newSingleThreadExecutor()
    private val handler = Handler(Looper.getMainLooper())
    private lateinit var store: Store
    private lateinit var container: LinearLayout
    private lateinit var notice: TextView
    private var connected: Connection? = null
    private var refreshing = false
    private val ticker = object : Runnable {
        override fun run() {
            refresh()
            handler.postDelayed(this, 15000)
        }
    }

    override fun onCreate(state: Bundle?) {
        super.onCreate(state)
        store = Store(this)
        connected = store.connection()
        inputOrDashboard()
        PushService.createChannel(this)
    }

    override fun onResume() {
        super.onResume()
        handler.removeCallbacks(ticker)
        handler.post(ticker)
    }

    override fun onPause() {
        handler.removeCallbacks(ticker)
        super.onPause()
    }

    override fun onDestroy() {
        executor.shutdownNow()
        super.onDestroy()
    }

    private fun text(value: String, size: Float = 15f) = TextView(this).apply {
        text = value
        textSize = size
        setPadding(0, 8, 0, 8)
    }

    private fun button(label: String, action: () -> Unit) = Button(this).apply {
        text = label
        isAllCaps = false
        setOnClickListener { action() }
    }

    private fun makePage(): LinearLayout {
        val page = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setPadding(22, 18, 22, 26)
        }
        setContentView(ScrollView(this).apply { addView(page) })
        page.addView(text("Digital Health", 30f))
        notice = text("")
        page.addView(notice)
        return page
    }

    private fun inputOrDashboard() {
        val page = makePage()
        val active = connected
        if (active == null) {
            val pairLink = intent?.data?.takeIf { it.scheme == "digital-health" && it.host == "pair" }
            val endpoint = EditText(this).apply {
                hint = "HTTPS-адрес установки"
                setText(pairLink?.getQueryParameter("server") ?: "https://caid.ru/digitalhealth/")
                inputType = InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_VARIATION_URI
            }
            val code = EditText(this).apply {
                hint = "10 цифр из раздела «Устройства»"
                inputType = InputType.TYPE_CLASS_NUMBER or InputType.TYPE_NUMBER_VARIATION_PASSWORD
                setText(pairLink?.getQueryParameter("code").orEmpty())
            }
            page.addView(endpoint)
            page.addView(code)
            page.addView(button("Подключить") {
                val address = endpoint.text.toString()
                val digits = code.text.toString()
                runTask({
                    val normalized = Api.server(address)
                    val result = Api.request(normalized, "pair", JSONObject().put("code", digits).put("label", "Android").put("platform", "android"))
                    Connection(normalized, result.getString("token")).also(store::save)
                }) {
                    connected = it
                    intent?.data = null
                    inputOrDashboard()
                    refresh()
                }
            })
            return
        }
        page.addView(button("Обновить") { refresh() })
        page.addView(button("Включить Push") {
            if (Build.VERSION.SDK_INT >= 33 && checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) != android.content.pm.PackageManager.PERMISSION_GRANTED) {
                requestPermissions(arrayOf(Manifest.permission.POST_NOTIFICATIONS), 10)
            } else connectPush()
        })
        page.addView(button("Открыть кабинет") { browse(active.server) })
        container = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }
        page.addView(container, ViewGroup.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT))
        page.addView(button("Отозвать доступ") {
            AlertDialog.Builder(this).setTitle("Отключить устройство?")
                .setNegativeButton("Отмена", null).setPositiveButton("Отключить") { _, _ ->
                    runTask({ Api.request(active.server, "disconnect", JSONObject(), active.token); store.clear() }) {
                        connected = null
                        inputOrDashboard()
                        HealthWidget.render(this)
                    }
                }.show()
        })
    }

    override fun onRequestPermissionsResult(request: Int, permissions: Array<out String>, results: IntArray) {
        super.onRequestPermissionsResult(request, permissions, results)
        if (request == 10 && results.firstOrNull() == android.content.pm.PackageManager.PERMISSION_GRANTED) connectPush()
    }

    private fun connectPush() {
        val connection = connected ?: return
        PushService.setup(this, connection) { message -> runOnUiThread { notice.text = message } }
    }

    private fun refresh() {
        val active = connected ?: return
        if (refreshing) return
        refreshing = true
        runTask({ Api.overview(active) }, after = { refreshing = false }) { model ->
            val timestamp = LocalTime.now().format(DateTimeFormatter.ofPattern("HH:mm:ss"))
            notice.text = if (model.optBoolean("worker_ok")) "Обновлено $timestamp" else "Нужна проверка планировщика · $timestamp"
            container.removeAllViews()
            container.addView(text("Сервисы", 24f))
            val services = model.optJSONArray("services") ?: JSONArray()
            val payments = model.optJSONArray("payments") ?: JSONArray()
            var issues = 0
            for (index in 0 until services.length()) {
                val row = services.getJSONObject(index)
                val status = row.optString("state")
                if (status == "down") issues++
                val local = mapOf("ok" to "ОК", "down" to "Ожидает восстановления", "verifying" to "Перепроверка",
                    "paused" to "Приостановлен", "maintenance" to "Технические работы")[status] ?: "Ожидает проверки"
                container.addView(text(row.optString("name") + " · " + local))
                container.addView(button("Перепроверить") {
                    runTask({ Api.request(active.server, "recheck", JSONObject().put("id", row.getInt("id")), active.token) }) {
                        notice.text = "Проверка поставлена в очередь."
                    }
                })
            }
            if (services.length() == 0) container.addView(text("Сервисы ещё не добавлены."))
            container.addView(text("Платежи", 24f))
            for (index in 0 until payments.length()) payment(active, payments.getJSONObject(index))
            if (payments.length() == 0) container.addView(text("Платежей пока нет."))
            store.widget(issues, System.currentTimeMillis())
            HealthWidget.render(this)
        }
    }

    private fun payment(active: Connection, row: JSONObject) {
        val name = row.optString("name")
        val due = row.getString("due_on")
        container.addView(text("$name · $due" + if (row.optBoolean("overdue")) " · Просрочен" else ""))
        row.optString("href").takeIf(String::isNotBlank)?.let { href -> container.addView(button("Перейти к оплате") { browse(href) }) }
        container.addView(button("Оплачено") {
            val next = EditText(this).apply {
                hint = "ГГГГ-ММ-ДД"
                if (!row.isNull("next_due")) setText(row.optString("next_due"))
            }
            val dialog = AlertDialog.Builder(this).setTitle("Подтвердить оплату").setMessage(name)
            if (!row.isNull("next_due")) dialog.setView(next)
            dialog.setNegativeButton("Отмена", null).setPositiveButton("Подтвердить") { _, _ ->
                val nextValue = if (row.isNull("next_due")) "" else next.text.toString()
                val body = JSONObject().put("id", row.getInt("id")).put("expected_due", due).put("next_due", nextValue)
                runTask({ Api.request(active.server, "paid", body, active.token) }) { refresh() }
            }.show()
        })
    }

    private fun browse(url: String) {
        val uri = Uri.parse(url)
        if (uri.scheme in listOf("https", "http") && uri.userInfo == null) startActivity(Intent(Intent.ACTION_VIEW, uri))
    }

    private fun <T> runTask(job: () -> T, after: () -> Unit = {}, onDone: (T) -> Unit) {
        executor.execute {
            try {
                val result = job()
                runOnUiThread { if (!isDestroyed) onDone(result) }
            } catch (error: SecurityException) {
                store.clear()
                runOnUiThread {
                    if (!isDestroyed) {
                        connected = null
                        inputOrDashboard()
                        notice.text = error.message
                    }
                }
            } catch (error: Exception) {
                runOnUiThread { if (!isDestroyed) notice.text = error.localizedMessage ?: "Нет связи с Digital Health." }
            } finally {
                runOnUiThread { after() }
            }
        }
    }
}
