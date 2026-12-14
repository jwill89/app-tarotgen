using System.Collections.Concurrent;
using TarotGen.Plugin.Core;

namespace TarotGen.Plugin.Tests;

public sealed class CardImageCacheTests : IDisposable
{
    private static readonly int[] Five = [1, 2, 3, 4, 5];

    private readonly FakeClock clock = new();
    private readonly ConcurrentQueue<string> warnings = new();
    private readonly ConcurrentQueue<Load> loads = new();
    private readonly CardImageCache<FakeTexture> cache;

    public CardImageCacheTests()
    {
        // Every texture counts as one byte, so the budget is three textures.
        this.cache = new CardImageCache<FakeTexture>(
            (key, _) =>
            {
                var load = new Load(key);
                this.loads.Enqueue(load);
                return load.Answer.Task;
            },
            _ => 1,
            budget: 3,
            this.warnings.Enqueue,
            this.clock);
    }

    public void Dispose() => this.cache.Dispose();

    [Fact]
    public async Task ACardIsLoadedOnceAndThenShown()
    {
        Assert.Equal(new CardImage<FakeTexture>(null, Failed: false), this.cache.Get(Small(1)));
        this.cache.Get(Small(1));
        var texture = (await this.Started(1))[0].Succeed();

        await Wait.Until(() => this.cache.Get(Small(1)).Texture == texture, "the card showed");

        Assert.Single(this.loads);
    }

    [Fact]
    public async Task NoMoreThanAFewLoadAtOnceAndAPlaceIsKeptForTheOpenedCard()
    {
        this.Draw(10);
        await this.Started(3);
        this.cache.Get(Full(1));
        this.cache.Get(Full(2));
        var running = await this.Started(CardImageCache<FakeTexture>.MaxLoads);

        Assert.Equal([Small(1), Small(2), Small(3), Full(1)], running.Select(l => l.Key).OrderBy(k => k.Size).ThenBy(k => k.CardId));

        running.Single(l => l.Key == Small(2)).Succeed();
        await Wait.Until(
            () =>
            {
                this.Draw(10);
                return this.loads.Count == 5;
            },
            "the next card started");
        // The place can come free partway through a draw, so it goes to whichever waiting card is asked for next.
        Assert.Contains(this.loads.Last().Key, Enumerable.Range(4, 7).Select(Small));
    }

    [Fact]
    public async Task ACardNoLongerAskedForIsNotLoaded()
    {
        this.Draw(10);
        var running = await this.Started(3);

        // The player has opened another reading, whose one card is the eleventh.
        foreach (var load in running)
            load.Succeed();
        await Wait.Until(
            () =>
            {
                this.cache.Get(Small(11));
                return this.loads.Count == 4;
            },
            "the other reading's card started");

        Assert.Equal(Small(11), this.loads.Last().Key);
    }

    [Fact]
    public async Task AFailedCardIsTriedAgainAfterAGrowingWait()
    {
        TimeSpan[] waits =
        [
            TimeSpan.FromSeconds(5), TimeSpan.FromSeconds(10), TimeSpan.FromSeconds(20), TimeSpan.FromSeconds(40),
            TimeSpan.FromSeconds(80), TimeSpan.FromSeconds(160), TimeSpan.FromMinutes(5), TimeSpan.FromMinutes(5),
        ];
        this.cache.Get(Small(1));
        for (var i = 0; i < waits.Length; i++)
        {
            (await this.Started(i + 1))[i].Fail(new HttpRequestException("the site is down"));
            await Wait.Until(() => this.cache.Get(Small(1)).Failed, "the failure showed");

            this.clock.Advance(waits[i] - TimeSpan.FromSeconds(1));
            Assert.True(this.cache.Get(Small(1)).Failed);
            Assert.Equal(i + 1, this.loads.Count);

            this.clock.Advance(TimeSpan.FromSeconds(1));
            Assert.False(this.cache.Get(Small(1)).Failed);
        }

        Assert.Equal("Couldn't load card 1 of deck 4: the site is down", this.warnings.First());
        var texture = (await this.Started(waits.Length + 1))[^1].Succeed();
        await Wait.Until(() => this.cache.Get(Small(1)).Texture == texture, "the card showed in the end");
    }

    [Fact]
    public async Task ACardTheSiteDoesNotHaveIsAskedForAgainOnlyMuchLater()
    {
        this.cache.Get(Small(1));
        (await this.Started(1))[0].Fail(new CardImageMissingException("/assets/decks/4/Card_0001.png"));
        await Wait.Until(() => this.cache.Get(Small(1)).Failed, "the failure showed");

        // A card being tried again is no longer a failed one, so this says it isn't.
        this.clock.Advance(TimeSpan.FromMinutes(59));
        Assert.True(this.cache.Get(Small(1)).Failed);

        this.clock.Advance(TimeSpan.FromMinutes(1));
        Assert.False(this.cache.Get(Small(1)).Failed);
        await this.Started(2);
    }

    [Fact]
    public async Task ThePlayerCanHaveAFailedCardTriedAgainAtOnce()
    {
        this.cache.Get(Full(1));
        (await this.Started(1))[0].Fail(new CardImageMissingException("/assets/decks/4/Card_0001.png"));
        await Wait.Until(() => this.cache.Get(Full(1)).Failed, "the failure showed");

        this.cache.Retry(Full(1));

        Assert.False(this.cache.Get(Full(1)).Failed);
        await this.Started(2);
    }

