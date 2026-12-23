using System.Reflection;

namespace DigitalHealth;

internal sealed class AboutWindow : Form
{
    private const string Repository = "https://github.com/SaidDashuk/digital-health";

    internal AboutWindow(Action<string> browse)
    {
        var version = typeof(AboutWindow).Assembly.GetCustomAttribute<AssemblyInformationalVersionAttribute>()!
            .InformationalVersion.Split('+')[0];
        Text = "О приложении";
        Font = new Font("Segoe UI", 10);
        AutoScaleDimensions = new SizeF(96, 96);
        AutoScaleMode = AutoScaleMode.Dpi;
        ClientSize = new Size(466, 404);
        FormBorderStyle = FormBorderStyle.FixedDialog;
        MaximizeBox = MinimizeBox = ShowInTaskbar = false;
        BackColor = Color.White;
        ForeColor = Color.FromArgb(16, 49, 63);
        var teal = Color.FromArgb(0, 105, 94);

        void Line(string text, int y, int height, float size = 10, bool bold = false)
        {
            Controls.Add(new Label
            {
                Text = text, Bounds = new Rectangle(24, y, 418, height),
                Font = new Font(Font.FontFamily, size, bold ? FontStyle.Bold : FontStyle.Regular)
            });
        }
        void Link(string text, int x, int y, string url)
        {
            var link = new LinkLabel { Text = text, AutoSize = true, Location = new Point(x, y), LinkColor = teal };
            link.LinkClicked += (_, _) => browse(url);
            Controls.Add(link);
        }

        Line("Digital Health", 16, 42, 21, true);
        Line($"Windows   ·   Версия {version}", 60, 26);
        Line("Следит за доступностью сайтов и серверов, сообщает о сбоях и напоминает о продлении услуг.", 99, 55);
        Line("Саид Нигматулин", 161, 30, 14, true);
        Line("Автор проекта, актёр, режиссёр и продюсер", 195, 26);
        Link("Сайт автора · caid.ru", 24, 223, "https://caid.ru/");
        Line("Проект с открытым исходным кодом", 267, 26, 11, true);
        Link("Исходный код на GitHub", 24, 298, Repository);
        Link("Лицензия MIT", 260, 298, Repository + "/blob/main/LICENSE");
        var footer = new TableLayoutPanel
        {
            Dock = DockStyle.Bottom, AutoSize = true, ColumnCount = 2, RowCount = 1,
            Padding = new Padding(24, 8, 24, 20)
        };
        footer.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 100));
        footer.ColumnStyles.Add(new ColumnStyle(SizeType.AutoSize));
        footer.Controls.Add(new Label
        {
            Text = "© 2026 Саид Нигматулин", AutoSize = true, Anchor = AnchorStyles.Left, Margin = Padding.Empty
        }, 0, 0);
        var close = new Button
        {
            Text = "Закрыть", AutoSize = true, MinimumSize = new Size(108, 34),
            Margin = Padding.Empty, DialogResult = DialogResult.OK
        };
        footer.Controls.Add(close, 1, 0);
        Controls.Add(footer);
        AcceptButton = CancelButton = close;
    }

    internal static void Open(Form? owner, Action<string> browse)
    {
        using var dialog = new AboutWindow(browse)
        {
            StartPosition = owner is null ? FormStartPosition.CenterScreen : FormStartPosition.CenterParent
        };
        dialog.ShowDialog(owner);
    }
}
