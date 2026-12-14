namespace TarotGen.Plugin.Core;

/// <summary>
/// The decks and spreads a New Reading chooses from, and the player's picks. The game can
/// stay open for days, so the list is fetched again once it is <see cref="MaxAge"/> old,
/// behind the one on show, and the picks are carried over by id.
/// </summary>
public sealed class CatalogSession
{
    internal static readonly TimeSpan MaxAge = TimeSpan.FromMinutes(30);

    /// <summary>How long a failed load is left before it is tried again by itself.</summary>
    internal static readonly TimeSpan RetryAfter = TimeSpan.FromMinutes(2);

    private readonly TarotApiClient api;
    private readonly TimeProvider time;
    private readonly Lock gate = new();

    private DateTimeOffset due = DateTimeOffset.MinValue;
    private bool asking;
    private bool loaded;

    public CatalogSession(TarotApiClient api, TimeProvider? time = null)
    {
        this.api = api;
        this.time = time ?? TimeProvider.System;
    }

    public Catalog Current { get; private set; } = Catalog.Empty;

    /// <summary>True while there is nothing to show yet and the site is being asked.</summary>
    public bool Loading => this.asking && !this.loaded;

    /// <summary>Why there is nothing to choose from; null once a list has loaded, however old it gets.</summary>
    public string? Error { get; private set; }

    /// <summary>Says when a deck or spread the player had picked has gone from the site.</summary>
    public string? Notice { get; private set; }

    public Deck? SelectedDeck { get; private set; }

    /// <summary>The picked spread; null for a free draw.</summary>
    public Spread? SelectedSpread { get; private set; }

    /// <summary>
    /// Fetches the list when there is none or it has aged; cheap enough to call on every
    /// frame. The first one starts on the given defaults. The task never fails.
    /// </summary>
    public Task EnsureFreshAsync(int? defaultDeckId, int? defaultSpreadId)
    {
        lock (this.gate)
        {
            if (this.asking || this.time.GetUtcNow() < this.due)
                return Task.CompletedTask;
            this.asking = true;
        }

        return Task.Run(() => this.LoadAsync(defaultDeckId, defaultSpreadId));
    }

    /// <summary>Have the next <see cref="EnsureFreshAsync"/> fetch the list, whatever its age.</summary>
    public void Expire()
    {
        lock (this.gate)
            this.due = DateTimeOffset.MinValue;
    }

    public void SelectDeck(Deck deck)
    {
        lock (this.gate)
        {
            this.SelectedDeck = deck;
            this.Notice = null;
        }
    }

    public void SelectSpread(Spread? spread)
    {
        lock (this.gate)
        {
            this.SelectedSpread = spread;
            this.Notice = null;
        }
    }

    private async Task LoadAsync(int? defaultDeckId, int? defaultSpreadId)
    {
        Catalog? fetched = null;
        string? error = null;
        try
        {
            var decks = this.api.GetDecksAsync(this.api.Token);
            var spreads = this.api.GetSpreadsAsync(this.api.Token);
            await Task.WhenAll(decks, spreads).ConfigureAwait(false);
            fetched = new Catalog(await decks.ConfigureAwait(false), await spreads.ConfigureAwait(false));
        }
        catch (Exception ex)
        {
            error = $"Couldn't load the decks and spreads. {ErrorMessage.From(ex)}";
        }

        lock (this.gate)
        {
            this.asking = false;
            this.due = this.time.GetUtcNow() + (fetched is null ? RetryAfter : MaxAge);
            if (fetched is null)
            {
                this.Error = this.loaded ? null : error;
                return;
            }

            this.Pick(fetched, defaultDeckId, defaultSpreadId);
            this.Current = fetched;
            this.Error = null;
            this.loaded = true;
        }
    }

    private void Pick(Catalog fetched, int? defaultDeckId, int? defaultSpreadId)
    {
        var deckId = this.loaded ? this.SelectedDeck?.DeckId : defaultDeckId;
        var spreadId = this.loaded ? this.SelectedSpread?.SpreadId : defaultSpreadId;
        var deck = fetched.DeckById(deckId);
        var spread = fetched.SpreadById(spreadId);

        var gone = string.Join(
            " ",
            deckId is not null && deck is null ? Gone("deck", this.SelectedDeck?.Name) : string.Empty,
            spreadId is not null && spread is null ? Gone("spread", this.SelectedSpread?.Name) : string.Empty).Trim();
        if (gone.Length > 0)
            this.Notice = gone;

        this.SelectedDeck = deck ?? fetched.StartingDeck(defaultDeckId);
        this.SelectedSpread = spread;
    }

    private static string Gone(string what, string? picked) => picked is null
        ? $"Your default {what} is no longer on TarotGen.io. Pick another on the Settings tab."
        : $"\"{picked}\" is no longer on TarotGen.io. Pick another {what}.";
}
