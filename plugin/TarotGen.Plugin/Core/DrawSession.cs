namespace TarotGen.Plugin.Core;

/// <summary>The New Reading options that are kept from one session of the game to the next.</summary>
public interface IDrawOptions
{
    bool UseReversals { get; set; }

    bool UseAdditionalCards { get; set; }
}

/// <summary>
/// The New Reading tab: its options, and the draw they make. A drawn reading goes on the
/// Reading tab and is then locked when it is the linked account's, since the plugin can't
/// add cards to a reading and one it draws is complete. The lock comes last, so a lock
/// that fails can't hide the reading.
/// </summary>
public sealed class DrawSession
{
    private readonly TarotApiClient api;
    private readonly ReadingSession reading;
    private readonly CatalogSession catalog;
    private readonly MyReadings myReadings;
    private readonly IDrawOptions options;
    private readonly Action saveOptions;
    private readonly Lock gate = new();

    private int freeDrawCount = 1;

    /// <param name="saveOptions">Persists <paramref name="options"/>.</param>
    public DrawSession(
        TarotApiClient api,
        ReadingSession reading,
        CatalogSession catalog,
        MyReadings myReadings,
        IDrawOptions options,
        Action saveOptions)
    {
        this.api = api;
        this.reading = reading;
        this.catalog = catalog;
        this.myReadings = myReadings;
        this.options = options;
        this.saveOptions = saveOptions;
    }

    /// <summary>Raised, off the framework thread, once a drawn reading is on the Reading tab.</summary>
    public event Action? Shown;

    /// <summary>Whether cards may come up reversed.</summary>
    public bool UseReversals
    {
        get => this.options.UseReversals;
        set
        {
            this.options.UseReversals = value;
            this.saveOptions();
        }
    }

    /// <summary>Whether the deck's extra cards are drawn from too.</summary>
    public bool UseAdditionalCards
    {
        get => this.options.UseAdditionalCards;
        set
        {
            this.options.UseAdditionalCards = value;
            this.saveOptions();
        }
    }

    /// <summary>How many cards a free draw takes: always a number the picked deck can give.</summary>
    public int FreeDrawCount
    {
        get => this.catalog.SelectedDeck?.ClampDrawCount(this.freeDrawCount, this.UseAdditionalCards) ?? Math.Max(1, this.freeDrawCount);
        set => this.freeDrawCount = value;
    }

    /// <summary>The title the next reading gets; a linked account's only.</summary>
    public string Title { get; set; } = string.Empty;

    /// <summary>The password the next reading gets; a linked account's only.</summary>
    public string Password { get; set; } = string.Empty;

    /// <summary>Whether readings are drawn without the account's name on them.</summary>
    public bool HideUser { get; set; }

    public bool Drawing { get; private set; }

    public string? Error { get; private set; }

    /// <summary>
    /// A drawn reading the Reading tab didn't take, because the player had opened another
    /// there while it was being drawn. Without an account nothing else leads back to it.
    /// </summary>
    public ShownReading? Waiting { get; private set; }

    /// <summary>Pick a deck. Its extra cards are another deck's, so they start out left out.</summary>
    public void SelectDeck(Deck deck)
    {
        this.catalog.SelectDeck(deck);
        this.UseAdditionalCards = false;
    }

    /// <summary>
    /// Draw a reading with the options as they stand. The task ends once it is drawn and
    /// locked, and never fails.
    /// </summary>
    public Task StartAsync()
    {
        GenerateRequest request;
        Spread? spread;
        long turn;
        lock (this.gate)
        {
            if (this.Drawing || this.catalog.SelectedDeck is not { } deck)
                return Task.CompletedTask;
            this.Drawing = true;
            this.Error = null;
            spread = this.catalog.SelectedSpread;
            request = this.Request(deck, spread);
            turn = this.reading.TakeTurn();
        }

        return Task.Run(() => this.DrawAsync(request, spread, turn));
    }

    /// <summary>Put <see cref="Waiting"/> on the Reading tab.</summary>
    public void ShowWaiting()
    {
        if (this.Waiting is not { } waiting)
            return;
        this.Waiting = null;
        this.reading.Show(this.reading.TakeTurn(), waiting);
        this.Shown?.Invoke();
    }

    /// <summary>Forget the last draw's error.</summary>
    public void ClearError() => this.Error = null;

    private GenerateRequest Request(Deck deck, Spread? spread)
    {
        var linked = this.api.IsLinked;
        return new GenerateRequest
        {
            DeckId = deck.DeckId,
            NumberOfCards = spread?.CardCount ?? this.FreeDrawCount,
            UseReversals = this.UseReversals,
            UseAdditionalCards = this.UseAdditionalCards,
            SpreadId = spread?.SpreadId,
            ReadingName = linked && !string.IsNullOrWhiteSpace(this.Title) ? this.Title.Trim() : null,
            HideUser = linked && this.HideUser,
            Password = linked && this.Password.Length > 0 ? this.Password : null,
        };
    }

    private async Task DrawAsync(GenerateRequest request, Spread? spread, long turn)
    {
        Reading drawn;
        try
        {
            drawn = await this.api.GenerateAsync(request, this.api.Token).ConfigureAwait(false)
                ?? throw new InvalidDataException(ErrorMessage.Unreadable);
        }
        catch (Exception ex)
        {
            lock (this.gate)
            {
                this.Error = ErrorMessage.From(ex);
                this.Drawing = false;
            }

            return;
        }

        // The site draws freely when it doesn't know the spread it was asked for.
        var spreadGone = spread is not null && drawn.ReadingInfo?.Spread is null;
        if (spreadGone)
            this.catalog.Expire();
        var shown = new ShownReading(
            drawn.ReadingId,
            drawn,
            spreadGone ? $"\"{spread!.Name}\" is no longer on TarotGen.io, so these cards were drawn without a spread." : null);

        this.Finish(request, shown, turn);
        this.myReadings.MarkStale();

        if (drawn is { IsOwner: true, IsFinal: false })
            await this.reading.LockAsync(shown).ConfigureAwait(false);
    }

    private void Finish(GenerateRequest request, ShownReading shown, long turn)
    {
        bool onShow;
        lock (this.gate)
        {
            onShow = this.reading.Show(turn, shown);
            this.Waiting = onShow ? null : shown;
            // They were this reading's. Whatever has been typed since is the next one's.
            if (this.Title.Trim() == (request.ReadingName ?? string.Empty))
                this.Title = string.Empty;
            if (this.Password == (request.Password ?? string.Empty))
                this.Password = string.Empty;
            this.Drawing = false;
        }

        if (onShow)
            this.Shown?.Invoke();
    }
}
