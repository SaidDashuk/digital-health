using System.Net;
using System.Net.Http.Headers;
using System.Net.Http.Json;
using System.Text.Json;
using System.Text.Json.Serialization;

namespace DigitalHealth;

internal sealed record Installation(Uri Server, string Token);
internal sealed record PairResult(string Token);
internal sealed record Reply<T>(bool Success, T? Data, string? Message);
internal sealed record Provider(string Name, string Url);
internal sealed record Service(int Id, string Name, string State, [property: JsonPropertyName("latency_ms")] int? Latency,
    string[]? Warnings = null, Provider? Registrar = null, Provider? Hosting = null,
    [property: JsonPropertyName("domain_expiry")] string? DomainExpiry = null,
    [property: JsonPropertyName("tls_expiry")] string? TlsExpiry = null);
internal sealed record Payment(int Id, string Name, [property: JsonPropertyName("due_on")] string Due,
    [property: JsonPropertyName("next_due")] string? Next, string Href, string? Amount, string? Currency, bool Overdue,
    [property: JsonPropertyName("service_id")] int? ServiceId = null, string? Notes = null);
internal sealed record SignalEvent(long Id, string Title, string Message);
internal sealed record Overview(Service[] Services, Payment[] Payments, SignalEvent[] Events,
    [property: JsonPropertyName("latest_event")] long Latest,
    [property: JsonPropertyName("worker_ok")] bool WorkerOk, string? Today = null);

internal sealed class Api : IDisposable
{
    private readonly HttpClient client = new(new HttpClientHandler { AllowAutoRedirect = false })
    {
        Timeout = TimeSpan.FromSeconds(PollHealth.TimeoutSeconds)
    };
    private static readonly JsonSerializerOptions Options = new(JsonSerializerDefaults.Web);

    internal static Uri ServerUri(string value)
    {
        if (!Uri.TryCreate(value.Trim(), UriKind.Absolute, out var uri) ||
            uri.Scheme != Uri.UriSchemeHttps || !string.IsNullOrEmpty(uri.UserInfo) ||
            !string.IsNullOrEmpty(uri.Query) || !string.IsNullOrEmpty(uri.Fragment))
        {
            throw new ArgumentException("Укажите HTTPS-адрес установки.");
        }
        return new Uri(uri.AbsoluteUri.TrimEnd('/') + "/");
    }

    internal async Task<T> Send<T>(Uri server, string route, object? body = null, string? token = null)
    {
        using var request = new HttpRequestMessage(body is null ? HttpMethod.Get : HttpMethod.Post,
            new Uri(server, "index.php?api=v1/" + route));
        if (body is not null)
        {
            request.Content = JsonContent.Create(body);
        }
        if (token is not null)
        {
            request.Headers.Authorization = new AuthenticationHeaderValue("Bearer", token);
        }
        using var response = await client.SendAsync(request);
        if (response.StatusCode == HttpStatusCode.Unauthorized)
        {
            throw new UnauthorizedAccessException("Доступ отозван. Подключите устройство ещё раз.");
        }
        if (response.Headers.Location is not null)
        {
            throw new HttpRequestException("Сервер перенаправил запрос. Проверьте адрес установки.");
        }
        var reply = await response.Content.ReadFromJsonAsync<Reply<T>>(Options);
        if (!response.IsSuccessStatusCode || reply is not { Success: true, Data: not null })
        {
            throw new InvalidOperationException(reply?.Message ?? "Сервер не принял запрос.");
        }
        return reply.Data;
    }

    internal Task<PairResult> Pair(Uri server, string code) =>
        Send<PairResult>(server, "pair", new { code, label = "Windows", platform = "windows" });

    internal Task<Overview> Refresh(Installation settings, long after) =>
        Send<Overview>(settings.Server, "overview&after=" + after, token: settings.Token);

    internal Task<JsonElement> Action(Installation settings, string action, object body) =>
        Send<JsonElement>(settings.Server, action, body, settings.Token);

    public void Dispose() => client.Dispose();
}
