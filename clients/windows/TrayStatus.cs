using System.Globalization;

namespace DigitalHealth;

internal enum Urgency { Normal, Soon, Critical }

internal readonly record struct TrayStatus(Urgency Level, string Hint)
{
    internal static DateOnly ServerDay(Overview model) =>
        ParseDay(model.Today) ?? DateOnly.FromDateTime(DateTime.Now);

    private static DateOnly? ParseDay(string? value) =>
        DateOnly.TryParseExact(value, "yyyy-MM-dd", CultureInfo.InvariantCulture, DateTimeStyles.None, out var day) ? day : null;

    internal static Urgency ForDate(DateOnly today, DateOnly? due) => (due?.DayNumber - today.DayNumber) switch
    {
        <= 1 => Urgency.Critical,
        <= 5 => Urgency.Soon,
        _ => Urgency.Normal
    };

    // Для старых установок и первых измерений оставляем поддержку предупреждений.
    internal static DateOnly? Expiry(Service service)
    {
        if (service.State == "paused") return null;
        var domain = ParseDay(service.DomainExpiry);
        var tls = ParseDay(service.TlsExpiry);
        foreach (var warning in service.Warnings ?? [])
        {
            if (warning.StartsWith("Регистрация домена оплачена до ", StringComparison.Ordinal))
                domain ??= ParseDay(warning[(warning.LastIndexOf(' ') + 1)..].TrimEnd('.'));
            if (warning.StartsWith("Сертификат действует до ", StringComparison.Ordinal))
                tls ??= ParseDay(warning[(warning.LastIndexOf(' ') + 1)..].TrimEnd('.'));
        }
        return domain is null || tls < domain ? tls : domain;
    }

    internal static Urgency PaymentLevel(DateOnly today, Payment bill) =>
        bill.Overdue ? Urgency.Critical : ForDate(today, ParseDay(bill.Due));

    internal static TrayStatus From(Overview model)
    {
        var today = ServerDay(model);
        var down = model.Services.Count(s => s.State == "down");
        var deadlines = model.Services.Select(s => ForDate(today, Expiry(s)))
            .Concat(model.Payments.Select(p => PaymentLevel(today, p))).ToArray();
        int critical = deadlines.Count(level => level == Urgency.Critical);
        int soon = deadlines.Count(level => level == Urgency.Soon);
        var notes = new List<string>();
        if (down > 0) notes.Add($"Сбоев: {down}");
        if (critical > 0) notes.Add($"Срочных сроков: {critical}");
        if (soon > 0) notes.Add($"Через 2–5 дней: {soon}");
        if (!model.WorkerOk) notes.Add("Нет отчёта планировщика");
        if (model.Services.Any(s => s.State == "verifying")) notes.Add("Перепроверка");
        var level = down + critical > 0 ? Urgency.Critical : notes.Count > 0 ? Urgency.Soon : Urgency.Normal;
        return new(level, notes.Count == 0 ? "Всё в порядке" : string.Join(" · ", notes));
    }
}
