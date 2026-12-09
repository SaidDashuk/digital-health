import SwiftUI
import UserNotifications
import WidgetKit

@main
struct DigitalHealthApp: App {
    @UIApplicationDelegateAdaptor(PushDelegate.self) var push
    @StateObject private var data = DashboardState()

    var body: some Scene {
        WindowGroup {
            Dashboard(data: data)
                .onOpenURL { data.accept($0) }
        }
    }
}

@MainActor
final class DashboardState: ObservableObject {
    @Published var installation = SecureStore.load()
    @Published var server = "https://caid.ru/digitalhealth/"
    @Published var code = ""
    @Published var notice = ""
    @Published var overview: Overview?
    private var loading = false

    func accept(_ url: URL) {
        guard installation == nil, url.scheme == "digital-health", url.host == "pair",
              let fields = URLComponents(url: url, resolvingAgainstBaseURL: false)?.queryItems else { return }
        if let hint = fields.first(where: { $0.name == "server" })?.value { server = hint }
        if let pin = fields.first(where: { $0.name == "code" })?.value { code = pin }
    }

    func connect() async {
        do {
            let base = try Api.base(server)
            let reply: Pair = try await Api.request(base, "pair", body: ["code": code, "label": "iPhone", "platform": "ios"])
            let saved = Installation(server: base, token: reply.token)
            try SecureStore.save(saved)
            installation = saved
            code = ""
            await refresh()
        } catch { notice = error.localizedDescription }
    }

    func refresh() async {
        guard let install = installation, !loading else { return }
        loading = true
        defer { loading = false }
        do {
            let result: Overview = try await Api.request(install.server, "overview", token: install.token)
            overview = result
            notice = result.workerOk ? "Обновлено \(Date().formatted(date: .omitted, time: .standard))" : "Нужна проверка планировщика."
            WidgetSummary.update(result.services.filter { $0.state == "down" }.count, .now)
            WidgetCenter.shared.reloadTimelines(ofKind: WidgetSummary.kind)
        } catch ApiError.revoked {
            clear()
            notice = ApiError.revoked.localizedDescription
        } catch {
            notice = "Нет свежих данных. \(error.localizedDescription)"
        }
    }

    func action(_ name: String, _ fields: [String: Any]) async {
        guard let install = installation else { return }
        do {
            let _: Ack = try await Api.request(install.server, name, body: fields, token: install.token)
            if name == "disconnect" { clear() } else { await refresh() }
        } catch ApiError.revoked {
            clear()
        } catch { notice = error.localizedDescription }
    }

    func push() async {
        guard installation != nil else { return }
        do {
            let allowed = try await UNUserNotificationCenter.current().requestAuthorization(options: [.alert, .sound, .badge])
            if allowed {
                UIApplication.shared.registerForRemoteNotifications()
                notice = "Разрешение получено. Проверяем подключение APNs."
            } else {
                notice = "Разрешите уведомления в настройках iPhone."
            }
        } catch { notice = error.localizedDescription }
    }

    private func clear() {
        SecureStore.clear()
        installation = nil
        overview = nil
        WidgetSummary.update(0, nil)
        WidgetCenter.shared.reloadTimelines(ofKind: WidgetSummary.kind)
    }
}

struct Dashboard: View {
    @ObservedObject var data: DashboardState
    @State private var pay: Bill?
    @State private var date = ""
    @State private var disconnect = false
    @State private var working = false

