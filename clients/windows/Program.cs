using System.Diagnostics;
using System.Drawing.Drawing2D;
using System.Runtime.InteropServices;

namespace DigitalHealth;

internal static class Program
{
    [STAThread]
    private static void Main(string[] args)
    {
        using var instance = new Mutex(true, @"Local\DigitalHealthTray", out var first);
        if (!first) return;
        ApplicationConfiguration.Initialize();
        Application.Run(new Tray(!args.Contains("--tray")));
    }
}

internal sealed class Tray : ApplicationContext
{
    private readonly Api api = new();
    private readonly NotifyIcon icon = new() { Icon = SystemIcons.Application, Visible = true, Text = "Digital Health" };
    private readonly System.Windows.Forms.Timer timer = new() { Interval = PollHealth.IntervalMs };
    private readonly PollHealth health = new();
    private readonly Icon green = MakeIcon(Color.FromArgb(0, 164, 87));
    private readonly Icon orange = MakeIcon(Color.DarkOrange);
    private readonly Icon red = MakeIcon(Color.FromArgb(221, 39, 51));
    private readonly Icon grey = MakeIcon(Color.SlateGray);
    private Installation? installation = Settings.Load();
    private Overview? data;
    private StatusWindow? window;
    private long cursor = -1;
    private bool busy;
    private DateTime updatedAt;
    private bool schedulerWarning;

    internal Tray(bool show)
    {
        var menu = new ContextMenuStrip();
        menu.Items.Add("Открыть сводку", null, (_, _) => Open());
        menu.Items.Add("Обновить", null, async (_, _) => await Refresh());
        menu.Items.Add("Кабинет в браузере", null, (_, _) => Browse((installation?.Server ?? new Uri("https://caid.ru/digitalhealth/")).ToString()));
        menu.Items.Add("Настройки", null, (_, _) => SettingsWindow.Open(VisibleOwner));
        menu.Items.Add("Отключить устройство", null, async (_, _) => await Disconnect());
        menu.Items.Add(new ToolStripSeparator());
        menu.Items.Add("О приложении", null, (_, _) => AboutWindow.Open(VisibleOwner, Browse));
        menu.Items.Add("Выйти из приложения", null, (_, _) => ExitThread());
        icon.ContextMenuStrip = menu;
        icon.MouseClick += (_, e) => { if (e.Button == MouseButtons.Left) Open(); };
        icon.BalloonTipClicked += (_, _) => Open();
        timer.Tick += async (_, _) => await Refresh();
        timer.Start();
        if (show) Open();
        _ = Refresh();
    }

    private static Icon MakeIcon(Color color)
    {
        using var bitmap = new Bitmap(32, 32);
        using var graphics = Graphics.FromImage(bitmap);
        graphics.SmoothingMode = SmoothingMode.AntiAlias;
        using var fill = new SolidBrush(color);
        graphics.FillEllipse(fill, 2, 2, 28, 28);
        using var pen = new Pen(Color.White, 2.5f) { LineJoin = LineJoin.Round };
        graphics.DrawLines(pen, [new Point(6, 16), new Point(12, 16), new Point(15, 10),
            new Point(18, 23), new Point(21, 15), new Point(26, 15)]);
        var handle = bitmap.GetHicon();
        using var shared = Icon.FromHandle(handle);
        var copy = (Icon)shared.Clone();
        DestroyIcon(handle);
        return copy;
    }

    [DllImport("user32.dll")]
    private static extern bool DestroyIcon(IntPtr handle);

