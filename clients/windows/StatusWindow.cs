namespace DigitalHealth;

internal sealed class StatusWindow : Form
{
    private readonly Label summary = new() { Dock = DockStyle.Top, Height = 42, Padding = new Padding(8), AutoEllipsis = true };
    private readonly ListView services = List("Сервис", "Состояние");
    private readonly ListView payments = List("Платёж", "Дата");
    private readonly Button check = new() { Text = "Проверить", AutoSize = true };
    private readonly Button open = new() { Text = "Ссылка на оплату", AutoSize = true };
    private readonly Button paid = new() { Text = "Оплачено", AutoSize = true };
    private readonly TabControl tabs = new() { Dock = DockStyle.Fill };
    private readonly Panel pairPanel = new() { Dock = DockStyle.Fill };
    private readonly Func<string, object, Task> act;

    internal StatusWindow(Uri? server, Func<string, string, Task> pair, Func<string, object, Task> action, Action<string> browse)
    {
        act = action;
        Text = "Digital Health";
        Size = new Size(620, 420);
        MinimumSize = new Size(445, 345);
        StartPosition = FormStartPosition.CenterScreen;
        Font = new Font("Segoe UI", 10);
        BuildPair(server, pair);
        BuildTab("Мониторы", services, check);
        BuildTab("Платежи", payments, open, paid);
        Controls.Add(tabs);
        Controls.Add(pairPanel);
        Controls.Add(summary);
        pairPanel.Visible = server is null;
        tabs.Visible = server is not null;
        PositionStatus("Подключение к Digital Health");
        check.Click += async (_, _) =>
        {
            if (services.SelectedItems.Count > 0 && services.SelectedItems[0].Tag is Service service)
                await Run(() => act("recheck", new { id = service.Id }), "Проверка поставлена в очередь.");
        };
        open.Click += (_, _) =>
        {
            if (payments.SelectedItems.Count > 0 && payments.SelectedItems[0].Tag is Payment bill)
                browse(bill.Href);
        };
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
            try { await Run(() => pair(endpoint.Text, code.Text), "Ожидаем данные сервера."); }
            finally { button.Enabled = true; }
        };
    }

    private static ListView List(string first, string second)
    {
        var view = new ListView { View = View.Details, FullRowSelect = true, MultiSelect = false, Dock = DockStyle.Fill };
        view.Columns.Add(first, 218);
        view.Columns.Add(second, 320);
        return view;
    }

    private void BuildTab(string label, ListView view, params Button[] actions)
    {
        var tab = new TabPage(label);
        var bar = new FlowLayoutPanel { Dock = DockStyle.Bottom, Height = 47, Padding = new Padding(4) };
        bar.Controls.AddRange(actions);
        tab.Controls.Add(view);
        tab.Controls.Add(bar);
        tabs.TabPages.Add(tab);
    }

    internal void ShowData(Overview model, DateTime at)
    {
        pairPanel.Visible = false;
        tabs.Visible = true;
        PositionStatus((model.WorkerOk ? "Обновлено " : "Планировщик требует внимания · ") + at.ToString("HH:mm:ss"));
        services.BeginUpdate();
        payments.BeginUpdate();
        services.Items.Clear();
        payments.Items.Clear();
        foreach (var service in model.Services)
        {
            var state = service.State switch { "ok" => "ОК", "down" => "Ожидает восстановления", "verifying" => "Перепроверка", "paused" => "Пауза",
                "maintenance" => "Технические работы", _ => "Ожидает проверки" };
            services.Items.Add(new ListViewItem([service.Name, state + (service.Latency is int ms ? $" · {ms} мс" : "")]) { Tag = service });
        }
        foreach (var bill in model.Payments)
            payments.Items.Add(new ListViewItem([bill.Name, bill.Due + (bill.Overdue ? " · Просрочен" : "")]) { Tag = bill });
        services.EndUpdate();
        payments.EndUpdate();
    }

    internal void ShowError(string text) => PositionStatus(text);
    private void PositionStatus(string text) => summary.Text = text;

    private async Task Run(Func<Task> task, string ok)
    {
        try
        {
            UseWaitCursor = true;
            await task();
            if (!IsDisposed) PositionStatus(ok);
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
