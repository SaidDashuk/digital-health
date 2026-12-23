namespace DigitalHealth.Tests;

internal static class Checks
{
    private static void Expect(bool condition, string message)
    {
        if (!condition) throw new InvalidOperationException(message);
        Console.WriteLine("OK  " + message);
    }

    private static IEnumerable<Control> Children(Control parent) =>
        parent.Controls.Cast<Control>().SelectMany(child => Children(child).Prepend(child));

    [STAThread]
    private static void Main(string[] args)
    {
        var today = new DateOnly(2026, 12, 30);
        var service = new Service(1, "Сайт", "ok", 40);
        var normal = new Overview([service], [], [], 0, true, "2026-12-30");
        Expect(TrayStatus.From(normal).Level == Urgency.Normal, "Обычное состояние зелёное");
        foreach (var (days, expected) in new[] { (-1, Urgency.Critical), (0, Urgency.Critical), (1, Urgency.Critical),
                     (2, Urgency.Soon), (3, Urgency.Soon), (4, Urgency.Soon), (5, Urgency.Soon), (6, Urgency.Normal) })
        {
            var date = today.AddDays(days).ToString("yyyy-MM-dd");
            var bill = new Payment(4, "Подписка", date, null, "", null, null, days < 0);
            Expect(TrayStatus.From(normal with { Payments = [bill] }).Level == expected &&
                TrayStatus.From(normal with { Services = [service with { Warnings = [$"Регистрация домена оплачена до {date}."] }] }).Level == expected &&
                TrayStatus.From(normal with { Services = [service with { Warnings = [$"Сертификат действует до {date}."] }] }).Level == expected,
                $"Срок платежа, домена и сертификата, дней до даты {days}");
        }
        Expect(TrayStatus.From(normal with { Services = [service with { Warnings =
            ["Сертификат действует до 2027-01-02.", "Регистрация домена оплачена до 2026-12-31."] }] }).Level == Urgency.Critical,
            "Самый срочный срок имеет приоритет");
        Expect(TrayStatus.From(normal with { Services = [service with { State = "down" }] }).Level == Urgency.Critical &&
            TrayStatus.From(normal with { WorkerOk = false }).Level == Urgency.Soon, "Цвет сбоя и задержки планировщика");
        Expect(TrayStatus.Expiry(service with { DomainExpiry = "2027-01-07", TlsExpiry = "2027-01-04" }) == today.AddDays(5)
            && TrayStatus.Expiry(service with { DomainExpiry = "2026-12-31" }) == today.AddDays(1),
            "Сроки из полей API без текстового предупреждения");
        var health = new PollHealth();
        Expect(!health.RecordFailure() && !health.RecordFailure() && !health.Offline, "Первые две ошибки без предупреждения");
        health.Reset();
        Expect(!health.RecordFailure() && !health.RecordFailure() && health.RecordFailure() && health.Offline,
            "После успеха нужны три новые ошибки подряд");
        Expect(!health.RecordFailure() && !health.RecordFailure(), "Нет повторов при продолжающемся сбое");
        health.Reset();
        Expect(!health.Offline && !health.RecordFailure() && !health.RecordFailure() && health.RecordFailure(),
            "Новое предупреждение после восстановления");

        Application.SetHighDpiMode(HighDpiMode.PerMonitorV2);
        Application.EnableVisualStyles();
        Application.SetCompatibleTextRenderingDefault(false);
        var visited = new List<string>();
        using var form = new StatusWindow(new Uri("https://example.org/digitalhealth/"), (_, _) => Task.CompletedTask,
            (_, _) => Task.CompletedTask, visited.Add);
        void Render(Form window, string name)
        {
            Application.DoEvents();
            if (args.Length == 0) return;
            using var bmp = new Bitmap(window.Width, window.Height);
            window.DrawToBitmap(bmp, new Rectangle(Point.Empty, window.Size));
            bmp.Save(Path.Combine(args[0], name + ".png"));
        }
        var data = new Overview([new Service(1, "Основной сайт", "ok", 125, Registrar: new Provider("Домены", "https://example.org/registrar")), new Service(2, "Хранилище", "down", null)],
            [new Payment(1, "example.org", "2026-12-10", null, "https://example.org/pay", null, null, true, 1, "Продление домена"),
             new Payment(2, "Подписка", "2027-01-03", null, "", null, null, false, Notes: "Хостинг\nТариф на год")], [], 0, true, "2026-12-30");
        form.ShowInTaskbar = false;
        form.Opacity = 0;
        form.Show();
        form.ShowData(data, DateTime.Now);
        var tabs = Children(form).OfType<TabControl>().Single();
        var lists = Children(form).OfType<ListView>().ToArray();
        var left = lists.Single(list => list.Columns[0].Text == "Сервис");
        var right = lists.Single(list => list.Columns[0].Text == "Платёж");
        void ResizeTo(int width) => form.ClientSize = form.LogicalToDeviceUnits(new Size(width, 500));
        ResizeTo(1040);
        Button FindButton(string caption) => Children(form).OfType<Button>().Single(b => b.Text == caption);
        Expect(!FindButton("Регистратор").Enabled && !FindButton("Хостинг").Enabled, "Кнопки отключены без выбора");
        left.Items[0].Selected = true;
        Render(form, "wide");
        Expect(FindButton("Регистратор").Enabled && !FindButton("Хостинг").Enabled, "Включена только заполненная ссылка");
        FindButton("Регистратор").PerformClick();
        using (var menu = form.RowMenu(data.Services[0]))
        {
            menu.Items[0].PerformClick();
            Expect(!menu.Items[1].Enabled && visited.SequenceEqual(["https://example.org/registrar", "https://example.org/registrar"]),
                "Ссылка регистратора совпадает в меню и кнопке");
            menu.Items[3].PerformClick();
            Expect(visited.Last() == "https://example.org/digitalhealth/index.php?page=service&id=1", "Переход в настройки конкретного сервиса");
        }
        using (var menu = form.RowMenu(data.Payments[0]))
        {
            menu.Items[0].PerformClick();
            menu.Items[1].PerformClick();
            Expect(visited[^2] == data.Payments[0].Href && visited[^1] == "https://example.org/digitalhealth/index.php?page=bill&id=1",
                "Меню платежа открывает оплату или карточку");
        }
        using (var menu = form.RowMenu(data.Payments[1]))
            Expect(!menu.Items[0].Enabled && menu.Items[1].Enabled, "Без платёжной ссылки доступны настройки");
        Expect(left.Items[0].ToolTipText.Contains("example.org") && right.Items[0].ToolTipText.Contains("Основной сайт"),
            "Показ связи сервиса и платежа");
        Expect(right.Columns.Cast<ColumnHeader>().Select(c => c.Text).SequenceEqual(["Платёж", "Примечание", "Дата"]) &&
            right.Items[0].SubItems[1].Text == "Продление домена" && right.Items[0].SubItems[2].ForeColor == Color.Firebrick,
            "Примечание между платежом и выделенной датой");
        Expect(right.Items[1].SubItems[1].Text == "Хостинг Тариф на год" && right.Items[1].ToolTipText.Contains("Хостинг\nТариф на год"),
            "Многострочное примечание в одной строке и полностью в подсказке");
        form.ShowData(data with { Payments = [data.Payments[0] with { Notes = null }, data.Payments[1]] }, DateTime.Now);
        Expect(right.Items[0].SubItems[1].Text == "", "Пустое примечание при отсутствии данных");
        form.ShowData(data, DateTime.Now);
        left.Items[1].Selected = true;
        Expect(!FindButton("Регистратор").Enabled, "Смена сервиса отключает предыдущую ссылку");
        Expect(!tabs.Visible && left.Visible && right.Visible && left.PointToScreen(Point.Empty).X < right.PointToScreen(Point.Empty).X,
            "Сервисы слева, платежи справа");
        right.Items[0].Selected = true;
        ResizeTo(500);
        Expect(tabs.Visible && left.Visible && !right.Visible, "В узком окне видны вкладки");
        tabs.SelectedIndex = 1;
        form.ShowData(data, DateTime.Now);
        Render(form, "narrow");
        Expect(right.Columns.Cast<ColumnHeader>().Sum(c => c.Width) <= right.ClientSize.Width &&
            right.Columns[1].Width >= right.LogicalToDeviceUnits(105), "В узком окне помещаются три колонки");
        Expect(right.Visible && !left.Visible && right.SelectedItems.Count == 1, "Выбор платежа сохранён при обновлении");
        ResizeTo(900);
        Expect(!tabs.Visible && left.Visible && right.Visible && right.Items.Count == 2 && left.Items.Count == 2,
            "На границе 900 возвращаются обе колонки");
        ResizeTo(899);
        Expect(tabs.Visible && right.Visible, "Возврат к выбранной вкладке");
        form.ShowOffline();
        Expect(Children(form).Any(c => c.Visible && c.Text.Contains("Нет связи")), "Отображается предупреждение");
        form.ShowData(data, DateTime.Now);
        Expect(Children(form).Any(c => c.Visible && c.Text.StartsWith("Обновлено")), "Успех возвращает сводку");
        Expect(lists.All(list => list.OwnerDraw) && Children(form).Any(c => c.Visible && c.Text == "Настройки"),
            "Оформление заголовков и ссылка на настройки");
        form.Close();
        Expect(!form.Visible && !form.IsDisposed, "Крестик скрывает сводку без завершения работы");
        form.RestoreFromTray();
        Expect(form.Visible && right.Visible && right.SelectedItems.Count == 1, "Восстановление из трея с выбранным платежом");
        using var about = new AboutWindow(_ => { }) { Opacity = 0 };
        about.Show();
        Render(about, "about");
        Expect(Children(about).OfType<LinkLabel>().Count() == 3 && Children(about).Any(c => c.Text == "Саид Нигматулин"),
            "Сведения об авторе и три ссылки");
        var close = Children(about).OfType<Button>().Single();
        var copyright = Children(about).Single(c => c.Text.StartsWith("©"));
        Rectangle Inside(Control c) => about.RectangleToClient(c.Parent!.RectangleToScreen(c.Bounds));
        Expect(about.ClientRectangle.Contains(Inside(close)) && !Inside(copyright).IntersectsWith(Inside(close)) &&
            close.Height >= about.LogicalToDeviceUnits(32), "Кнопка «Закрыть» целиком видна и не перекрывается подписью");
        about.Hide();
        about.BeginInvoke(close.PerformClick);
        Expect(about.ShowDialog(form) == DialogResult.OK && !about.Visible, "Закрытие окна сведений");

        var testKey = @"Software\DigitalHealth-Tests-" + Guid.NewGuid().ToString("N");
        var registration = new StartupRegistration(testKey);
        try
        {
            using var settings = new SettingsWindow(registration) { Opacity = 0 };
            settings.Show();
            Render(settings, "settings");
            var toggle = Children(settings).OfType<CheckBox>().Single();
            Expect(!toggle.Checked && toggle.Enabled && !registration.Enabled, "Открытие настроек не меняет автозапуск");
            registration.Enabled = true;
            using var key = Microsoft.Win32.Registry.CurrentUser.OpenSubKey(testKey);
            Expect(registration.Enabled && (string?)key?.GetValue("DigitalHealth") == $"\"{Environment.ProcessPath}\" --tray",
                "Регистрация команды в изолированном тестовом разделе");
            registration.Enabled = false;
            Expect(!registration.Enabled, "Снятие регистрации в тестовом разделе");
        }
        finally
        {
            Microsoft.Win32.Registry.CurrentUser.DeleteSubKey(testKey, false);
        }
    }
}
