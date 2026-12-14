using System.Net;
using System.Text.Json;
using TarotGen.Plugin.Core;

namespace TarotGen.Plugin.Tests;

public sealed class DrawSessionTests : IDisposable
{
    private const string Generate = "POST /readings/generate";
    private const string Finalize = "POST /readings/5b0e7d2c94/finalize";
    private const string AccountReadings = "GET /account/readings";

    private readonly MemoryCredentials credentials = new(drawKey: "tg_dk_test");
    private readonly Options options = new();
    private readonly FakeServer server = new FakeServer()
        .Answer("GET /decks", "decks.json")
        .Answer("GET /spreads", "spreads.json")
        .Answer(AccountReadings, "account-readings.json")
        .Answer("GET /readings/0c55e8a2d6", "reading-free.json")
        .Answer(Generate, "reading-spread.json", HttpStatusCode.Created);

    private readonly TarotApiClient api;
    private readonly ReadingSession reading;
    private readonly CatalogSession catalog;
    private readonly MyReadings myReadings;
    private readonly DrawSession draw;

    private int saves;

    public DrawSessionTests()
    {
        this.api = this.server.Client(this.credentials);
        this.reading = new ReadingSession(this.api);
        this.catalog = new CatalogSession(this.api);
        this.myReadings = new MyReadings(this.api);
        this.draw = new DrawSession(this.api, this.reading, this.catalog, this.myReadings, this.options, () => this.saves++);
    }

    public void Dispose() => this.api.Dispose();

    [Fact]
    public async Task ADrawnReadingIsShownBeforeTheSiteHasLockedIt()
    {
        await this.LinkedAsync();
        var locking = this.server.Hold(Finalize);
        ShownReading? raisedWith = null;
        this.draw.Shown += () => raisedWith = this.reading.Shown;

        var drawing = this.draw.StartAsync();
        await locking.Arrived;

        Assert.Equal("5b0e7d2c94", this.reading.Shown?.Id);
        Assert.Same(this.reading.Shown, raisedWith);
        Assert.True(this.reading.Shown?.Locking);
        Assert.False(this.draw.Drawing);

        locking.Release();
        await drawing;
        Assert.True(this.reading.Shown?.Reading.IsFinal);
        Assert.False(this.reading.Shown?.Locking);
        Assert.Null(this.reading.Shown?.LockError);
    }

    [Fact]
    public async Task ALockThatFailsOnlyWarnsAndCanBeTriedAgain()
    {
        await this.LinkedAsync();
        this.server.Answer(Finalize, "problem-not-finalized.json", HttpStatusCode.Conflict);

        await this.draw.StartAsync();

        var shown = this.reading.Shown!;
        Assert.Equal("This reading was changed somewhere else in the meantime. Reload it and try again.", shown.LockError);
        Assert.Equal("Past, Present, Future", shown.Reading.ReadingInfo?.Spread?.Name);
        Assert.Null(this.draw.Error);
        Assert.Null(this.reading.Error);

        this.server.Answer(Finalize, "reading-celtic-cross.json");
        await this.reading.LockAsync(shown);
        Assert.Null(shown.LockError);
        Assert.True(shown.Reading.IsFinal);
    }

    [Fact]
    public async Task AGuestsReadingIsNotLocked()
    {
        await this.LoadCatalogAsync();

        await this.draw.StartAsync();

        Assert.Equal("4f9c2a7b1e", this.reading.Shown?.Id);
        Assert.DoesNotContain(this.server.Requests, r => r.Path.EndsWith("/finalize", StringComparison.Ordinal));
    }

    [Fact]
    public async Task ASpreadTheSiteNoLongerHasIsSaidAndTheListFetchedAgain()
    {
        await this.LoadCatalogAsync(spreadId: 6);
        this.server.Answer(Generate, "reading-free.json", HttpStatusCode.Created);

        await this.draw.StartAsync();

        Assert.Equal(6, this.Asked().GetProperty("spread_id").GetInt32());
        Assert.Equal(
            "\"Two Paths\" is no longer on TarotGen.io, so these cards were drawn without a spread.", this.reading.Shown?.Notice);
        await this.catalog.EnsureFreshAsync(null, null);
        Assert.Equal(2, this.server.Count("GET /spreads"));
    }

