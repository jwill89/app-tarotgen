using System.Net;
using TarotGen.Plugin.Core;

namespace TarotGen.Plugin.Tests;

public sealed class CardReportsTests : IDisposable
{
    private const string Report = "POST /card-reports";

    private readonly FakeServer server = new FakeServer().Answer(Report, "card-report.json", HttpStatusCode.Created);
    private readonly TarotApiClient api;
    private readonly CardReports reports;

    public CardReportsTests()
    {
        this.api = this.server.Client(new MemoryCredentials());
        this.reports = new CardReports(this.api);
    }

    public void Dispose() => this.api.Dispose();

    [Fact]
    public async Task AReportIsSentOnceAndItsCardSaysSo()
    {
        var slow = this.server.Hold(Report);
        var sending = this.reports.SendAsync(1, 18, "The Star", "cropping", string.Empty);
        await slow.Arrived;
        Assert.Equal((true, true, "Sending report…"), (this.reports.Busy, this.reports.IsSending(1, 18), this.reports.Status(1, 18)));
        await this.reports.SendAsync(1, 18, "The Star", "cropping", string.Empty);
        slow.Release();
        await sending;

        Assert.Equal(1, this.server.Count(Report));
        Assert.False(this.reports.Busy);
        Assert.True(this.reports.IsReported(1, 18));
        Assert.Equal("Thanks! Your report has been sent.", this.reports.Status(1, 18));
    }

    [Fact]
    public async Task AnAnswerSaysNothingAboutTheCardOpenedSince()
    {
        var slow = this.server.Hold(Report);
        var sending = this.reports.SendAsync(1, 18, "The Star", "cropping", string.Empty);
        await slow.Arrived;

        // The player is on another card by now, and reports that one too.
        this.server.Answer(Report, "problem-report-invalid.json", HttpStatusCode.UnprocessableContent);
        await this.reports.SendAsync(1, 39, "Three of Cups", "other", string.Empty);
        slow.Release();
        await sending;

        Assert.True(this.reports.IsReported(1, 18));
        Assert.False(this.reports.IsReported(1, 39));
        Assert.Equal("Please describe what's wrong with this card.", this.reports.Status(1, 39));
        Assert.Null(this.reports.Status(4, 18));
    }

    [Fact]
    public async Task AFailedReportCanBeClearedAndSentAgain()
    {
        this.server.Answer(Report, "problem-report-invalid.json", HttpStatusCode.UnprocessableContent);
        await this.reports.SendAsync(1, 18, "The Star", "other", string.Empty);

        this.reports.ClearFailure(1, 18);
        Assert.Null(this.reports.Status(1, 18));

        this.server.AnswerWith(Report, HttpStatusCode.OK, """{"status":"already_reported"}""");
        await this.reports.SendAsync(1, 18, "The Star", "other", "The sky is cut off");
        Assert.Equal("You've already reported this card recently. Thanks!", this.reports.Status(1, 18));
        this.reports.ClearFailure(1, 18);
        Assert.True(this.reports.IsReported(1, 18));
    }
}

public class SpreadCardsTests
{
    [Fact]
    public void CardsLieInTheOrderOfTheirPositions()
    {
        var info = FakeServer.Fixture<Reading>("reading-spread.json").ReadingInfo!;
        var shuffled = new SpreadSnapshot { Name = info.Spread!.Name, Positions = [.. info.Spread.Positions.AsEnumerable().Reverse()] };

        var cards = SpreadCards.Of(shuffled, info.Draw);

        Assert.Equal(
            [("Past", "The Star"), ("Present", "Three of Cups"), ("Future", "The Magician")],
            cards.Placed.Select(p => (p.Position.Title, p.Card!.CardName)));
        Assert.Empty(cards.Unplaced);
    }

    [Fact]
    public void CardsDrawnPastTheSpreadAreNotLeftOut()
    {
        var info = FakeServer.Fixture<Reading>("reading-unplaced.json").ReadingInfo!;

        var cards = SpreadCards.Of(info.Spread!, info.Draw);

        Assert.Equal(3, cards.Placed.Count);
        Assert.Equal(["The Hermit", "Five of Swords"], cards.Unplaced.Select(c => c.CardName));
    }

    [Fact]
    public void APositionTheDrawDidNotReachIsEmpty()
    {
        var info = FakeServer.Fixture<Reading>("reading-spread.json").ReadingInfo!;

        var cards = SpreadCards.Of(info.Spread!, info.Draw.Take(1).ToList());

        Assert.Equal([true, false, false], cards.Placed.Select(p => p.Card is not null));
        Assert.Empty(cards.Unplaced);
    }
}
