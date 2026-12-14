using System.Net;
using TarotGen.Plugin.Core;

namespace TarotGen.Plugin.Tests;

public sealed class CatalogSessionTests : IDisposable
{
    private readonly FakeClock clock = new();
    private readonly FakeServer server = new FakeServer()
        .Answer("GET /decks", "decks.json")
        .Answer("GET /spreads", "spreads.json");

    private readonly TarotApiClient api;
    private readonly CatalogSession catalog;

    public CatalogSessionTests()
    {
        this.api = this.server.Client(new MemoryCredentials(), time: this.clock);
        this.catalog = new CatalogSession(this.api, this.clock);
    }

    public void Dispose() => this.api.Dispose();

    [Fact]
    public async Task TheListIsFetchedOnceAndStartsOnTheDefaults()
    {
        var slow = this.server.Hold("GET /decks");
        var loading = this.catalog.EnsureFreshAsync(4, 6);
        await this.catalog.EnsureFreshAsync(4, 6);
        await slow.Arrived;
        Assert.True(this.catalog.Loading);
        slow.Release();
        await loading;
        await this.catalog.EnsureFreshAsync(4, 6);

        Assert.False(this.catalog.Loading);
        Assert.Equal(3, this.catalog.Current.Decks.Count());
        Assert.Equal(("Gilded Hour Tarot", "Two Paths"), (this.catalog.SelectedDeck?.Name, this.catalog.SelectedSpread?.Name));
        Assert.Null(this.catalog.Notice);
        Assert.Equal(1, this.server.Count("GET /decks"));
        Assert.Equal(1, this.server.Count("GET /spreads"));
    }

    [Fact]
    public async Task AnAgedListIsFetchedAgainBehindTheOneOnShow()
    {
        await this.catalog.EnsureFreshAsync(null, null);
        this.catalog.SelectDeck(this.catalog.Current.DeckById(1)!);
        this.catalog.SelectSpread(this.catalog.Current.SpreadById(3));

        this.clock.Advance(CatalogSession.MaxAge - TimeSpan.FromSeconds(1));
        await this.catalog.EnsureFreshAsync(null, null);
        Assert.Equal(1, this.server.Count("GET /spreads"));

        this.clock.Advance(TimeSpan.FromSeconds(1));
        this.server.AnswerWith("GET /spreads", HttpStatusCode.OK, """
            [{"spread_id":3,"name":"Then, Now, Next","description":"","card_count":3,"positions":[]}]
            """);
        var slow = this.server.Hold("GET /spreads");
        var fetching = this.catalog.EnsureFreshAsync(null, null);
        await slow.Arrived;
        Assert.False(this.catalog.Loading);
        Assert.Equal(4, this.catalog.Current.Spreads.Count);
        slow.Release();
        await fetching;

        Assert.Single(this.catalog.Current.Spreads);
        Assert.Equal("Then, Now, Next", this.catalog.SelectedSpread?.Name);
        Assert.Equal(1, this.catalog.SelectedDeck?.DeckId);
        Assert.Null(this.catalog.Notice);
    }

    [Fact]
    public async Task PicksThatHaveGoneAreNamedAndLetGo()
    {
        await this.catalog.EnsureFreshAsync(1, 6);
        this.server.AnswerWith("GET /decks", HttpStatusCode.OK, """[{"deck_id":7,"name":"Fern and Feather Lenormand"}]""")
            .AnswerWith("GET /spreads", HttpStatusCode.OK, "[]");
        this.catalog.Expire();
        await this.catalog.EnsureFreshAsync(1, 6);

        Assert.Equal(
            "\"Moonlit Path Tarot\" is no longer on TarotGen.io. Pick another deck. "
            + "\"Two Paths\" is no longer on TarotGen.io. Pick another spread.",
            this.catalog.Notice);
        Assert.Equal(7, this.catalog.SelectedDeck?.DeckId);
        Assert.Null(this.catalog.SelectedSpread);

        this.catalog.SelectSpread(null);
        Assert.Null(this.catalog.Notice);
    }

    [Fact]
    public async Task ADefaultThatHasGoneIsSaid()
    {
        await this.catalog.EnsureFreshAsync(1, 404);

        Assert.Equal("Your default spread is no longer on TarotGen.io. Pick another on the Settings tab.", this.catalog.Notice);
        Assert.Equal(1, this.catalog.SelectedDeck?.DeckId);

        this.catalog.SelectDeck(this.catalog.Current.DeckById(7)!);
        Assert.Null(this.catalog.Notice);
    }

    [Fact]
    public async Task AListThatWillNotLoadIsTriedAgainByItselfOrWhenAsked()
    {
        this.server.Answer("GET /spreads", "problem-server-error.json", HttpStatusCode.InternalServerError);
        await this.catalog.EnsureFreshAsync(null, null);
        Assert.Equal(
            "Couldn't load the decks and spreads. Something went wrong on our side. Please try again.", this.catalog.Error);

        await this.catalog.EnsureFreshAsync(null, null);
        Assert.Equal(1, this.server.Count("GET /spreads"));
        this.clock.Advance(CatalogSession.RetryAfter);
        await this.catalog.EnsureFreshAsync(null, null);
        Assert.Equal(2, this.server.Count("GET /spreads"));

        this.server.Answer("GET /spreads", "spreads.json");
        this.catalog.Expire();
        await this.catalog.EnsureFreshAsync(null, null);
        Assert.Null(this.catalog.Error);
        Assert.Equal(4, this.catalog.Current.Spreads.Count);
    }

    [Fact]
    public async Task AnAgedListStaysWhenTheSiteCannotSendANewOne()
    {
        await this.catalog.EnsureFreshAsync(null, 3);
        this.server.Answer("GET /decks", "problem-server-error.json", HttpStatusCode.InternalServerError);
        this.clock.Advance(CatalogSession.MaxAge);
        await this.catalog.EnsureFreshAsync(null, 3);

        Assert.Equal(2, this.server.Count("GET /decks"));
        Assert.Null(this.catalog.Error);
        Assert.Equal(3, this.catalog.Current.Decks.Count());
        Assert.Equal(3, this.catalog.SelectedSpread?.SpreadId);
    }
}