    [Fact]
    public async Task AFreeDrawHasNothingToSayAboutASpread()
    {
        await this.LoadCatalogAsync();
        this.server.Answer(Generate, "reading-free.json", HttpStatusCode.Created);

        await this.draw.StartAsync();

        Assert.False(this.Asked().TryGetProperty("spread_id", out _));
        Assert.Null(this.reading.Shown?.Notice);
    }

    [Fact]
    public async Task ADrawThatComesBackAfterAnotherReadingWasOpenedWaits()
    {
        await this.LoadCatalogAsync();
        var slow = this.server.Hold(Generate);
        var raised = 0;
        this.draw.Shown += () => raised++;

        var drawing = this.draw.StartAsync();
        await slow.Arrived;
        Assert.True(this.draw.Drawing);
        await this.reading.OpenAsync("0c55e8a2d6");
        slow.Release();
        await drawing;

        Assert.Equal("0c55e8a2d6", this.reading.Shown?.Id);
        Assert.Equal("4f9c2a7b1e", this.draw.Waiting?.Id);
        Assert.Equal(0, raised);

        this.draw.ShowWaiting();
        Assert.Equal("4f9c2a7b1e", this.reading.Shown?.Id);
        Assert.Null(this.draw.Waiting);
        Assert.Equal(1, raised);
    }

    [Fact]
    public async Task ADrawTakesThePlaceOfAReadingAskedForBeforeIt()
    {
        await this.LoadCatalogAsync();
        var slow = this.server.Hold("GET /readings/0c55e8a2d6");
        var opening = this.reading.OpenAsync("0c55e8a2d6");
        await slow.Arrived;

        await this.draw.StartAsync();
        slow.Release();
        await opening;

        Assert.Equal("4f9c2a7b1e", this.reading.Shown?.Id);
        Assert.False(this.reading.Loading);
        Assert.Null(this.reading.Error);
    }

    [Fact]
    public async Task TheTitleAndPasswordAreForOneReading()
    {
        await this.LinkedAsync();
        (this.draw.Title, this.draw.Password, this.draw.HideUser) = ("  Before the move ", "lease", true);

        await this.draw.StartAsync();

        var asked = this.Asked();
        Assert.Equal("Before the move", asked.GetProperty("reading_name").GetString());
        Assert.Equal("lease", asked.GetProperty("password").GetString());
        Assert.True(asked.GetProperty("hide_user").GetBoolean());
        Assert.Equal((string.Empty, string.Empty), (this.draw.Title, this.draw.Password));
        Assert.True(this.draw.HideUser);
    }

    [Fact]
    public async Task WhatIsTypedWhileAReadingIsDrawnIsKeptForTheNext()
    {
        await this.LinkedAsync();
        (this.draw.Title, this.draw.Password) = ("Before the move", "lease");
        var slow = this.server.Hold(Generate);

        var drawing = this.draw.StartAsync();
        await slow.Arrived;
        (this.draw.Title, this.draw.Password) = ("After the move", "keys");
        slow.Release();
        await drawing;

        Assert.Equal(("After the move", "keys"), (this.draw.Title, this.draw.Password));
    }

    [Fact]
    public async Task AFailedDrawKeepsTheTitleAndPasswordToTryAgain()
    {
        await this.LinkedAsync();
        this.server.Answer(Generate, "problem-deck-gone.json", HttpStatusCode.UnprocessableContent);
        (this.draw.Title, this.draw.Password) = ("Before the move", "lease");

        await this.draw.StartAsync();

        Assert.Equal("That deck is no longer on TarotGen.io. Pick another one.", this.draw.Error);
        Assert.Equal(("Before the move", "lease"), (this.draw.Title, this.draw.Password));
        Assert.False(this.draw.Drawing);
        Assert.Null(this.reading.Shown);
        this.draw.ClearError();
        Assert.Null(this.draw.Error);
    }

