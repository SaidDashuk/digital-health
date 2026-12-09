import Foundation

struct WidgetSummary {
    static let group = "group.ru.caid.digitalhealth"
    static let kind = "DigitalHealthStatus"

    let down: Int
    let updatedAt: Date?

    static func read() -> WidgetSummary {
        let defaults = UserDefaults(suiteName: group)
        let timestamp = defaults?.double(forKey: "updated-at") ?? 0
        return WidgetSummary(down: defaults?.integer(forKey: "down") ?? 0,
                             updatedAt: timestamp > 0 ? Date(timeIntervalSince1970: timestamp) : nil)
    }

    static func update(_ down: Int, _ date: Date?) {
        let defaults = UserDefaults(suiteName: group)
        defaults?.set(down, forKey: "down")
        defaults?.set(date?.timeIntervalSince1970 ?? 0, forKey: "updated-at")
    }
}
