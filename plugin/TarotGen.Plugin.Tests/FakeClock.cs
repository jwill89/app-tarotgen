namespace TarotGen.Plugin.Tests;

/// <summary>A clock that stands still until it is moved, and fires the timers it is moved past.</summary>
internal sealed class FakeClock : TimeProvider
{
    private readonly Lock gate = new();
    private readonly HashSet<FakeTimer> timers = [];
    private DateTimeOffset now = new(2026, 11, 14, 21, 7, 33, TimeSpan.Zero);

    public override DateTimeOffset GetUtcNow()
    {
        lock (this.gate)
            return this.now;
    }

    public void Advance(TimeSpan by)
    {
        List<FakeTimer> due;
        lock (this.gate)
        {
            this.now += by;
            due = this.timers.Where(t => t.At <= this.now).OrderBy(t => t.At).ToList();
            this.timers.ExceptWith(due);
        }

        due.ForEach(t => t.Fire());
    }

    public override ITimer CreateTimer(TimerCallback callback, object? state, TimeSpan dueTime, TimeSpan period)
    {
        var timer = new FakeTimer(this, callback, state);
        timer.Change(dueTime, period);
        return timer;
    }

    private sealed class FakeTimer(FakeClock clock, TimerCallback callback, object? state) : ITimer
    {
        public DateTimeOffset At { get; private set; }

        public void Fire() => callback(state);

        public bool Change(TimeSpan dueTime, TimeSpan period)
        {
            Assert.Equal(Timeout.InfiniteTimeSpan, period);
            lock (clock.gate)
            {
                clock.timers.Remove(this);
                if (dueTime == Timeout.InfiniteTimeSpan)
                    return true;
                this.At = clock.now + dueTime;
                clock.timers.Add(this);
            }

            return true;
        }

        public void Dispose()
        {
            lock (clock.gate)
                clock.timers.Remove(this);
        }

        public ValueTask DisposeAsync()
        {
            this.Dispose();
            return ValueTask.CompletedTask;
        }
    }
}