    [Fact]
    public async Task WithoutAnAccountNoOwnerOptionsAreSent()
    {
        await this.LoadCatalogAsync();
        (this.draw.Title, this.draw.Password, this.draw.HideUser) = ("Before the move", "lease", true);

        await this.draw.StartAsync();

        var asked = this.Asked();
        Assert.False(asked.TryGetProperty("reading_name", out _));
        Assert.False(asked.TryGetProperty("password", out _));
        Assert.False(asked.GetProperty("hide_user").GetBoolean());
    }

    [Theory]
    [InlineData(900, 36)]
    [InlineData(0, 1)]
    [InlineData(5, 5)]
    public async Task AFreeDrawTakesNoMoreThanTheDeckHasWhateverIsTyped(int typed, int drawn)
    {
        await this.LoadCatalogAsync(deckId: 7);

        this.draw.FreeDrawCount = typed;
        Assert.Equal(drawn, this.draw.FreeDrawCount);
        await this.draw.StartAsync();

        Assert.Equal(drawn, this.Asked().GetProperty("number_of_cards").GetInt32());
    }

    [Fact]
    public async Task TheCountComesBackWithADeckThatHasTheCards()
    {
        await this.LoadCatalogAsync(deckId: 1);
        this.draw.FreeDrawCount = 78;

        this.draw.SelectDeck(this.catalog.Current.DeckById(7)!);
        Assert.Equal(36, this.draw.FreeDrawCount);
        this.draw.SelectDeck(this.catalog.Current.DeckById(1)!);
        Assert.Equal(78, this.draw.FreeDrawCount);
    }

    [Fact]
    public async Task TheOptionsAreSavedAsTheyAreChanged()
    {
        await this.LoadCatalogAsync(deckId: 4);

        this.draw.UseReversals = false;
        Assert.Equal(1, this.saves);
        this.draw.UseAdditionalCards = true;
        Assert.Equal(2, this.saves);
        Assert.Equal((false, true), (this.options.UseReversals, this.options.UseAdditionalCards));

        await this.draw.StartAsync();
        Assert.False(this.Asked().GetProperty("use_reversals").GetBoolean());
        Assert.True(this.Asked().GetProperty("use_additional_cards").GetBoolean());

        // Another deck's extra cards are another matter.
        this.draw.SelectDeck(this.catalog.Current.DeckById(1)!);
        Assert.False(this.options.UseAdditionalCards);
        Assert.Equal(3, this.saves);
    }

    [Fact]
    public async Task MyReadingsIsLoadedAgainAfterADraw()
    {
        await this.LinkedAsync();
        await this.myReadings.EnsureLoadedAsync();
        await this.myReadings.EnsureLoadedAsync();
        Assert.Equal(1, this.server.Count(AccountReadings));

        await this.draw.StartAsync();
        await this.myReadings.EnsureLoadedAsync();

        Assert.Equal(2, this.server.Count(AccountReadings));
    }

    [Fact]
    public async Task OneReadingIsDrawnAtATimeAndNoneWithoutADeck()
    {
        await this.draw.StartAsync();
        Assert.Empty(this.server.Requests);

        await this.LoadCatalogAsync();
        var slow = this.server.Hold(Generate);
        var drawing = this.draw.StartAsync();
        await slow.Arrived;
        await this.draw.StartAsync();
        slow.Release();
        await drawing;

        Assert.Equal(1, this.server.Count(Generate));
    }

    private Task LoadCatalogAsync(int? deckId = 1, int? spreadId = null) => this.catalog.EnsureFreshAsync(deckId, spreadId);

    /// <summary>As a linked account, whose draws come back as its own, and locked once asked to be.</summary>
    private Task LinkedAsync()
    {
        this.credentials.Save("tg_pat_test", "Mira Ashgrove");
        this.server
            .Answer(Generate, "reading-unfinished.json", HttpStatusCode.Created)
            .Answer(Finalize, "reading-celtic-cross.json");
        return this.LoadCatalogAsync(spreadId: 3);
    }

    /// <summary>What the last draw asked the site for.</summary>
    private JsonElement Asked() => this.server.Requests.Last(r => r.Path == "/readings/generate").Json;

    private sealed class Options : IDrawOptions
    {
        public bool UseReversals { get; set; } = true;

        public bool UseAdditionalCards { get; set; }
    }
}
