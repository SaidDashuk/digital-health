namespace DigitalHealth;

internal sealed class StatusWindow : Form
{
    private readonly Label summary = new() { Dock = DockStyle.Fill, TextAlign = ContentAlignment.MiddleLeft, AutoEllipsis = true, ForeColor = Color.FromArgb(65, 89, 102) };
    private readonly ListView services = List("Сервис", "Состояние");
    private readonly ListView payments = List("Платёж", "Примечание", "Дата");
    private readonly Button check = new() { Text = "Проверить", AutoSize = true };
    private readonly Button registrar = new() { Text = "Регистратор", AutoSize = true };
    private readonly Button hosting = new() { Text = "Хостинг", AutoSize = true };
    private readonly Action<string> browse;
    private Uri? installation;
    private readonly Button open = new() { Text = "Ссылка на оплату", AutoSize = true };
    private readonly Button paid = new() { Text = "Оплачено", AutoSize = true };
    private readonly TabControl tabs = new() { Dock = DockStyle.Fill };
    private readonly TabPage servicesTab = new("Сервисы");
    private readonly TabPage paymentsTab = new("Платежи");
    private readonly TableLayoutPanel columns = new() { Dock = DockStyle.Fill, ColumnCount = 2, RowCount = 1 };
    private readonly Panel dashboard = new() { Dock = DockStyle.Fill, Padding = new Padding(12, 0, 12, 12) };
    private readonly Panel left;
    private readonly Panel right;
    private readonly Label serviceTitle = new();
    private readonly Label paymentTitle = new();
    private bool? wide;
    private readonly Panel pairPanel = new() { Dock = DockStyle.Fill };
    private readonly Func<string, object, Task> act;