    [Fact]
    public async Task PastTheBudgetTheLongestUnusedGoFirst()
    {
        var shown = new Dictionary<int, FakeTexture>();
        foreach (var card in Five)
        {
            shown[card] = await this.Show(Small(card));
            this.cache.NewFrame();
        }

        this.cache.Get(Small(5));
        this.cache.NewFrame();

        Assert.Equal([1, 2], shown.Where(s => s.Value.Disposed).Select(s => s.Key).Order());
        // It is loaded again when it is next wanted.
        Assert.NotSame(shown[1], await this.Show(Small(1)));
    }

    [Fact]
    public async Task WhatIsOnScreenStaysHoweverMuchItTakes()
    {
        var shown = new List<FakeTexture>();
        foreach (var card in Five)
            shown.Add(await this.Show(Small(card)));

        for (var frame = 0; frame < 3; frame++)
        {
            this.cache.NewFrame();
            Assert.All(Five, card => Assert.NotNull(this.cache.Get(Small(card)).Texture));
        }

        Assert.DoesNotContain(shown, texture => texture.Disposed);
    }

    [Fact]
    public async Task AReplacedScanTakesThePlaceOfTheOldWithoutABreak()
    {
        var checking = new TaskCompletionSource<FakeTexture?>();
        this.cache.Get(Small(1));
        var old = (await this.Started(1))[0].Succeed(_ => checking.Task);
        await Wait.Until(() => this.cache.Get(Small(1)).Texture == old, "the kept card showed");

        var rescanned = new FakeTexture("rescanned");
        checking.SetResult(rescanned);
        await Wait.Until(() => this.cache.Get(Small(1)).Texture == rescanned, "the new scan showed");

        // This frame may have drawn the old one before the new one came.
        this.cache.NewFrame();
        Assert.False(old.Disposed);
        this.cache.NewFrame();
        Assert.True(old.Disposed);
        Assert.False(rescanned.Disposed);
    }

    [Fact]
    public async Task KeptCardsAreCheckedOneAtATime()
    {
        var checks = new ConcurrentQueue<TaskCompletionSource<FakeTexture?>>();
        Task<FakeTexture?> Check(CancellationToken ct)
        {
            var check = new TaskCompletionSource<FakeTexture?>(TaskCreationOptions.RunContinuationsAsynchronously);
            checks.Enqueue(check);
            return check.Task;
        }

        this.Draw(2);
        var running = await this.Started(2);
        running.ForEach(l => l.Succeed(Check));
        await Wait.Until(() => running.All(l => this.cache.Get(l.Key).Texture is not null), "both showed");

        await Wait.Until(() => checks.Count == 1, "the first check started");
        checks.First().SetResult(null);
        await Wait.Until(() => checks.Count == 2, "the second check started once the first was done");
        checks.Last().SetResult(null);
    }

    [Fact]
    public async Task AKeptCardStaysWhenItCannotBeChecked()
    {
        this.cache.Get(Small(1));
        var kept = (await this.Started(1))[0].Succeed(_ => throw new HttpRequestException("the site is down"));
        await Wait.Until(() => !this.warnings.IsEmpty, "the failed check was logged");

        Assert.Equal(new CardImage<FakeTexture>(kept, Failed: false), this.cache.Get(Small(1)));
        Assert.Equal("Couldn't check card 1 of deck 4 for a newer scan: the site is down", this.warnings.Single());
    }

    [Fact]
    public async Task UnloadingLetsEverythingGoEvenWhatIsStillOnItsWay()
    {
        var shown = await this.Show(Small(1));
        this.cache.Get(Small(2));
        var late = (await this.Started(2))[1];

        this.cache.Dispose();
        var arrived = late.Succeed();

        Assert.True(shown.Disposed);
        await Wait.Until(() => arrived.Disposed, "the late one was let go");
        Assert.Equal(default, this.cache.Get(Small(1)));
        Assert.Empty(this.warnings);
    }

    private static CardImageKey Small(int card) => new(4, card, CardSize.Small);

    private static CardImageKey Full(int card) => new(4, card, CardSize.Full);

    /// <summary>Asks for the first <paramref name="count"/> cards, as a frame that draws them does.</summary>
    private void Draw(int count)
    {
        foreach (var card in Enumerable.Range(1, count))
            this.cache.Get(Small(card));
    }

    /// <summary>The loads so far, once there are <paramref name="count"/>: and no more than that.</summary>
    private async Task<List<Load>> Started(int count)
    {
        await Wait.Until(() => this.loads.Count >= count, $"{count} loads started");
        Assert.Equal(count, this.loads.Count);
        return [.. this.loads];
    }

    /// <summary>Asks for a card until it shows, as the frames do: the place of one that has just shown may not be free yet.</summary>
    private async Task<FakeTexture> Show(CardImageKey key)
    {
        var before = this.loads.Count;
        await Wait.Until(
            () =>
            {
                this.cache.Get(key);
                return this.loads.Count > before;
            },
            $"card {key.CardId} started");
        var texture = (await this.Started(before + 1))[^1].Succeed();
        await Wait.Until(() => this.cache.Get(key).Texture == texture, $"card {key.CardId} showed");
        return texture;
    }

    private sealed class Load(CardImageKey key)
    {
        public CardImageKey Key => key;

        public TaskCompletionSource<LoadedCard<FakeTexture>> Answer { get; } = new(TaskCreationOptions.RunContinuationsAsynchronously);

        public FakeTexture Succeed(Func<CancellationToken, Task<FakeTexture?>>? refresh = null)
        {
            var texture = new FakeTexture($"card {key.CardId}");
            this.Answer.SetResult(new LoadedCard<FakeTexture>(texture, refresh));
            return texture;
        }

        public void Fail(Exception why) => this.Answer.SetException(why);
    }
}
