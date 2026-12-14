using System.Net;
using System.Text;
using TarotGen.Plugin.Core;

namespace TarotGen.Plugin.Tests;

/// <summary>A texture that remembers what it was made from and whether it was let go.</summary>
internal sealed class FakeTexture(string image) : IDisposable
{
    public string Image => image;

    public bool Disposed { get; private set; }

    public void Dispose()
    {
        Assert.False(this.Disposed, $"{image} was let go twice");
        this.Disposed = true;
    }
}

public sealed class CardImageLoaderTests : CardFolderTests
{
    private const string Thumb = "/assets/decks/1/thumbs/Card_0018.webp";
    private const string Full = "/assets/decks/1/Card_0018.webp";
    private const string Scan = "/assets/decks/1/Card_0018.png";

    private static readonly CardImageKey Small = new(1, 18, CardSize.Small);

    [Fact]
    public async Task ASmallCardLoadsTheSmallCopyAlone()
    {
        this.Assets.Has(Thumb, "small star").Has(Scan, "scanned star");

        var card = await this.Loader().LoadAsync(Small, Ct);

        Assert.Equal("small star", card.Texture.Image);
        Assert.Null(card.Refresh);
        Assert.Equal([Thumb], this.Assets.Requests);
    }

    [Fact]
    public async Task AnOpenedCardLoadsTheFullSizeCopy()
    {
        this.Assets.Has(Full, "full star").Has(Scan, "scanned star");

        Assert.Equal("full star", (await this.Loader().LoadAsync(Small with { Size = CardSize.Full }, Ct)).Texture.Image);
        Assert.Equal([Full], this.Assets.Requests);
    }

    [Fact]
    public async Task WithoutAWebPCodecTheScanIsLoaded()
    {
        this.Assets.Has(Thumb, "small star").Has(Scan, "scanned star");

        Assert.Equal("scanned star", (await this.Loader(readsWebP: false).LoadAsync(Small, Ct)).Texture.Image);
        Assert.Equal([Scan], this.Assets.Requests);
    }

    [Fact]
    public async Task ACardWithNoCopiesMadeYetLoadsItsScan()
    {
        this.Assets.Has(Scan, "scanned star");

        Assert.Equal("scanned star", (await this.Loader().LoadAsync(Small, Ct)).Texture.Image);
        Assert.Equal([Thumb, Scan], this.Assets.Requests);
    }

    [Fact]
    public async Task ACopyThatCannotBeReadGivesWayToTheScanAndIsNotKept()
    {
        this.Assets.Has(Thumb, "garbage").Has(Scan, "scanned star");

        Assert.Equal("scanned star", (await this.Loader().LoadAsync(Small, Ct)).Texture.Image);
        Assert.False(File.Exists(this.OnDisk("1_0018_small.webp")));
    }

    [Fact]
    public async Task ASiteThatIsDownIsNotAskedForTheLargerFileToo()
    {
        this.Assets.Refuses(Thumb, HttpStatusCode.ServiceUnavailable).Has(Scan, "scanned star");

        await Assert.ThrowsAsync<HttpRequestException>(() => this.Loader().LoadAsync(Small, Ct));

        Assert.Equal([Thumb], this.Assets.Requests);
    }

    [Fact]
    public async Task ACardTheSiteHasNoFileOfIsMissing() =>
        await Assert.ThrowsAsync<CardImageMissingException>(() => this.Loader().LoadAsync(Small, Ct));

    [Fact]
    public async Task ACardDamagedOnDiskIsDownloadedAgain()
    {
        this.Assets.Has(Thumb, "small star");
        await this.Loader().LoadAsync(Small, Ct);
        await File.WriteAllTextAsync(this.OnDisk("1_0018_small.webp"), "garbage", Ct);

        Assert.Equal("small star", (await this.Loader().LoadAsync(Small, Ct)).Texture.Image);

        Assert.Equal([Thumb, Thumb], this.Assets.Requests);
        Assert.Equal("small star", await File.ReadAllTextAsync(this.OnDisk("1_0018_small.webp"), Ct));
    }

    [Fact]
    public async Task ACardDamagedOnDiskWithTheSiteDownIsAFailureThatCanPass()
    {
        await File.WriteAllTextAsync(this.OnDisk("1_0018.png"), "garbage", Ct);
        this.Assets.Refuses(Scan, HttpStatusCode.ServiceUnavailable);

        await Assert.ThrowsAsync<HttpRequestException>(() => this.Loader(readsWebP: false).LoadAsync(Small, Ct));
    }

    [Fact]
    public async Task TheScanKeptBeforeGoesOnceASmallerFileIsThere()
    {
        await File.WriteAllTextAsync(this.OnDisk("1_0018.png"), "scanned star", Ct);
        this.Assets.Has(Thumb, "garbage");
        await this.Loader().LoadAsync(Small, Ct);
        Assert.True(File.Exists(this.OnDisk("1_0018.png")));

        this.Assets.Has(Thumb, "small star");
        await this.Loader().LoadAsync(Small, Ct);

        Assert.False(File.Exists(this.OnDisk("1_0018.png")));
        Assert.True(File.Exists(this.OnDisk("1_0018_small.webp")));
    }

    [Fact]
    public async Task AKeptCardShowsAtOnceAndIsCheckedOnlyWhenDue()
    {
        this.Assets.Has(Thumb, "small star");
        await this.Loader().LoadAsync(Small, Ct);
        Assert.Null((await this.Loader().LoadAsync(Small, Ct)).Refresh);

        this.Clock.Advance(CardImageStore.CheckEvery);
        var unchanged = await this.Loader().LoadAsync(Small, Ct);
        Assert.Equal("small star", unchanged.Texture.Image);
        Assert.Single(this.Assets.Requests);
        Assert.Null(await unchanged.Refresh!(Ct));

        this.Clock.Advance(CardImageStore.CheckEvery);
        this.Assets.Has(Thumb, "small star, rescanned");
        var replaced = await this.Loader().LoadAsync(Small, Ct);
        Assert.Equal("small star", replaced.Texture.Image);
        Assert.Equal("small star, rescanned", (await replaced.Refresh!(Ct))!.Image);
    }

    private CardImageLoader<FakeTexture> Loader(bool readsWebP = true)
        => new(
            this.Store,
            (bytes, _, _) => Encoding.UTF8.GetString(bytes) is var image && image != "garbage"
                ? Task.FromResult(new FakeTexture(image))
                : throw new InvalidOperationException("no codec reads this"),
            () => readsWebP);
}