    internal StatusWindow(Uri? server, Func<string, string, Task> pair, Func<string, object, Task> action, Action<string> browse)
    {
        act = action;
        this.browse = browse;
        installation = server;
        Text = "Digital Health";
        Font = new Font("Segoe UI", 10);
        AutoScaleDimensions = new SizeF(96, 96);
        AutoScaleMode = AutoScaleMode.Dpi;
        ClientSize = new Size(1040, 530);
        MinimumSize = new Size(445, 345);
        StartPosition = FormStartPosition.CenterScreen;
        BackColor = Color.FromArgb(242, 246, 248);
        var header = new Panel { Dock = DockStyle.Top, Height = 60, BackColor = Color.FromArgb(16, 49, 63), Padding = new Padding(16, 0, 16, 0) };
        var about = new LinkLabel { Text = "О приложении", Dock = DockStyle.Right, Width = 128, TextAlign = ContentAlignment.MiddleRight,
            LinkColor = Color.FromArgb(137, 236, 218), ActiveLinkColor = Color.White, LinkBehavior = LinkBehavior.HoverUnderline };
        about.LinkClicked += (_, _) => AboutWindow.Open(this, browse);
        var settings = new LinkLabel { Text = "Настройки", Dock = DockStyle.Right, Width = 99, TextAlign = ContentAlignment.MiddleRight,
            LinkColor = about.LinkColor, ActiveLinkColor = Color.White, LinkBehavior = LinkBehavior.HoverUnderline };
        settings.LinkClicked += (_, _) => SettingsWindow.Open(this);
        header.Controls.Add(new Label { Text = "Digital Health", Font = new Font(Font.FontFamily, 15, FontStyle.Bold),
            Dock = DockStyle.Fill, TextAlign = ContentAlignment.MiddleLeft, ForeColor = Color.White });
        header.Controls.Add(settings);
        header.Controls.Add(about);
        var status = new Panel { Dock = DockStyle.Top, Height = 42, Padding = new Padding(16, 0, 12, 0) };
        status.Controls.Add(summary);
        BuildPair(server, pair);
        left = BuildSection(serviceTitle, servicesTab.Text, services, check, registrar, hosting);
        right = BuildSection(paymentTitle, paymentsTab.Text, payments, open, paid);
        registrar.Click += (_, _) => Visit(SelectedService?.Registrar?.Url);
        hosting.Click += (_, _) => Visit(SelectedService?.Hosting?.Url);
        AttachMenu(services);
        AttachMenu(payments);
        columns.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 50));
        columns.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 50));
        columns.RowStyles.Add(new RowStyle(SizeType.Percent, 100));
        tabs.TabPages.AddRange([servicesTab, paymentsTab]);
        dashboard.Controls.Add(columns);
        dashboard.Controls.Add(tabs);
        Controls.Add(dashboard);
        Controls.Add(pairPanel);
        Controls.Add(status);
        Controls.Add(header);
        pairPanel.Visible = server is null;
        dashboard.Visible = server is not null;
        dashboard.SizeChanged += (_, _) => ArrangeDashboard();
        DpiChanged += (_, _) => ArrangeDashboard();
        ArrangeDashboard();
        PositionStatus(server is null ? "Подключение к Digital Health" : "Получаем данные сервера…");
        check.Click += async (_, _) =>
        {
            if (services.SelectedItems.Count > 0 && services.SelectedItems[0].Tag is Service service)
                await Run(() => act("recheck", new { id = service.Id }), "Проверка поставлена в очередь.");
        };
        open.Click += (_, _) => Visit(SelectedPayment?.Href);
        paid.Click += async (_, _) =>
        {
            if (payments.SelectedItems.Count == 0 || payments.SelectedItems[0].Tag is not Payment bill) return;
            using var confirm = new Form { Text = "Подтвердить оплату", Size = new Size(355, 185), StartPosition = FormStartPosition.CenterParent };
            var grid = new FlowLayoutPanel { FlowDirection = FlowDirection.TopDown, WrapContents = false, Dock = DockStyle.Fill, Padding = new Padding(12), AutoScroll = true };
            grid.Controls.Add(new Label { Text = bill.Name + " · " + bill.Due, AutoSize = true });
            var next = new DateTimePicker { Format = DateTimePickerFormat.Short, Width = 200 };
            var hasNext = DateTime.TryParse(bill.Next, out var suggested);
            if (hasNext)
            {
                grid.Controls.Add(new Label { Text = "Следующая дата", AutoSize = true });
                next.Value = suggested;
                grid.Controls.Add(next);
            }
            var execute = new Button { Text = "Оплачено", DialogResult = DialogResult.OK, AutoSize = true };
            confirm.Controls.Add(grid);
            grid.Controls.Add(execute);
            confirm.AcceptButton = execute;
            if (confirm.ShowDialog(this) == DialogResult.OK)
                await Run(() => act("paid", new { id = bill.Id, expected_due = bill.Due, next_due = hasNext ? next.Value.ToString("yyyy-MM-dd") : "" }), "Оплата подтверждена.");
        };
    }

    private Service? SelectedService => services.SelectedItems.Count > 0 ? services.SelectedItems[0].Tag as Service : null;
    private Payment? SelectedPayment => payments.SelectedItems.Count > 0 ? payments.SelectedItems[0].Tag as Payment : null;

    private static bool IsWebLink(string? url) => Uri.TryCreate(url, UriKind.Absolute, out var uri) &&
        uri.Scheme is "https" or "http" && string.IsNullOrEmpty(uri.UserInfo) && uri.Host.Length > 0;

    private void Visit(string? url)
    {
        if (IsWebLink(url)) browse(url!);
    }

    internal ContextMenuStrip RowMenu(object row)
    {
        var menu = new ContextMenuStrip();
        void Link(string text, string? url)
        {
            var item = menu.Items.Add(text, null, (_, _) => Visit(url));
            item.Enabled = IsWebLink(url);
        }
        string? Edit(string page, int id) => installation is null ? null :
            new Uri(installation, $"index.php?page={page}&id={id}").AbsoluteUri;
        if (row is Service service)
        {
            Link("Регистратор", service.Registrar?.Url);
            Link("Хостинг", service.Hosting?.Url);
            menu.Items.Add(new ToolStripSeparator());
            Link("Настройки", Edit("service", service.Id));
        }
        else if (row is Payment bill)
        {
            Link("Продлить / оплатить", bill.Href);
            Link("Настройки", Edit("bill", bill.Id));
        }
        return menu;
    }

    private void AttachMenu(ListView view)
    {
        void ShowRow(ListViewItem? item, Point point)
        {
            if (item?.Tag is null) return;
            item.Selected = true;
            var menu = RowMenu(item.Tag);
            menu.Closed += (_, _) => BeginInvoke(menu.Dispose);
            menu.Show(view, point);
        }
        view.MouseDoubleClick += (_, e) =>
        {
            if (e.Button == MouseButtons.Left) ShowRow(view.GetItemAt(e.X, e.Y), e.Location);
        };
        view.MouseUp += (_, e) =>
        {
            if (e.Button == MouseButtons.Right) ShowRow(view.GetItemAt(e.X, e.Y), e.Location);
        };
        view.KeyDown += (_, e) =>
        {
            if (e.KeyCode != Keys.Enter && e.KeyCode != Keys.Apps && !(e.Shift && e.KeyCode == Keys.F10)) return;
            if (view.SelectedItems.Count == 0) return;
            var item = view.SelectedItems[0];
            e.SuppressKeyPress = true;
            ShowRow(item, new Point(item.Bounds.Left + 12, item.Bounds.Bottom));
        };
    }

    protected override void OnFormClosing(FormClosingEventArgs e)
    {
        if (e.CloseReason == CloseReason.UserClosing)
        {
            e.Cancel = true;
            Hide();
        }
        base.OnFormClosing(e);
    }

    internal void RestoreFromTray()
    {
        if (WindowState == FormWindowState.Minimized) WindowState = FormWindowState.Normal;
        Show();
        Activate();
    }

    private void BuildPair(Uri? server, Func<string, string, Task> pair)
    {
        var grid = new FlowLayoutPanel { FlowDirection = FlowDirection.TopDown, WrapContents = false, Dock = DockStyle.Fill, Padding = new Padding(12), AutoScroll = true };
        var endpoint = new TextBox { Text = server?.ToString() ?? "https://caid.ru/digitalhealth/", Width = 380 };
        var code = new TextBox { MaxLength = 10, Width = 190, UseSystemPasswordChar = true };
        var button = new Button { Text = "Подключить", AutoSize = true };
        grid.Controls.Add(new Label { Text = "Адрес Digital Health", AutoSize = true });
        grid.Controls.Add(endpoint);
        grid.Controls.Add(new Label { Text = "Код из раздела «Устройства»", AutoSize = true });
        grid.Controls.Add(code);
        grid.Controls.Add(button);
        pairPanel.Controls.Add(grid);
        button.Click += async (_, _) =>
        {
            button.Enabled = false;
            try
            {
                await Run(async () =>
                {
                    await pair(endpoint.Text, code.Text);
                    installation = Api.ServerUri(endpoint.Text);
                    if (pairPanel.Visible)
                    {
                        pairPanel.Visible = false;
                        dashboard.Visible = true;
                        PositionStatus("Ожидаем данные сервера.");
                    }
                }, null);
            }
            finally { button.Enabled = true; }
        };
    }

    private static ListView List(params string[] titles)
    {
        var view = new ListView { View = View.Details, FullRowSelect = true, MultiSelect = false, Dock = DockStyle.Fill,
            HideSelection = false, BorderStyle = BorderStyle.None, HeaderStyle = ColumnHeaderStyle.Nonclickable, ShowItemToolTips = true };
        foreach (var title in titles) view.Columns.Add(title);
        view.OwnerDraw = true;
        view.DrawItem += (_, e) => e.DrawDefault = true;
        view.DrawSubItem += (_, e) => e.DrawDefault = true;
        view.DrawColumnHeader += (_, e) =>
        {
            using var fill = new SolidBrush(Color.FromArgb(229, 239, 242));
            using var bold = new Font(view.Font, FontStyle.Bold);
            e.Graphics.FillRectangle(fill, e.Bounds);
            var text = Rectangle.Inflate(e.Bounds, -view.LogicalToDeviceUnits(4), 0);
            TextRenderer.DrawText(e.Graphics, e.Header?.Text, bold, text, Color.FromArgb(16, 49, 63),
                TextFormatFlags.Left | TextFormatFlags.VerticalCenter | TextFormatFlags.SingleLine | TextFormatFlags.EndEllipsis);
        };
        view.ClientSizeChanged += (_, _) =>
        {
            var width = view.ClientSize.Width - 2;
            if (width < 100) return;
            if (titles.Length == 3)
            {
                var dateWidth = view.LogicalToDeviceUnits(108);
                var nameWidth = (width - dateWidth) * 49 / 100;
                view.Columns[0].Width = nameWidth;
                view.Columns[1].Width = width - dateWidth - nameWidth;
                view.Columns[2].Width = dateWidth;
                return;
            }
            var details = Math.Min(width * 62 / 100, view.LogicalToDeviceUnits(286));
            view.Columns[0].Width = width - details;
            view.Columns[1].Width = details;
        };
        return view;
    }

    private Panel BuildSection(Label heading, string label, ListView view, params Button[] actions)
    {
        var section = new Panel { Dock = DockStyle.Fill, Padding = new Padding(10, 0, 10, 0), BackColor = Color.White, Margin = new Padding(4, 0, 4, 0) };
        heading.Text = label;
        heading.Dock = DockStyle.Top;
        heading.Height = 48;
        heading.TextAlign = ContentAlignment.MiddleLeft;
        heading.Font = new Font(Font.FontFamily, 13, FontStyle.Bold);
        heading.ForeColor = Color.FromArgb(10, 100, 94);
        var bar = new FlowLayoutPanel { Dock = DockStyle.Bottom, Height = 52, Padding = new Padding(0, 6, 0, 0) };
        foreach (var button in actions)
        {
            button.Enabled = false;
            button.Padding = new Padding(6, 1, 6, 1);
        }
        view.SelectedIndexChanged += (_, _) =>
        {
            UpdateActions();
        };
        bar.Controls.AddRange(actions);
        section.Controls.Add(view);
        section.Controls.Add(bar);
        section.Controls.Add(heading);
        return section;
    }

    private void UpdateActions()
    {
        check.Enabled = SelectedService is not null;
        registrar.Enabled = IsWebLink(SelectedService?.Registrar?.Url);
        hosting.Enabled = IsWebLink(SelectedService?.Hosting?.Url);
        open.Enabled = IsWebLink(SelectedPayment?.Href);
        paid.Enabled = SelectedPayment is not null;
    }

    private void ArrangeDashboard()
    {
        var showBoth = dashboard.ClientSize.Width >= LogicalToDeviceUnits(900);
        if (wide == showBoth) return;
        wide = showBoth;
        dashboard.SuspendLayout();
        serviceTitle.Visible = paymentTitle.Visible = showBoth;
        if (showBoth)
        {
            columns.Controls.Add(left, 0, 0);
            columns.Controls.Add(right, 1, 0);
        }
        else
        {
            servicesTab.Controls.Add(left);
            paymentsTab.Controls.Add(right);
        }
        columns.Visible = showBoth;
        tabs.Visible = !showBoth;
        dashboard.ResumeLayout(true);
    }

    internal void ShowData(Overview model, DateTime at)
    {
        pairPanel.Visible = false;
        dashboard.Visible = true;
        PositionStatus((model.WorkerOk ? "Обновлено " : "Планировщик требует внимания · ") + at.ToString("HH:mm:ss"));
        services.BeginUpdate();
        payments.BeginUpdate();
        var serviceId = (services.SelectedItems.Count == 0 ? null : services.SelectedItems[0].Tag as Service)?.Id;
        var paymentId = (payments.SelectedItems.Count == 0 ? null : payments.SelectedItems[0].Tag as Payment)?.Id;
        services.Items.Clear();
        payments.Items.Clear();
        var today = TrayStatus.ServerDay(model);
        foreach (var service in model.Services)
        {
            var state = service.State switch { "ok" => "ОК", "down" => "Ожидает восстановления", "verifying" => "Перепроверка", "paused" => "Пауза",
                "maintenance" => "Технические работы", _ => "Ожидает проверки" };
            var info = state + (service.Latency is int ms ? $" · {ms} мс" : "");
            var expires = TrayStatus.Expiry(service);
            var level = TrayStatus.ForDate(today, expires);
            if (level != Urgency.Normal) info += $" · до {expires:dd.MM.yyyy}";
            var details = new List<string>(service.Warnings ?? []);
            if (service.Registrar?.Name is { Length: > 0 } reg) details.Add("Регистратор · " + reg);
            if (service.Hosting?.Name is { Length: > 0 } host) details.Add("Хостинг · " + host);
            foreach (var linked in model.Payments.Where(p => p.ServiceId == service.Id))
                details.Add($"Платёж · {linked.Name} · {linked.Due}");
            var tip = string.Join(Environment.NewLine, details);
            var item = services.Items.Add(new ListViewItem([service.Name, info]) { Tag = service,
                ToolTipText = (service.Name + " · " + info + Environment.NewLine + tip).TrimEnd() });
            item.UseItemStyleForSubItems = false;
            item.SubItems[1].ForeColor = (service.State, level) switch
            {
                ("down", _) or (_, Urgency.Critical) => Color.Firebrick,
                ("verifying", _) or (_, Urgency.Soon) => Color.FromArgb(170, 78, 0),
                ("ok", _) => Color.FromArgb(0, 105, 94), _ => Color.DimGray
            };
            item.Selected = serviceId == service.Id;
        }
        foreach (var bill in model.Payments)
        {
            var note = bill.Notes?.Trim() ?? "";
            var shortNote = note.ReplaceLineEndings(" ").Replace('\t', ' ');
            var info = bill.Due + (bill.Overdue ? " !" : "");
            var linked = model.Services.FirstOrDefault(s => s.Id == bill.ServiceId);
            var item = payments.Items.Add(new ListViewItem([bill.Name, shortNote, info]) { Tag = bill,
                ToolTipText = bill.Name + " · " + bill.Due + (bill.Overdue ? " · Просрочен" : "") +
                    (note.Length == 0 ? "" : Environment.NewLine + note) +
                    (linked == null ? "" : Environment.NewLine + "Сервис · " + linked.Name) });
            var level = TrayStatus.PaymentLevel(today, bill);
            if (level != Urgency.Normal)
            {
                item.UseItemStyleForSubItems = false;
                item.SubItems[2].ForeColor = level == Urgency.Critical ? Color.Firebrick : Color.FromArgb(170, 78, 0);
            }
            item.Selected = paymentId == bill.Id;
        }
        services.EndUpdate();
        payments.EndUpdate();
        UpdateActions();
    }

    internal void ShowOffline() => PositionStatus("Нет связи с сервером. Данные могут быть устаревшими.");
    private void PositionStatus(string text) => summary.Text = text;

    private async Task Run(Func<Task> task, string? ok)
    {
        try
        {
            UseWaitCursor = true;
            await task();
            if (!IsDisposed && ok is not null) PositionStatus(ok);
        }
        catch (Exception error)
        {
            if (!IsDisposed) PositionStatus(error.Message);
        }
        finally
        {
            if (!IsDisposed) UseWaitCursor = false;
        }
    }
}
