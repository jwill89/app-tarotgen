using System.Net;
using System.Text;
using TarotGen.Plugin.Core;

namespace TarotGen.Plugin.Tests;

public class CardImageFileTests
{
    [Fact]
    public void ASmallCardIsTheSitesSmallCopyElseTheScan() =>
        Assert.Equal(
            ["/assets/decks/4/thumbs/Card_0039.webp", "/assets/decks/4/Card_0039.png"],
            CardImageFile.For(new CardImageKey(4, 39, CardSize.Small), readsWebP: true).Select(f => f.Address));

    [Fact]
    public void AnOpenedCardIsTheFullSizeCopyElseTheScan() =>
        Assert.Equal(
            ["/assets/decks/4/Card_0039.webp", "/assets/decks/4/Card_0039.png"],
            CardImageFile.For(new CardImageKey(4, 39, CardSize.Full), readsWebP: true).Select(f => f.Address));

    [Theory]
    [InlineData(CardSize.Small)]
    [InlineData(CardSize.Full)]
    public void WithoutAWebPCodecItIsTheScan(CardSize size) =>
        Assert.Equal(
            ["/assets/decks/4/Card_0039.png"],
            CardImageFile.For(new CardImageKey(4, 39, size), readsWebP: false).Select(f => f.Address));

    [Fact]
    public void EveryFileOfACardHasItsOwnNameOnDisk()
    {
        var files = CardImageFile.For(new CardImageKey(4, 39, CardSize.Small), readsWebP: true)
            .Concat(CardImageFile.For(new CardImageKey(4, 39, CardSize.Full), readsWebP: true))
            .DistinctBy(f => f.Address)
            .ToList();

        Assert.Equal(3, files.Count);
        Assert.Equal(3, files.DistinctBy(f => f.Name).Count());
    }

    [Theory]
    [InlineData(1500, 2580, 400, 688)]
    [InlineData(400, 688, 400, 688)]
    [InlineData(300, 516, 300, 516)]
    [InlineData(90000, 1, 400, 1)]
    public void AScanIsCutDownToTheSmallCopysWidth(int width, int height, int small, int tall) =>
        Assert.Equal((small, tall), CardImageFile.FitSmall(width, height));
}

/// <summary>A throwaway card folder, and the store that fills it from a pretend site.</summary>
public abstract class CardFolderTests : IDisposable
{
    private readonly DirectoryInfo folder = Directory.CreateTempSubdirectory("tarotgen-cards-");

    protected static CancellationToken Ct => TestContext.Current.CancellationToken;

    private protected FakeAssets Assets { get; } = new();

    private protected FakeClock Clock { get; } = new();

    private protected List<string> Warnings { get; } = [];

    private protected CardImageStore Store => new(new HttpClient(this.Assets), FakeServer.Site, this.folder.FullName, this.Warnings.Add, this.Clock);

    public void Dispose()
    {
        this.folder.Delete(recursive: true);
        GC.SuppressFinalize(this);
    }

    private protected string OnDisk(string name) => Path.Combine(this.folder.FullName, name);
}

public sealed class CardImageStoreTests : CardFolderTests
{
    private static readonly CardImageFile Star = new("/assets/decks/1/thumbs/Card_0018.webp", "1_0018_small.webp");

    [Fact]
    public async Task ADownloadedCardIsReadFromTheDiskAfterwards()
    {
        this.Assets.Has(Star.Address, "the star");

        var first = await this.Store.ReadAsync(Star, Ct);
        var again = await this.Store.ReadAsync(Star, Ct);

        Assert.Equal(("the star", false, false), Read(first));
        Assert.Equal(("the star", true, false), Read(again));
        Assert.Single(this.Assets.Requests);
    }

    [Fact]
    public async Task AKeptCardIsDueACheckADayAfterItsLast()
    {
        this.Assets.Has(Star.Address, "the star");
        await this.Store.ReadAsync(Star, Ct);

        this.Clock.Advance(CardImageStore.CheckEvery - TimeSpan.FromSeconds(1));
        Assert.False((await this.Store.ReadAsync(Star, Ct)).CheckDue);
        this.Clock.Advance(TimeSpan.FromSeconds(1));
        Assert.True((await this.Store.ReadAsync(Star, Ct)).CheckDue);

        Assert.Null(await this.Store.RefreshAsync(Star, Ct));

        Assert.False((await this.Store.ReadAsync(Star, Ct)).CheckDue);
        Assert.Equal(2, this.Assets.Requests.Count);
    }

    [Fact]
    public async Task AReplacedScanArrivesWithTheNextCheck()
    {
        this.Assets.Has(Star.Address, "the star");
        await this.Store.ReadAsync(Star, Ct);

        // Uploaded with an older date than the one it replaces: its ETag still tells them apart.
        this.Assets.Has(Star.Address, "the star, rescanned", uploaded: new DateTimeOffset(2026, 9, 1, 8, 0, 0, TimeSpan.Zero));
        var changed = await this.Store.RefreshAsync(Star, Ct);

        Assert.Equal("the star, rescanned", Encoding.UTF8.GetString(changed!));
        Assert.Equal(("the star, rescanned", true, false), Read(await this.Store.ReadAsync(Star, Ct)));
        Assert.Null(await this.Store.RefreshAsync(Star, Ct));
    }

