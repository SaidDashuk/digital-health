namespace DigitalHealth;

internal sealed class PollHealth
{
    internal const int IntervalMs = 15_000;
    internal const int TimeoutSeconds = 25;
    private const int FailureLimit = 3;
    private int failures;

    internal bool Offline => failures >= FailureLimit;

    // Сигнал только при переходе через порог, один раз за серию ошибок.
    internal bool RecordFailure()
    {
        if (Offline) return false;
        return ++failures == FailureLimit;
    }

    internal void Reset() => failures = 0;
}