    var body: some View {
        NavigationStack {
            Group {
                if let installation = data.installation {
                    List {
                        if !data.notice.isEmpty { Text(data.notice).foregroundStyle(.secondary) }
                        Section("Сервисы") {
                            ForEach(data.overview?.services ?? []) { service in
                                VStack(alignment: .leading, spacing: 6) {
                                    Text(service.name).bold()
                                    Text(service.label).foregroundStyle(service.state == "down" ? Color.red : .secondary)
                                    Button("Перепроверить") { Task { await data.action("recheck", ["id": service.id]) } }
                                }
                            }
                            if data.overview?.services.isEmpty == true { Text("Сервисы пока не добавлены.") }
                        }
                        Section("Платежи") {
                            ForEach(data.overview?.payments ?? []) { bill in
                                VStack(alignment: .leading, spacing: 6) {
                                    Text(bill.name).bold()
                                    Text(bill.dueOn + (bill.overdue ? " · Просрочен" : ""))
                                    if let url = URL(string: bill.href), ["https", "http"].contains(url.scheme ?? "") {
                                        Link("Перейти к оплате", destination: url)
                                    }
                                    Button("Оплачено") {
                                        date = bill.nextDue ?? ""
                                        pay = bill
                                    }
                                }
                            }
                            if data.overview?.payments.isEmpty == true { Text("Платежей пока нет.") }
                        }
                        Section("Устройство") {
                            Button("Включить push-уведомления") { Task { await data.push() } }
                            Link("Открыть кабинет", destination: installation.server)
                            Button("Отозвать доступ", role: .destructive) { disconnect = true }
                        }
                    }.refreshable { await data.refresh() }
                } else {
                    Form {
                        Section("Подключение") {
                            TextField("Адрес установки", text: $data.server)
                                .keyboardType(.URL).textInputAutocapitalization(.never).autocorrectionDisabled()
                            SecureField("Код из раздела «Устройства»", text: $data.code)
                                .keyboardType(.numberPad)
                            Button("Подключить") {
                                working = true
                                Task { await data.connect(); working = false }
                            }.disabled(working)
                            if !data.notice.isEmpty { Text(data.notice).foregroundStyle(.secondary) }
                        }
                    }
                }
            }
            .navigationTitle("Digital Health")
            .task(id: data.installation?.server) {
                guard data.installation != nil else { return }
                while !Task.isCancelled {
                    await data.refresh()
                    try? await Task.sleep(nanoseconds: 15_000_000_000)
                }
            }
            .alert("Отозвать доступ?", isPresented: $disconnect) {
                Button("Отключить", role: .destructive) { Task { await data.action("disconnect", [:]) } }
                Button("Отмена", role: .cancel) {}
            }
            .sheet(item: $pay) { bill in
                NavigationStack {
                    Form {
                        Text(bill.name)
                        Text(bill.dueOn)
                        if bill.nextDue != nil { TextField("Следующая дата ГГГГ-ММ-ДД", text: $date) }
                        Button("Подтвердить оплату") {
                            let next = date
                            pay = nil
                            Task { await data.action("paid", ["id": bill.id, "expected_due": bill.dueOn, "next_due": next]) }
                        }
                    }.navigationTitle("Подтверждение оплаты")
                }
            }
        }
    }
}

final class PushDelegate: NSObject, UIApplicationDelegate, UNUserNotificationCenterDelegate {
    func application(_ application: UIApplication, didFinishLaunchingWithOptions launchOptions: [UIApplication.LaunchOptionsKey: Any]? = nil) -> Bool {
        UNUserNotificationCenter.current().delegate = self
        return true
    }

    func application(_ application: UIApplication, didRegisterForRemoteNotificationsWithDeviceToken deviceToken: Data) {
        let token = deviceToken.map { String(format: "%02x", $0) }.joined()
        guard let installation = SecureStore.load() else { return }
        Task {
            let _: Ack? = try? await Api.request(installation.server, "push", body: ["push_platform": "apns", "token": token], token: installation.token)
        }
    }

    func application(_ application: UIApplication, didReceiveRemoteNotification userInfo: [AnyHashable: Any],
                     fetchCompletionHandler completionHandler: @escaping (UIBackgroundFetchResult) -> Void) {
        guard let installation = SecureStore.load() else { completionHandler(.noData); return }
        Task {
            do {
                let result: Overview = try await Api.request(installation.server, "overview", token: installation.token)
                WidgetSummary.update(result.services.filter { $0.state == "down" }.count, .now)
                WidgetCenter.shared.reloadTimelines(ofKind: WidgetSummary.kind)
                completionHandler(.newData)
            } catch { completionHandler(.failed) }
        }
    }

    func userNotificationCenter(_ center: UNUserNotificationCenter, willPresent notification: UNNotification,
                                withCompletionHandler completionHandler: @escaping (UNNotificationPresentationOptions) -> Void) {
        completionHandler([.banner, .sound])
    }
}
