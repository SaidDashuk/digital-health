using System.Security.Cryptography;
using System.Text.Json;
using Microsoft.Win32;

namespace DigitalHealth;

internal static class Settings
{
    private static readonly string SettingsFile = Path.Combine(
        Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "DigitalHealth", "connection.bin");
    private const string StartupKey = @"Software\Microsoft\Windows\CurrentVersion\Run";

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

    internal static bool StartWithWindows
    {
        get
        {
            using var key = Registry.CurrentUser.OpenSubKey(StartupKey);
            return key?.GetValue("DigitalHealth") is string;
        }
        set
        {
            using var key = Registry.CurrentUser.CreateSubKey(StartupKey);
            if (value)
                key.SetValue("DigitalHealth", "\"" + Environment.ProcessPath + "\"");
            else
                key.DeleteValue("DigitalHealth", false);
        }
    }
}
