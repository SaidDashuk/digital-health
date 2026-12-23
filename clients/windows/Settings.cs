using System.Security.Cryptography;
using System.Text.Json;
using Microsoft.Win32;

namespace DigitalHealth;

internal static class Settings
{
    private static readonly string SettingsFile = Path.Combine(
        Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "DigitalHealth", "connection.bin");

    internal static Installation? Load()
    {
        if (!File.Exists(SettingsFile)) return null;
        try
        {
            var data = ProtectedData.Unprotect(File.ReadAllBytes(SettingsFile), null, DataProtectionScope.CurrentUser);
            return JsonSerializer.Deserialize<Installation>(data);
        }
        catch (Exception ex) when (ex is IOException or CryptographicException or JsonException)
        {
            return null;
        }
    }

    internal static void Save(Installation settings)
    {
        var dir = Path.GetDirectoryName(SettingsFile)!;
        Directory.CreateDirectory(dir);
        var data = ProtectedData.Protect(JsonSerializer.SerializeToUtf8Bytes(settings), null, DataProtectionScope.CurrentUser);
        var temp = Path.Combine(dir, Guid.NewGuid().ToString("N") + ".tmp");
        try
        {
            File.WriteAllBytes(temp, data);
            File.Move(temp, SettingsFile, true);
        }
        finally
        {
            if (File.Exists(temp)) File.Delete(temp);
        }
    }

    internal static void Clear()
    {
        if (File.Exists(SettingsFile)) File.Delete(SettingsFile);
    }

}

internal sealed class StartupRegistration(string keyPath = @"Software\Microsoft\Windows\CurrentVersion\Run")
{
    private const string Name = "DigitalHealth";
    private static string Command => $"\"{Environment.ProcessPath ?? throw new IOException()}\" --tray";

    internal bool Enabled
    {
        get
        {
            using var key = Registry.CurrentUser.OpenSubKey(keyPath);
            return key?.GetValue(Name) is string entry && !string.IsNullOrWhiteSpace(entry);
        }
        set
        {
            using var key = Registry.CurrentUser.CreateSubKey(keyPath);
            if (value)
                key.SetValue(Name, Command);
            else
                key.DeleteValue(Name, false);
            if (!Equals(key.GetValue(Name), value ? Command : null))
                throw new IOException("Не удалось подтвердить изменение автозапуска.");
        }
    }
}
