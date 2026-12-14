using System.Net;
using TarotGen.Plugin.Core;

namespace TarotGen.Plugin.Tests;

public sealed class ReadingSessionTests : IDisposable
{
    private const string SpreadReading = "GET /readings/4f9c2a7b1e";
    private const string FreeReading = "GET /readings/0c55e8a2d6";
    private const string LockedReading = "GET /readings/5e3a0d7c92";
    private const string Unlock = "POST /readings/5e3a0d7c92/unlock";

    private readonly FakeClock clock = new();
    private readonly FakeServer server = new FakeServer()
        .Answer(SpreadReading, "reading-spread.json")
        .Answer(FreeReading, "reading-free.json")
        .Answer(LockedReading, "reading-locked.json");

    private readonly TarotApiClient api;
    private readonly ReadingSession session;

    public ReadingSessionTests()
    {
        this.api = this.server.Client(new MemoryCredentials(), time: this.clock);
        this.session = new ReadingSession(this.api);
    }

    public void Dispose() => this.api.Dispose();

    [Fact]
    public async Task AShareLinkOpensItsReading()
    {
        var opening = this.session.OpenAsync("https://tarotgen.test/reading/4F9C2A7B1E?utm_source=chat");
        await opening;

        Assert.Equal("Past, Present, Future", this.session.Shown?.Reading.ReadingInfo?.Spread?.Name);
        Assert.Equal("4f9c2a7b1e", this.session.Code);
        Assert.False(this.session.Loading);
        Assert.Null(this.session.Error);
    }

    [Theory]
    [InlineData("reading-locked.json")]
    // An older server says only the name of a locked reading, not its id.
    [InlineData("reading-locked-unnamed.json")]
    public async Task ALockedReadingIsUnlockedByTheCodeItWasOpenedWith(string stub)
    {
        this.server.Answer(LockedReading, stub);
        this.server.Answer(Unlock, "reading-celtic-cross.json");

        await this.session.OpenAsync("5E3A0D7C92");
        Assert.True(this.session.Shown?.Reading.Locked);
        await this.session.UnlockAsync("lease");

        Assert.Equal(1, this.server.Count(Unlock));
        Assert.Equal("lease", this.server.Requests.Last().Json.GetProperty("password").GetString());
        Assert.False(this.session.Shown?.Reading.Locked);
        Assert.Equal("Before the move", this.session.Shown?.Reading.ReadingName);
    }

    [Fact]
    public async Task AWrongPasswordLeavesTheLockedReadingUpToTryAgain()
    {
        this.server.Answer(Unlock, "problem-wrong-password.json", HttpStatusCode.Forbidden);
        await this.session.OpenAsync("5e3a0d7c92");

        await this.session.UnlockAsync("rent");
        Assert.Equal("Incorrect password.", this.session.Error);
        Assert.True(this.session.Shown?.Reading.Locked);

        this.server.Answer(Unlock, "reading-celtic-cross.json");
        await this.session.UnlockAsync("lease");
        Assert.Null(this.session.Error);
        Assert.False(this.session.Shown?.Reading.Locked);
    }

    [Fact]
    public async Task ASlowAnswerDoesNotTakeThePlaceOfALaterReading()
    {
        var slow = this.server.Hold(SpreadReading);
        var first = this.session.OpenAsync("4f9c2a7b1e");
        await slow.Arrived;
        Assert.True(this.session.Loading);

        await this.session.OpenAsync("0c55e8a2d6");
        slow.Release();
        await first;

        Assert.Equal("0c55e8a2d6", this.session.Shown?.Id);
        Assert.Equal("0c55e8a2d6", this.session.Code);
        Assert.Null(this.session.Error);
        Assert.False(this.session.Loading);
    }

    [Fact]
    public async Task ASlowUnlockDoesNotTakeThePlaceOfALaterReading()
    {
        this.server.Answer(Unlock, "reading-celtic-cross.json");
        await this.session.OpenAsync("5e3a0d7c92");
        var slow = this.server.Hold(Unlock);
        var unlocking = this.session.UnlockAsync("lease");
        await slow.Arrived;

        await this.session.OpenAsync("0c55e8a2d6");
        slow.Release();
        await unlocking;

        Assert.Equal("0c55e8a2d6", this.session.Shown?.Id);
    }

    [Fact]
    public async Task AReadingThatWillNotOpenTakesTheLastOneOffAndCanGiveItBack()
    {
        await this.session.OpenAsync("4f9c2a7b1e");

        this.server.Answer("GET /readings/deadbeef01", "problem-not-found.json", HttpStatusCode.NotFound);
        await this.session.OpenAsync("deadbeef01");
        Assert.Equal("No reading has that code. It may have expired, or be private.", this.session.Error);
        Assert.Null(this.session.Shown);
        Assert.Equal("deadbeef01", this.session.Code);

        this.session.GoBack();
        Assert.Equal("4f9c2a7b1e", this.session.Shown?.Id);
        Assert.Equal("4f9c2a7b1e", this.session.Code);
        Assert.Null(this.session.Error);
        Assert.Null(this.session.Previous);
    }

    [Fact]
    public async Task TextThatIsNoCodeSaysSoWithoutAskingTheSite()
    {
        await this.session.OpenAsync("https://tarotgen.test/reading/");

        Assert.Equal("That doesn't look like a reading code or a share link.", this.session.Error);
        Assert.False(this.session.Loading);
        Assert.Empty(this.server.Requests);
    }

    [Fact]
    public async Task CancelingPutsTheLastReadingBack()
    {
        await this.session.OpenAsync("4f9c2a7b1e");
        var slow = this.server.Hold(FreeReading);
        var opening = this.session.OpenAsync("0c55e8a2d6");
        await slow.Arrived;

        this.session.Cancel();
        // Never released: the request itself is given up on.
        await Wait.For(opening);

        Assert.Equal("4f9c2a7b1e", this.session.Shown?.Id);
        Assert.False(this.session.Loading);
        Assert.Null(this.session.Error);
    }

    [Fact]
    public async Task ASiteThatNeverAnswersIsGivenUpOn()
    {
        var silent = this.server.Hold(SpreadReading);
        var opening = this.session.OpenAsync("4f9c2a7b1e");
        await silent.Arrived;

        this.clock.Advance(TarotApiClient.RequestTimeout);
        await Wait.For(opening);

        Assert.Equal("TarotGen.io took too long to answer. Try again.", this.session.Error);
        Assert.False(this.session.Loading);
    }

    [Theory]
    [InlineData("<html><body>Back soon</body></html>", "text/html")]
    [InlineData("<html><body>Back soon</body></html>", "application/json")]
    [InlineData("null", "application/json")]
    public async Task AnAnswerThatIsNoReadingSaysSo(string body, string type)
    {
        this.server.AnswerWith(SpreadReading, HttpStatusCode.OK, body, type);

        await this.session.OpenAsync("4f9c2a7b1e");

        Assert.Equal("TarotGen.io sent something this plugin couldn't read. Try again in a minute.", this.session.Error);
        Assert.Null(this.session.Shown);
    }
}