    private async Task Refresh()
    {
        var current = installation;
        if (current is null || busy) return;
        busy = true;
        try
        {
            Overview received;
            try
            {
                received = await api.Refresh(current, cursor);
                if (received is not { Services: not null, Payments: not null, Events: not null })
                    throw new System.Text.Json.JsonException();
            }
            catch (UnauthorizedAccessException)
            {
                if (current != installation) return;
                await Disconnect(localOnly: true);
                Show("Digital Health", "Доступ отозван. Подключите устройство снова.");
                return;
            }
            catch (Exception ex) when (ex is HttpRequestException or OperationCanceledException or
                InvalidOperationException or System.Text.Json.JsonException or IOException)
            {
                if (current != installation || !health.RecordFailure()) return;
                icon.Icon = grey;
                icon.Text = "Digital Health · нет свежих данных";
                window?.ShowOffline();
                Show("Digital Health", "Нет связи с сервером Digital Health. Три запроса подряд не удались.");
                return;
            }
            if (current != installation) return;
            health.Reset();
            updatedAt = DateTime.Now;
            if (cursor >= 0 && received.Events.Length > 0)
            {
                var latest = received.Events[^1];
                Show(latest.Title, received.Events.Length == 1 ? latest.Message : $"Новых событий: {received.Events.Length}");
            }
            cursor = received.Events.Length > 0 ? received.Events[^1].Id : received.Latest;
            data = received;
            var status = TrayStatus.From(received);
            icon.Icon = status.Level switch { Urgency.Critical => red, Urgency.Soon => orange, _ => green };
            var hint = "Digital Health · " + status.Hint;
            icon.Text = hint[..Math.Min(hint.Length, 127)];
            if (!received.WorkerOk && !schedulerWarning)
                Show("Digital Health", "Давно нет прохода планировщика.");
            schedulerWarning = !received.WorkerOk;
            window?.ShowData(data, updatedAt);
        }
        finally
        {
            busy = false;
        }
    }

    private void Show(string title, string text)
    {
        icon.ShowBalloonTip(8000, title[..Math.Min(title.Length, 63)], text[..Math.Min(text.Length, 180)], ToolTipIcon.Info);
    }

    private Form? VisibleOwner => window is { Visible: true } ? window : null;

    private void Open()
    {
        if (window is { IsDisposed: false })
        {
            window.RestoreFromTray();
            return;
        }
        window = new StatusWindow(installation?.Server, Pair, Act, Browse);
        window.FormClosed += (_, _) => window = null;
        if (data is not null) window.ShowData(data, updatedAt);
        if (health.Offline) window.ShowOffline();
        window.Show();
    }

    private async Task Pair(string endpoint, string code)
    {
        var server = Api.ServerUri(endpoint);
        var result = await api.Pair(server, code.Trim());
        installation = new Installation(server, result.Token);
        Settings.Save(installation);
        health.Reset();
        cursor = -1;
        await Refresh();
    }

    private async Task Act(string route, object command)
    {
        if (installation is null) throw new InvalidOperationException("Подключите устройство.");
        await api.Action(installation, route, command);
        await Refresh();
    }

    private async Task Disconnect(bool localOnly = false)
    {
        if (!localOnly && installation is not null)
        {
            try
            {
                await api.Action(installation, "disconnect", new { });
            }
            catch (UnauthorizedAccessException) {}
            catch
            {
                MessageBox.Show("Не удалось отозвать доступ на сервере. Повторите при восстановлении связи.",
                    "Digital Health", MessageBoxButtons.OK, MessageBoxIcon.Warning);
                return;
            }
        }
        Settings.Clear();
        installation = null;
        health.Reset();
        schedulerWarning = false;
        icon.Text = "Digital Health";
        data = null;
        cursor = -1;
        icon.Icon = grey;
        window?.Dispose();
        window = null;
    }

    private static void Browse(string url)
    {
        if (Uri.TryCreate(url, UriKind.Absolute, out var uri) &&
            uri.Scheme is "http" or "https" && string.IsNullOrEmpty(uri.UserInfo))
        {
            Process.Start(new ProcessStartInfo(uri.AbsoluteUri) { UseShellExecute = true });
        }
    }

    protected override void ExitThreadCore()
    {
        timer.Dispose();
        icon.Visible = false;
        icon.Dispose();
        window?.Dispose();
        api.Dispose();
        green.Dispose();
        orange.Dispose();
        red.Dispose();
        grey.Dispose();
        base.ExitThreadCore();
    }
}
