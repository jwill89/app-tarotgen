using System.Net;
using TarotGen.Plugin.Core;

namespace TarotGen.Plugin.Tests;

public sealed class MyReadingsTests : IDisposable
{
    private const string List = "GET /account/readings";
    private const string AnotherList = """[{"reading_id":"aa00bb11cc"}]""";

    private readonly MemoryCredentials credentials = new("tg_pat_first", linkedName: "Mira Ashgrove");
    private readonly FakeServer server = new FakeServer().Answer(List, "account-readings.json");
    private readonly TarotApiClient api;
    private readonly MyReadings readings;

    public MyReadingsTests()
    {
        this.api = this.server.Client(this.credentials);
        this.readings = new MyReadings(this.api);
    }

    public void Dispose() => this.api.Dispose();

    [Fact]
    public async Task TheListIsLoadedOnceUntilItIsStaleOrRefreshed()
    {
        await this.readings.EnsureLoadedAsync();
        await this.readings.EnsureLoadedAsync();
        Assert.Equal(4, this.readings.Items.Count);
        Assert.Equal(1, this.server.Count(List));

        this.readings.MarkStale();
        await this.readings.EnsureLoadedAsync();
        Assert.Equal(2, this.server.Count(List));

        await this.readings.RefreshAsync();
        Assert.Equal(3, this.server.Count(List));
    }

    [Fact]
    public async Task OneRefreshRunsAtATime()
    {
        var slow = this.server.Hold(List);
        var loading = this.readings.EnsureLoadedAsync();
        await slow.Arrived;
        Assert.True(this.readings.Loading);
        await this.readings.RefreshAsync();
        slow.Release();
        await loading;

        Assert.Equal(1, this.server.Count(List));
        Assert.Equal(4, this.readings.Items.Count);
    }

    [Fact]
    public async Task AReadingDrawnWhileTheListLoadsIsLoadedAfterIt()
    {
        var slow = this.server.Hold(List);
        var loading = this.readings.EnsureLoadedAsync();
        await slow.Arrived;
        this.readings.MarkStale();
        slow.Release();
        await loading;

        await this.readings.EnsureLoadedAsync();

        Assert.Equal(2, this.server.Count(List));
    }

    [Fact]
    public async Task ALinkTheSiteRefusesIsForgotten()
    {
        this.server.Answer(List, "problem-not-authenticated.json", HttpStatusCode.Unauthorized);

        await this.readings.EnsureLoadedAsync();

        Assert.False(this.api.IsLinked);
        Assert.Empty(this.readings.Items);
        Assert.Null(this.readings.Error);
        await this.readings.EnsureLoadedAsync();
        Assert.Equal(1, this.server.Count(List));
    }

    [Fact]
    public async Task ASiteThatFailsKeepsTheLinkAndWaitsToBeAskedAgain()
    {
        this.server.Answer(List, "problem-server-error.json", HttpStatusCode.InternalServerError);
        await this.readings.EnsureLoadedAsync();
        await this.readings.EnsureLoadedAsync();
        Assert.Equal("Something went wrong on our side. Please try again.", this.readings.Error);
        Assert.True(this.api.IsLinked);
        Assert.Equal(1, this.server.Count(List));

        this.server.Answer(List, "account-readings.json");
        await this.readings.RefreshAsync();
        Assert.Null(this.readings.Error);
        Assert.Equal(4, this.readings.Items.Count);
    }

    [Fact]
    public async Task AnotherAccountStartsWithNothingOfTheLast()
    {
        await this.readings.EnsureLoadedAsync();

        this.credentials.Clear();
        Assert.Empty(this.readings.Items);
        await this.readings.EnsureLoadedAsync();
        Assert.Equal(1, this.server.Count(List));

        this.credentials.Save("tg_pat_second", "Sable Wren");
        Assert.Empty(this.readings.Items);
        this.server.AnswerWith(List, HttpStatusCode.OK, AnotherList);
        await this.readings.EnsureLoadedAsync();
        Assert.Equal("aa00bb11cc", Assert.Single(this.readings.Items).ReadingId);
        Assert.Equal("Bearer tg_pat_second", this.server.Requests.Last().Authorization);
    }

    [Fact]
    public async Task AnErrorGoesWithTheAccountItWasAbout()
    {
        this.server.Answer(List, "problem-server-error.json", HttpStatusCode.InternalServerError);
        await this.readings.EnsureLoadedAsync();
        Assert.NotNull(this.readings.Error);

        this.credentials.Save("tg_pat_second", "Sable Wren");

        Assert.Null(this.readings.Error);
    }

    [Fact]
    public async Task ALateAnswerForTheLastAccountIsDropped()
    {
        var late = this.server.Hold(List);
        var first = this.readings.EnsureLoadedAsync();
        await late.Arrived;

        this.credentials.Save("tg_pat_second", "Sable Wren");
        Assert.False(this.readings.Loading);
        this.server.AnswerWith(List, HttpStatusCode.OK, AnotherList);
        await this.readings.EnsureLoadedAsync();
        late.Release();
        await first;

        Assert.Equal("aa00bb11cc", Assert.Single(this.readings.Items).ReadingId);
    }
}
