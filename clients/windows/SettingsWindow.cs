namespace DigitalHealth;

internal sealed class SettingsWindow : Form
{
    internal SettingsWindow(StartupRegistration registration)
    {
        Text = "Настройки";
        Font = new Font("Segoe UI", 10);
        AutoScaleDimensions = new SizeF(96, 96);
        AutoScaleMode = AutoScaleMode.Dpi;
        FormBorderStyle = FormBorderStyle.FixedDialog;
        MaximizeBox = MinimizeBox = ShowInTaskbar = false;
        BackColor = Color.White;
        ForeColor = Color.FromArgb(16, 49, 63);
        AutoSize = true;
        AutoSizeMode = AutoSizeMode.GrowAndShrink;
        var layout = new TableLayoutPanel
        {
            AutoSize = true, AutoSizeMode = AutoSizeMode.GrowAndShrink, ColumnCount = 1,
            Dock = DockStyle.Fill, Padding = new Padding(20)
        };
        var startup = new CheckBox
        {
            Text = "Запускать Digital Health при входе в Windows", AutoSize = true,
            Font = new Font(Font, FontStyle.Bold), AutoCheck = false
        };
        var description = new Label
        {
            AutoSize = true, MaximumSize = new Size(410, 0), Margin = new Padding(3, 6, 3, 16),
            Text = "При автозапуске значок появится рядом с часами. Изменения сохраняются сразу."
        };
        var tray = new Label
        {
            AutoSize = true, MaximumSize = new Size(410, 0), Margin = new Padding(3, 0, 3, 18),
            Text = "Крестик скрывает окно в трей. Чтобы завершить работу, нажмите правой кнопкой на значок и выберите «Выйти из приложения»."
        };
        var close = new Button { Text = "Закрыть", MinimumSize = new Size(108, 34), AutoSize = true,
            Anchor = AnchorStyles.Right, DialogResult = DialogResult.OK };
        layout.Controls.Add(startup);
        layout.Controls.Add(description);
        layout.Controls.Add(tray);
        layout.Controls.Add(close);
        Controls.Add(layout);
        AcceptButton = CancelButton = close;

        void UpdateStartup(bool toggle)
        {
            try
            {
                if (toggle) registration.Enabled = !startup.Checked;
                startup.Checked = registration.Enabled;
            }
            catch (Exception ex) when (ex is IOException or UnauthorizedAccessException or System.Security.SecurityException)
            {
                startup.Enabled = false;
                description.Text = "Нет доступа к автозапуску Windows. Проверьте права пользователя и откройте настройки заново.";
                description.ForeColor = Color.Firebrick;
            }
        }
        UpdateStartup(false);
        startup.Click += (_, _) => UpdateStartup(true);
    }

    internal static void Open(Form? owner)
    {
        using var dialog = new SettingsWindow(new StartupRegistration())
        {
            StartPosition = owner is null ? FormStartPosition.CenterScreen : FormStartPosition.CenterParent
        };
        dialog.ShowDialog(owner);
    }
}
