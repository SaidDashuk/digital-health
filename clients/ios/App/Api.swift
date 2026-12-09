import Foundation
import Security

struct Installation: Codable {
    let server: URL
    let token: String
}

struct Monitor: Codable, Identifiable {
    let id: Int
    let name: String
    let state: String

    var label: String {
        switch state {
        case "ok": return "ОК"
        case "down": return "Ожидает восстановления"
        case "verifying": return "Перепроверка"
        case "paused": return "Пауза"
        case "maintenance": return "Технические работы"
        default: return "Ожидает проверки"
        }
    }
}

struct Bill: Codable, Identifiable {
    let id: Int
    let name: String
    let dueOn: String
    let nextDue: String?
    let href: String
    let overdue: Bool
}

struct Overview: Codable {
    let services: [Monitor]
    let payments: [Bill]
    let workerOk: Bool
}

struct Pair: Decodable {
    let token: String
}

struct Ack: Decodable {}

enum ApiError: LocalizedError {
    case request(String)
    case revoked

    var errorDescription: String? {
        switch self {
        case .request(let reason): return reason
        case .revoked: return "Доступ отозван. Подключите устройство ещё раз."
        }
    }
}

private struct Response<Value: Decodable>: Decodable {
    let success: Bool
    let data: Value?
    let message: String?
}

private final class NoRedirect: NSObject, URLSessionTaskDelegate {
    func urlSession(_ session: URLSession, task: URLSessionTask,
                    willPerformHTTPRedirection response: HTTPURLResponse, newRequest request: URLRequest,
                    completionHandler: @escaping (URLRequest?) -> Void) {
        completionHandler(nil)
    }
}

struct Api {
    private static let session = URLSession(configuration: .ephemeral, delegate: NoRedirect(), delegateQueue: nil)

    static func base(_ value: String) throws -> URL {
        let input = value.trimmingCharacters(in: .whitespacesAndNewlines)
        guard let target = URLComponents(string: input),
              target.scheme?.lowercased() == "https", let host = target.host, !host.isEmpty,
              target.user == nil, target.password == nil, target.query == nil, target.fragment == nil,
              let url = target.url else {
            throw ApiError.request("Укажите HTTPS-адрес установки.")
        }
        return url.appendingPathComponent("", isDirectory: true)
    }

    static func request<Value: Decodable>(_ server: URL, _ route: String,
                                           body: [String: Any]? = nil, token: String? = nil) async throws -> Value {
        var components = URLComponents(url: server.appendingPathComponent("index.php"), resolvingAgainstBaseURL: false)!
        components.queryItems = [URLQueryItem(name: "api", value: "v1/" + route)]
        guard let url = components.url else { throw ApiError.request("Неверный адрес установки.") }
        var request = URLRequest(url: url, timeoutInterval: 10)
        request.setValue("application/json", forHTTPHeaderField: "Accept")
        if let token { request.setValue("Bearer " + token, forHTTPHeaderField: "Authorization") }
        if let body {
            request.httpMethod = "POST"
            request.setValue("application/json", forHTTPHeaderField: "Content-Type")
            request.httpBody = try JSONSerialization.data(withJSONObject: body)
        }
        let (data, response) = try await session.data(for: request)
        guard let status = (response as? HTTPURLResponse)?.statusCode else {
            throw ApiError.request("Сервер не ответил.")
        }
        if status == 401 { throw ApiError.revoked }
        let decoder = JSONDecoder()
        decoder.keyDecodingStrategy = .convertFromSnakeCase
        if Value.self == Ack.self, let result = try? decoder.decode(ResponseIgnoringData.self, from: data),
           (200..<300).contains(status), result.success, let value = Ack() as? Value { return value }
        guard let result = try? decoder.decode(Response<Value>.self, from: data) else {
            throw ApiError.request("Сервер не вернул сведения Digital Health.")
        }
        guard (200..<300).contains(status), result.success, let value = result.data else {
            throw ApiError.request(result.message ?? "Запрос отклонён.")
        }
        return value
    }

    private struct ResponseIgnoringData: Decodable { let success: Bool }
}

enum SecureStore {
    private static var identity: [String: Any] {
        [kSecClass as String: kSecClassGenericPassword,
         kSecAttrService as String: "ru.caid.digitalhealth.pairing",
         kSecAttrAccount as String: "owner-device"]
    }

    static func load() -> Installation? {
        var result: CFTypeRef?
        let search = identity.merging([kSecReturnData as String: true, kSecMatchLimit as String: kSecMatchLimitOne]) { a, _ in a }
        guard SecItemCopyMatching(search as CFDictionary, &result) == errSecSuccess, let data = result as? Data else {
            return nil
        }
        return try? JSONDecoder().decode(Installation.self, from: data)
    }

    static func save(_ installation: Installation) throws {
        let data = try JSONEncoder().encode(installation)
        let status = SecItemUpdate(identity as CFDictionary, [kSecValueData as String: data] as CFDictionary)
        if status == errSecSuccess { return }
        guard status == errSecItemNotFound else { throw ApiError.request("Не удалось сохранить подключение.") }
        let record = identity.merging([kSecValueData as String: data, kSecAttrAccessible as String: kSecAttrAccessibleAfterFirstUnlockThisDeviceOnly]) { a, _ in a }
        guard SecItemAdd(record as CFDictionary, nil) == errSecSuccess else {
            throw ApiError.request("Не удалось сохранить подключение.")
        }
    }

    static func clear() { SecItemDelete(identity as CFDictionary) }
}
