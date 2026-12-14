using Dalamud.Game.Command;
using Dalamud.Interface.Windowing;
using Dalamud.Plugin;
using Dalamud.Plugin.Services;
using Dalamud.Utility;
using TarotGen.Plugin.Core;
using TarotGen.Plugin.Services;
using TarotGen.Plugin.Windows;

namespace TarotGen.Plugin;

/// <summary>
/// Composition root. Wires services + windows, registers /tarot, and tears
/// everything down symmetrically on unload. Everything works without an account:
/// drawing needs only a draw key, got once in the browser; linking an account
/// adds to it (owner options, locking, My Readings).
/// </summary>
public sealed class Plugin : IDalamudPlugin
{
    private const string CommandName = "/tarot";

    private readonly IDalamudPluginInterface pluginInterface;
    private readonly ICommandManager commandManager;

    private readonly HttpClient http;
    private readonly Configuration config;
    private readonly TokenStore tokenStore;
    private readonly TarotApiClient api;
    private readonly LinkService linkService;
    private readonly DrawKeyService drawKeys;
    private readonly CardTextureCache textures;

    private readonly WindowSystem windowSystem = new("TarotGen");
    private readonly MainWindow mainWindow;

    public Plugin(
        IDalamudPluginInterface pluginInterface,
        ICommandManager commandManager,
        ITextureProvider textureProvider,
        IPluginLog log)
    {
        this.pluginInterface = pluginInterface;
        this.commandManager = commandManager;

        this.config = pluginInterface.GetPluginConfig() as Configuration ?? new Configuration();

        // Each call has a limit of its own, which suits it: a whole answer in time for the
        // API, and for a scan only that it keeps arriving, however slowly.
        this.http = new HttpClient { Timeout = Timeout.InfiniteTimeSpan };
        var version = typeof(Plugin).Assembly.GetName().Version?.ToString() ?? "0.0.0";
        this.http.DefaultRequestHeaders.UserAgent.ParseAdd($"TarotGenPlugin/{version} (+https://tarotgen.io)");

        void Warn(string message) => log.Warning(message);
        void OpenBrowser(string url) => Util.OpenLink(url);

        this.tokenStore = new TokenStore(this.config, pluginInterface, log);
        this.api = new TarotApiClient(this.http, this.tokenStore, Configuration.SiteUrl, Warn);
        this.linkService = new LinkService(this.api, this.tokenStore, OpenBrowser, Warn);
        this.drawKeys = new DrawKeyService(this.api, this.tokenStore, OpenBrowser, Warn);

        var cacheDir = Path.Combine(pluginInterface.GetPluginConfigDirectory(), "cards");
        this.textures = new CardTextureCache(this.http, textureProvider, log, cacheDir);

        Ui.IconFont = pluginInterface.UiBuilder.IconFontHandle.Push;
        var catalog = new CatalogSession(this.api);
        var readingPanel = new ReadingPanel(this.api, catalog, this.textures);
        this.mainWindow = new MainWindow(
            this.api, catalog, readingPanel, this.linkService, this.drawKeys, this.config, () => this.config.Save(this.pluginInterface));

        this.windowSystem.AddWindow(this.mainWindow);

        this.commandManager.AddHandler(CommandName, new CommandInfo(this.OnCommand)
        {
            HelpMessage = "Open TarotGen. Also: /tarot <code|url> opens that reading.",
        });

        this.pluginInterface.UiBuilder.Draw += this.Draw;
        this.pluginInterface.UiBuilder.OpenMainUi += this.OpenMain;
        this.pluginInterface.UiBuilder.OpenConfigUi += this.OpenConfig;
    }

    public void Dispose()
    {
        this.pluginInterface.UiBuilder.Draw -= this.Draw;
        this.pluginInterface.UiBuilder.OpenMainUi -= this.OpenMain;
        this.pluginInterface.UiBuilder.OpenConfigUi -= this.OpenConfig;

        this.commandManager.RemoveHandler(CommandName);
        this.windowSystem.RemoveAllWindows();

        this.mainWindow.Dispose();
        Ui.IconFont = null;

        this.linkService.Dispose();
        this.drawKeys.Dispose();
        this.textures.Dispose();
        this.api.Dispose();
        this.http.Dispose();
    }

    private void OnCommand(string command, string args)
    {
        args = args.Trim();

        if (args.Length == 0)
        {
            this.mainWindow.Toggle();
            return;
        }

        // Anything else is a reading code or share link; the Reading tab says when it isn't one.
        this.mainWindow.ShowReading(args);
    }

    private void Draw()
    {
        this.textures.NewFrame();
        this.windowSystem.Draw();
    }

    private void OpenMain() => this.mainWindow.Toggle();

    // The config/gear button opens the window on its Settings tab.
    private void OpenConfig() => this.mainWindow.ShowSettings();
}