    [Theory]
    [InlineData("2026-10-01T08:00:00Z", null)]
    [InlineData("2026-11-20T08:00:00Z", "the star, rescanned")]
    public async Task ACardKeptWithNothingSaidAboutItIsCheckedByItsAge(string uploaded, string? fetched)
    {
        // As the plugin's earlier versions left them.
        await File.WriteAllTextAsync(this.OnDisk(Star.Name), "the star", Ct);
        File.SetLastWriteTimeUtc(this.OnDisk(Star.Name), new DateTime(2026, 11, 1, 12, 0, 0, DateTimeKind.Utc));
        this.Assets.Has(Star.Address, "the star, rescanned", DateTimeOffset.Parse(uploaded, System.Globalization.CultureInfo.InvariantCulture));

        Assert.Equal(("the star", true, true), Read(await this.Store.ReadAsync(Star, Ct)));
        var changed = await this.Store.RefreshAsync(Star, Ct);

        Assert.Equal(fetched, changed is null ? null : Encoding.UTF8.GetString(changed));
        Assert.Equal((fetched ?? "the star", true, false), Read(await this.Store.ReadAsync(Star, Ct)));
    }

    [Theory]
    [InlineData(HttpStatusCode.NotFound)]
    [InlineData(HttpStatusCode.Gone)]
    public async Task ACardTheSiteDoesNotHaveIsMissing(HttpStatusCode status)
    {
        this.Assets.Refuses(Star.Address, status);

        await Assert.ThrowsAsync<CardImageMissingException>(() => this.Store.ReadAsync(Star, Ct));

        Assert.False(File.Exists(this.OnDisk(Star.Name)));
    }

    [Theory]
    [InlineData(HttpStatusCode.Forbidden)]
    [InlineData(HttpStatusCode.TooManyRequests)]
    [InlineData(HttpStatusCode.ServiceUnavailable)]
    public async Task ACardTheSiteCannotSendNowIsNotMissing(HttpStatusCode status)
    {
        this.Assets.Refuses(Star.Address, status);

        await Assert.ThrowsAsync<HttpRequestException>(() => this.Store.ReadAsync(Star, Ct));

        Assert.False(File.Exists(this.OnDisk(Star.Name)));
    }

    [Fact]
    public async Task ASlowDownloadThatKeepsComingIsLetFinish()
    {
        using var body = new SlowBody();
        this.Assets.Sends(Star.Address, body);

        var reading = this.Store.ReadAsync(Star, Ct);
        foreach (var piece in new[] { "the ", "star", ", in ", "the rain" })
        {
            await body.Wanted();
            this.Clock.Advance(CardImageStore.StallTimeout - TimeSpan.FromSeconds(1));
            body.Send(piece);
        }

        await body.Wanted();
        body.Send(string.Empty);

        Assert.Equal(("the star, in the rain", false, false), Read(await reading));
    }

    [Theory]
    [InlineData(0)]
    [InlineData(2)]
    public async Task ADownloadThatStopsComingIsGivenUpOn(int pieces)
    {
        using var body = new SlowBody();
        this.Assets.Sends(Star.Address, body);

        var reading = this.Store.ReadAsync(Star, Ct);
        for (var i = 0; i < pieces; i++)
        {
            await body.Wanted();
            body.Send("star");
        }

        await body.Wanted();
        this.Clock.Advance(CardImageStore.StallTimeout);

        var failure = await Assert.ThrowsAsync<TimeoutException>(() => Wait.For(reading));
        Assert.Equal("nothing arrived for 20 seconds", failure.Message);
        Assert.False(File.Exists(this.OnDisk(Star.Name)));
    }

    [Fact]
    public async Task ADownloadCutShortLeavesNothingToReadLater()
    {
        using var body = new SlowBody();
        this.Assets.Sends(Star.Address, body);

        var reading = this.Store.ReadAsync(Star, Ct);
        body.Send("the ");
        body.Send(null);

        await Assert.ThrowsAnyAsync<IOException>(() => reading);
        Assert.False(File.Exists(this.OnDisk(Star.Name)));
    }

    [Fact]
    public async Task ACardTakesItsNameOnDiskOnlyOnceItIsWritten()
    {
        // A folder in the way of the name it is written under first, so the write can't happen.
        Directory.CreateDirectory(this.OnDisk(Star.Name + ".tmp"));
        this.Assets.Has(Star.Address, "the star");

        var image = await this.Store.ReadAsync(Star, Ct);

        // The card still shows; it is only not kept.
        Assert.Equal("the star", Encoding.UTF8.GetString(image.Bytes));
        Assert.False(File.Exists(this.OnDisk(Star.Name)));
        Assert.StartsWith("Couldn't keep 1_0018_small.webp on disk:", Assert.Single(this.Warnings), StringComparison.Ordinal);
    }

    [Fact]
    public async Task AnEmptyFileOnDiskIsNoCard()
    {
        await File.WriteAllBytesAsync(this.OnDisk(Star.Name), [], Ct);
        this.Assets.Has(Star.Address, "the star");

        Assert.Equal(("the star", false, false), Read(await this.Store.ReadAsync(Star, Ct)));
    }

    private static (string Image, bool FromDisk, bool CheckDue) Read(StoredImage image)
        => (Encoding.UTF8.GetString(image.Bytes), image.FromDisk, image.CheckDue);
}
