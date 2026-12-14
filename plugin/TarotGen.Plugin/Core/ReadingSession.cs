namespace TarotGen.Plugin.Core;

/// <summary>A reading on the Reading tab, and what the tab has to say about it.</summary>
public sealed class ShownReading
{
    internal ShownReading(string id, Reading reading, string? notice = null)
    {
        this.Id = id;
        this.Reading = reading;
        this.Notice = notice;
    }

    /// <summary>The id it was asked for by. A locked reading's own answer doesn't name it.</summary>
    public string Id { get; }

    public Reading Reading { get; internal set; }

    /// <summary>Something the player should know about how it was drawn; null when all went as asked.</summary>
    public string? Notice { get; }

    /// <summary>True while the site is being asked to lock it.</summary>
    public bool Locking { get; internal set; }

    /// <summary>Why a reading just drawn isn't locked, when it should have been.</summary>
    public string? LockError { get; internal set; }
}

/// <summary>
/// What the Reading tab shows: the reading the player last asked for. Each request takes a
/// turn, and an answer may set the tab only while nothing newer has been asked of it, so a
/// slow one can't put an earlier reading over a later one.
/// </summary>
public sealed class ReadingSession
{
    private readonly TarotApiClient api;
    private readonly Lock gate = new();

    private long turns;
    private long current;
    private CancellationTokenSource? asking;

    public ReadingSession(TarotApiClient api) => this.api = api;

    /// <summary>The code or link in the tab's box.</summary>
    public string Code { get; set; } = string.Empty;

    /// <summary>The reading on show; null when there is none, or while another is being opened.</summary>
    public ShownReading? Shown { get; private set; }

    /// <summary>The reading that was on show when one that couldn't be opened was asked for.</summary>
    public ShownReading? Previous { get; private set; }

    /// <summary>True while the site is being asked for a reading, or to unlock one.</summary>
    public bool Loading { get; private set; }

    /// <summary>Why the last request didn't work; null when it did.</summary>
    public string? Error { get; private set; }

    /// <summary>Open a reading by its code or share link. The task ends once it is handled, and never fails.</summary>
    public Task OpenAsync(string idOrUrl)
    {
        var id = TarotApiClient.ExtractReadingId(idOrUrl);
        long turn;
        CancellationToken ct;
        lock (this.gate)
        {
            this.Code = idOrUrl;
            // What was open comes off the tab at once, so an error never stands over a
            // reading it isn't about; it can be brought back.
            this.Previous = this.Shown ?? this.Previous;
            this.Shown = null;
            (turn, ct) = this.Begin();
            if (id is null)
                this.End("That doesn't look like a reading code or a share link.");
        }

        return id is null ? Task.CompletedTask : Task.Run(() => this.AskAsync(turn, id, this.api.GetReadingAsync(id, ct)));
    }

    /// <summary>Open the locked reading on show with its password. It stays up when the password is refused.</summary>
    public Task UnlockAsync(string password)
    {
        long turn;
        CancellationToken ct;
        string id;
        lock (this.gate)
        {
            if (this.Shown is not { Reading.Locked: true } shown || this.Loading)
                return Task.CompletedTask;
            id = shown.Id;
            (turn, ct) = this.Begin();
        }

        return Task.Run(() => this.AskAsync(turn, id, this.api.UnlockReadingAsync(id, password, ct)));
    }

    /// <summary>Give up on the request in flight.</summary>
    public void Cancel()
    {
        lock (this.gate)
        {
            if (!this.Loading)
                return;
            this.Begin();
            this.End(error: null);
            this.BringBack();
        }
    }

    /// <summary>Put the reading that was open before a failed request back on show.</summary>
    public void GoBack()
    {
        lock (this.gate)
            this.BringBack();
    }

    /// <summary>
    /// Ask the site to lock <paramref name="shown"/>, so no more cards can be drawn into
    /// it. A failure leaves it on show with <see cref="ShownReading.LockError"/> saying why.
    /// </summary>
    public Task LockAsync(ShownReading shown)
    {
        lock (this.gate)
        {
            if (shown.Locking)
                return Task.CompletedTask;
            shown.Locking = true;
            shown.LockError = null;
        }

        return Task.Run(async () =>
        {
            try
            {
                shown.Reading = await this.api.FinalizeReadingAsync(shown.Id, this.api.Token).ConfigureAwait(false) ?? shown.Reading;
            }
            catch (Exception ex)
            {
                shown.LockError = ErrorMessage.From(ex);
            }
            finally
            {
                shown.Locking = false;
            }
        });
    }

    /// <summary>The place in line of a request made now, for <see cref="Show"/> when it is answered.</summary>
    internal long TakeTurn()
    {
        lock (this.gate)
            return ++this.turns;
    }

    /// <summary>
    /// Show a reading the plugin drew, asked for at <paramref name="turn"/>. False, and
    /// nothing changes, when the player has asked the tab for another one since.
    /// </summary>
    internal bool Show(long turn, ShownReading drawn)
    {
        lock (this.gate)
        {
            if (this.current > turn)
                return false;

            var superseded = this.asking;
            this.asking = null;
            this.current = turn;
            this.Answered(drawn);
            superseded?.Cancel();
            superseded?.Dispose();
            return true;
        }
    }

    private async Task AskAsync(long turn, string id, Task<Reading?> asked)
    {
        Reading? reading = null;
        string? error = null;
        try
        {
            reading = await asked.ConfigureAwait(false);
            if (reading is null)
                error = ErrorMessage.Unreadable;
        }
        catch (Exception ex)
        {
            error = ErrorMessage.From(ex);
        }

        lock (this.gate)
        {
            if (this.current != turn)
                return;
            if (reading is null)
                this.End(error);
            else
                this.Answered(new ShownReading(id, reading));
        }
    }

    private (long Turn, CancellationToken Ct) Begin()
    {
        var superseded = this.asking;
        this.asking = CancellationTokenSource.CreateLinkedTokenSource(this.api.Token);
        this.current = ++this.turns;
        this.Loading = true;
        this.Error = null;
        // Last, as whatever was waiting on it may run on from here.
        superseded?.Cancel();
        superseded?.Dispose();
        return (this.current, this.asking.Token);
    }

    private void Answered(ShownReading reading)
    {
        this.Shown = reading;
        this.Previous = null;
        this.Code = reading.Id;
        this.End(error: null);
    }

    private void End(string? error)
    {
        this.Loading = false;
        this.Error = error;
        this.asking?.Dispose();
        this.asking = null;
    }

    private void BringBack()
    {
        if (this.Previous is not { } before)
            return;
        this.Shown = before;
        this.Previous = null;
        this.Code = before.Id;
        this.Error = null;
    }
}
