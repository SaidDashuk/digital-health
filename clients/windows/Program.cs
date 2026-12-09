using System.Diagnostics;
using System.Drawing.Drawing2D;
using System.Runtime.InteropServices;

namespace DigitalHealth;

internal static class Program
{
    [STAThread]
    private static void Main()
    {
        using var instance = new Mutex(true, @"Local\DigitalHealthTray", out var first);
        if (!first) return;
        ApplicationConfiguration.Initialize();
        Application.Run(new Tray());
    }
}

internal sealed class Tray : ApplicationContext
{
    private readonly Api api = new();
    private readonly NotifyIcon icon = new() { Icon = SystemIcons.Application, Visible = true, Text = "Digital Health" };
    private readonly System.Windows.Forms.Timer timer = new() { Interval = 15_000 };
    private readonly ToolStripMenuItem startup = new("Запускать при входе в Windows") { CheckOnClick = true };
    private readonly Icon green = MakeIcon(Color.MediumSeaGreen);
    private readonly Icon yellow = MakeIcon(Color.Goldenrod);
    private readonly Icon red = MakeIcon(Color.IndianRed);
    private readonly Icon grey = MakeIcon(Color.SlateGray);
    private Installation? installation = Settings.Load();
    private Overview? data;
    private StatusWindow? window;
    private long cursor = -1;
    private bool busy;
    private bool unreachable;
    private bool schedulerWarning;

    internal Tray()
    {
        var menu = new ContextMenuStrip();
        menu.Items.Add("Открыть сводку", null, (_, _) => Open());
        menu.Items.Add("Обновить", null, async (_, _) => await Refresh());
        menu.Items.Add("Кабинет в браузере", null, (_, _) => Browse((installation?.Server ?? new Uri("https://caid.ru/digitalhealth/")).ToString()));
        startup.Checked = Settings.StartWithWindows;
        startup.CheckedChanged += (_, _) => Settings.StartWithWindows = startup.Checked;
        menu.Items.Add(startup);
        menu.Items.Add("Отключить устройство", null, async (_, _) => await Disconnect());
        menu.Items.Add(new ToolStripSeparator());
        menu.Items.Add("Выход", null, (_, _) => ExitThread());
        icon.ContextMenuStrip = menu;
        icon.DoubleClick += (_, _) => Open();
        icon.BalloonTipClicked += (_, _) => Open();
        timer.Tick += async (_, _) => await Refresh();
        timer.Start();
        if (installation is null) Open();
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
        if (installation is null || busy) return;
        busy = true;
        try
        {
            var received = await api.Refresh(installation, cursor);
            if (cursor >= 0 && received.Events.Length > 0)
            {
                var latest = received.Events[^1];
                Show(latest.Title, received.Events.Length == 1 ? latest.Message : $"Новых событий: {received.Events.Length}");
            }
            cursor = received.Events.Length > 0 ? received.Events[^1].Id : received.Latest;
            data = received;
            var down = received.Services.Count(s => s.State == "down");
            var waiting = received.Services.Any(s => s.State == "verifying");
            icon.Icon = down > 0 ? red : waiting || !received.WorkerOk ? yellow : green;
            icon.Text = $"Digital Health · сбоев {down}";
            if (!received.WorkerOk && !schedulerWarning)
                Show("Digital Health", "Давно нет прохода планировщика.");
            schedulerWarning = !received.WorkerOk;
            unreachable = false;
            window?.ShowData(data, DateTime.Now);
        }
        catch (UnauthorizedAccessException)
        {
            await Disconnect(localOnly: true);
            Show("Digital Health", "Доступ отозван. Подключите устройство снова.");
        }
        catch (Exception ex) when (ex is HttpRequestException or TaskCanceledException or InvalidOperationException or System.Text.Json.JsonException)
        {
            icon.Icon = grey;
            icon.Text = "Digital Health · нет свежих данных";
            window?.ShowError("Связь с Digital Health недоступна. Сводка может быть устаревшей.");
            if (!unreachable) Show("Digital Health", "Нет связи с сервером Digital Health.");
            unreachable = true;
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

    private void Open()
    {
        if (window is { IsDisposed: false })
        {
            window.Activate();
            return;
        }
        window = new StatusWindow(installation?.Server, Pair, Act, Browse);
        if (data is not null) window.ShowData(data, DateTime.Now);
        window.Show();
    }

    private async Task Pair(string endpoint, string code)
    {
        var server = Api.ServerUri(endpoint);
        var result = await api.Pair(server, code.Trim());
        installation = new Installation(server, result.Token);
        Settings.Save(installation);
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
        data = null;
        cursor = -1;
        icon.Icon = grey;
        window?.Close();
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
        yellow.Dispose();
        red.Dispose();
        grey.Dispose();
        base.ExitThreadCore();
    }
}
