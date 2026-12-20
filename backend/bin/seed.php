<?php

/**
 * `composer seed`: fills a new local database with made-up data, enough for every page
 * to have something on it: accounts, decks, spreads, readings, daily cards, messages,
 * card reports and submissions. Development runs on this, not on a copy of the live data.
 *
 * It writes to the database the app opens, Paths::database(), through the app's own checks
 * and services, making and migrating the file when there is none. It refuses, changing
 * nothing, when that database already holds a row, and unless APP_ENV is development. A
 * dev tool: deploy.ps1 doesn't ship bin/.
 *
 * The decks' cards are drawn here too, into db/seed-assets beside the database, where
 * dev-router.php looks first. Nothing is written to public/assets, which may hold the
 * only copy of the real scans off the host.
 *
 * The random seed is fixed, so two runs give the same names, spreads, cards and pictures.
 * Only a reading's id differs, which the app draws itself, and dates count back from today.
 */

declare(strict_types=1);

use DI\ContainerBuilder;
use Psr\Container\ContainerInterface;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tarot\Config\Env;
use Tarot\Config\Paths;
use Tarot\Database\Schema;
use Tarot\Repository\CardReportRepository;
use Tarot\Repository\ContactRepository;
use Tarot\Repository\DeckRepository;
use Tarot\Repository\DeckSystemRepository;
use Tarot\Repository\FavoriteDeckRepository;
use Tarot\Repository\FavoriteSpreadRepository;
use Tarot\Repository\PasskeyRepository;
use Tarot\Repository\PendingSpreadRepository;
use Tarot\Repository\PluginTokenRepository;
use Tarot\Repository\ReadingRepository;
use Tarot\Repository\SpecialCardRepository;
use Tarot\Repository\SpreadCategoryRepository;
use Tarot\Repository\SpreadRepository;
use Tarot\Repository\UserRepository;
use Tarot\Repository\UserSpreadRepository;
use Tarot\Service\AuthService;
use Tarot\Service\CardImageService;
use Tarot\Service\CardNameResolver;
use Tarot\Service\DailyCardService;
use Tarot\Service\DeckInput;
use Tarot\Service\ReadingService;
use Tarot\Service\SpreadInput;
use Tarot\Structure\CardReportReason;
use Tarot\Structure\Deck;
use Tarot\Structure\Reading;
use Tarot\Structure\User;
use Tarot\Utility\Clock;

require __DIR__ . '/../vendor/autoload.php';

/** Every made-up account's password, and the one that opens the reading with a password. */
const ACCOUNT_PASSWORD = 'made-up-reader';
const READING_PASSWORD = 'moonlight';

const DAY = 86400;

// -- Whether this database may be filled ---------------------------------------------

Env::load(Paths::envFile());
if (strtolower(trim(Env::get('APP_ENV', ''))) !== 'development') {
    refuse('Made-up data goes only into a development database. Set APP_ENV=development in ' . Paths::envFile() . ' first (backend/.env.example has every setting).');
}

$path = Paths::database();
if (holdsRows($path)) {
    refuse("{$path} already holds data. Move or delete that file first.");
}

if (!is_dir(dirname($path))) {
    mkdir(dirname($path), recursive: true);
}
touch($path);
Schema::migrate($path);

$container = new ContainerBuilder()->useAutowiring(true)->addDefinitions(__DIR__ . '/../api/dependencies.php')->build();
$db = service($container, PDO::class);
$random = new Randomizer(new Mt19937(20260101));
$now = time();

// -- Accounts ------------------------------------------------------------------------

$users = service($container, UserRepository::class);
$passwordHash = password_hash(ACCOUNT_PASSWORD, AuthService::passwordAlgo());
$account = static function (string $email, string $name, int $daysAgo, bool $active = true) use ($db, $users, $passwordHash, $now): User {
    $user = $users->create($email, $name);
    if ($active) {
        $users->updatePasswordHash($user->user_id, $passwordHash);
        $users->activate($user->user_id);
    }
    $db->prepare('UPDATE users SET registered_at = ?, last_login_at = ? WHERE user_id = ?')
        ->execute([at($now - $daysAgo * DAY), $active ? at($now - intdiv($daysAgo, 9) * DAY) : null, $user->user_id]);

    return $user;
};

$admin = $account('admin@example.test', 'Admin Account', 400);
$users->setAdmin($admin->user_id, true);
$reader = $account('reader@example.test', 'Reader Account', 210);
$juniper = $account('juniper@example.test', 'Juniper Ash', 150);
$linden = $account('linden@example.test', 'Linden Vale', 90);
$account('sorrel@example.test', 'Sorrel Finch', 45);
$account('marlow@example.test', 'Marlow Reed', 20);
$account('newcomer@example.test', 'Newcomer Waiting', 1, active: false);

// What the settings page lists as a passkey and a connected app. Nobody holds the key or the token.
service($container, PasskeyRepository::class)->create($reader->user_id, 'made-up-credential', 'made-up key', 'Old phone', 3);
service($container, PluginTokenRepository::class)->store($reader->user_id, hash('sha256', random_bytes(32)), 'TarotGen plugin', 'account', null);

// -- Deck systems and decks ----------------------------------------------------------

$systems = service($container, DeckSystemRepository::class);
$system = static fn(string $name, string $shortName, array $cards, array $review = ['approved' => true]): int => made($systems->create(
    DeckInput::deckSystem(['name' => $name, 'short_name' => $shortName, 'total_cards' => count($cards)]) + $review,
    DeckInput::deckSystemCards($cards),
), $name)->deck_system_id;

$classic = $system('Classic Tarot', 'Classic', classicCards());
$woodland = $system('Woodland Oracle', 'Woodland', woodlandCards());
$system('Tea Leaf Oracle', 'Tea Leaf', array_slice(woodlandCards(), 0, 12), ['approved' => false, 'submitted_by' => $juniper->user_id]);

$decks = service($container, DeckRepository::class);
$deck = static fn(string $name, int $system, array $fields, array $review = ['approved' => true, 'usable' => true]): Deck => made(
    $decks->create(DeckInput::deck(['name' => $name, 'deck_system_id' => $system] + $fields) + $review),
    $name,
);

$lantern = $deck('Paper Lantern Tarot', $classic, ['artist' => 'A. Maker', 'purchase_url' => 'https://example.com/paper-lantern']);
$harbor = $deck('Harbor Light Tarot', $classic, ['artist' => 'B. Maker', 'additional_cards' => 2]);
$forest = $deck('Forest Floor Oracle', $woodland, ['artist' => 'C. Maker', 'purchase_url' => 'https://example.com/forest-floor']);
$deck('Threadbare Tarot', $classic, ['artist' => 'D. Maker'], ['approved' => true, 'usable' => false]);
$deck('Midnight Garden Tarot', $classic, ['artist' => 'E. Maker'], ['approved' => false, 'submitted_by' => $reader->user_id]);

$specialCards = service($container, SpecialCardRepository::class);
foreach ([79 => ['The Lighthouse', 'guidance, a safe way in'], 80 => ['The Tide', 'return, patience']] as $cardId => [$name, $keywords]) {
    ['reversed_keywords' => $turned, 'reversed_meaning' => $turnedMeaning, 'reversed_advice' => $turnedAdvice] = $texts = cardTexts($name, $keywords);
    $specialCards->create(['deck_id' => $harbor->deck_id, 'card_id' => $cardId] + DeckInput::specialCard(
        $texts + ['keywords_reversed' => $turned, 'meaning_reversed' => $turnedMeaning, 'advice_reversed' => $turnedAdvice],
    ));
}

// -- Spreads -------------------------------------------------------------------------

$categories = array_column(service($container, SpreadCategoryRepository::class)->all(), 'category_id', 'name');
$spreads = service($container, SpreadRepository::class);
$spreadIds = [];
foreach (publicSpreads() as [$category, $name, $description, $positions]) {
    $spreadIds[] = $spreads->create(spread($name, $description, $positions) + ['category_id' => $categories[$category]])->spread_id;
}

$userSpreads = service($container, UserSpreadRepository::class);
$sunday = made($userSpreads->create($reader->user_id, spread('Sunday Reset', 'Three cards before the week begins.', [
    ['Leave behind', 25, 50], ['Carry over', 50, 50], ['Make room for', 75, 50],
])), 'Sunday Reset')->user_spread_id;
$userSpreads->create($reader->user_id, spread('Project Pulse', 'How a long piece of work is really going.', [
    ['Where it stands', 20, 50], ['What helps', 50, 25], ['What drags', 50, 75], ['Next move', 80, 50],
]));

$submissions = service($container, PendingSpreadRepository::class);
$submissions->create(spread('Four Winds', 'One card from each direction.', [
    ['North', 50, 15], ['East', 80, 50], ['South', 50, 85], ['West', 20, 50],
]), $juniper->user_id);
$submissions->create(spread('Open Door', 'What is on the other side, and whether to go through.', [
    ['Beyond', 35, 50], ['Go or stay', 65, 50],
]));

$favoriteDecks = service($container, FavoriteDeckRepository::class);
$favoriteDecks->add($reader->user_id, $lantern->deck_id);
$favoriteDecks->add($reader->user_id, $forest->deck_id);
$favoriteSpreads = service($container, FavoriteSpreadRepository::class);
$favoriteSpreads->add($reader->user_id, 'public', $spreadIds[0]);
$favoriteSpreads->add($reader->user_id, 'personal', $sunday);

// -- Readings ------------------------------------------------------------------------

$service = service($container, ReadingService::class);
$readings = service($container, ReadingRepository::class);
$cardNames = service($container, CardNameResolver::class);

// The app deals from the system's own randomness, for now. This gives a reading the cards
// the fixed seed deals, and the time it was made.
$settle = static function (Reading $reading, int $time) use ($db, $decks, $cardNames, $random): void {
    /** @var array{deck_id: int, draw: list<array<string,mixed>>} $info */
    $info = json_decode($reading->reading_info, true, flags: JSON_THROW_ON_ERROR);
    $deck = $decks->get($info['deck_id']);
    if (!$deck instanceof Deck) {
        throw new RuntimeException("Reading {$reading->reading_id} has no deck.");
    }
    $cards = array_slice($random->shuffleArray(range(1, $deck->getEffectiveTotalCards() + $deck->additional_cards)), 0, count($info['draw']));
    $names = $cardNames->resolve($deck, $cards);
    foreach ($cards as $i => $card) {
        $info['draw'][$i] = ['card_id' => $card, 'reversed' => $random->getInt(1, 4) === 1, 'card_name' => $names[$card]] + $info['draw'][$i];
    }
    $db->prepare('UPDATE readings SET reading_info = ?, reading_time = ? WHERE reading_id = ?')
        ->execute([json_encode($info, JSON_THROW_ON_ERROR), at($time), $reading->reading_id]);
};

$drawnFrom = [$lantern->deck_id, $harbor->deck_id, $forest->deck_id];
$shapes = [['number_of_cards' => 5], ...array_map(static fn(int $id): array => ['spread_id' => $id], $spreadIds), ['user_spread_id' => $sunday]];
foreach (journal() as $i => $entry) {
    $settle(
        $service->generate(['deck_id' => $drawnFrom[$i % 3], ...$shapes[$i % count($shapes)], ...$entry], $reader->user_id),
        $now - ($i * 4 + 1) * DAY + $random->getInt(0, DAY - 1),
    );
}
foreach ([$juniper, $linden, $admin] as $i => $user) {
    $settle($service->generate(['deck_id' => $lantern->deck_id, 'spread_id' => $spreadIds[$i], 'reading_name' => 'A first reading'], $user->user_id), $now - ($i + 2) * DAY);
}
// Guests' readings, enough for the admin's list to have a second page.
for ($i = 0; $i < 48; $i++) {
    $settle(
        $service->generate(['deck_id' => $drawnFrom[$random->getInt(0, 2)], ...$shapes[$random->getInt(0, count($spreadIds))], 'expires_in_days' => $i === 0 ? 7 : null]),
        $now - $i * DAY - $random->getInt(0, DAY - 1),
    );
}

// Two weeks of daily cards up to yesterday, one day missed and today's still to draw. The
// service draws only for today, so each is drawn and then moved to its day.
$dailyCards = service($container, DailyCardService::class);
foreach ([14, 13, 12, 11, 10, 9, 8, 7, 5, 4, 3, 2, 1] as $daysAgo) {
    $today = Clock::today();
    $card = $dailyCards->draw($reader->user_id, ['day' => $today, 'deck_id' => $forest->deck_id, 'use_reversals' => true]);
    $reading = made($readings->get((string) $card->reading_id), 'a daily card');
    $time = $now - $daysAgo * DAY;
    $settle($reading, $time);
    $db->prepare('UPDATE readings SET reading_name = ? WHERE reading_id = ?')->execute(['Daily card — ' . gmdate('j F Y', $time), $reading->reading_id]);
    $db->prepare('UPDATE daily_cards SET day = ? WHERE user_id = ? AND day = ?')->execute([gmdate('Y-m-d', $time), $reader->user_id, $today]);
}

// -- What an admin has waiting -------------------------------------------------------

$contacts = service($container, ContactRepository::class);
foreach ([
    [null, 'Wren Hollow', 'The cards look lovely on my phone. Could the spread page remember which deck I used last?'],
    [$juniper, $juniper->display_name, 'I sent in a spread called Four Winds. Is there anything missing from it?'],
    [null, 'Teasel Moss', "The share link I sent a friend opened fine, thank you.\n\nOne question: can a reading be printed on a single page?"],
    [$reader, $reader->display_name, 'Two of the cards in Harbor Light Tarot look darker than the others. I reported them from the reading.'],
] as $i => [$user, $name, $message]) {
    $contact = made($contacts->create(['user_id' => $user?->user_id, 'name' => $name, 'email' => $user->email ?? 'visitor@example.test', 'message' => $message]), "{$name}'s message");
    $contacts->markRead($contact->contact_id, $i >= 2);
    $db->prepare('UPDATE contacts SET submitted_at = ? WHERE contact_id = ?')->execute([at($now - ($i * 3 + 1) * DAY), $contact->contact_id]);
}

$reports = service($container, CardReportRepository::class);
foreach ([
    [$harbor, 12, CardReportReason::Quality, 'Much darker than the cards around it.'],
    [$harbor, 12, CardReportReason::Quality, ''],
    [$harbor, 40, CardReportReason::Artifact, 'A hair across the top left corner.'],
    [$lantern, 3, CardReportReason::Cropping, 'The left border is cut off.'],
    [$forest, 7, CardReportReason::WrongCard, 'This shows another card.'],
    [$lantern, 56, CardReportReason::Other, 'The name is hard to read at this size.'],
] as [$reported, $card, $reason, $details]) {
    $reports->report($reported->deck_id, $card, $cardNames->resolve($reported, [$card])[$card] ?? '', $reason, $details);
}
$reports->setResolved($reports->get(true)[0]->report_id, true);

// -- The cards' pictures -------------------------------------------------------------

$pictures = dirname($path) . '/seed-assets/decks';
$images = new CardImageService($pictures);
foreach ([
    [$lantern, 0xFAF3E2, 0x5C4033, 0xC96034],
    [$harbor, 0xDDEBF2, 0x183652, 0xDEAA3C],
    [$forest, 0xE5ECDB, 0x29422D, 0x925470],
] as [$drawn, $paper, $ink, $accent]) {
    $images->ensureDeckFolders($drawn->deck_id);
    $folder = "{$pictures}/{$drawn->deck_id}";
    drawBack("{$folder}/Card_Back.png", $ink, $paper, $accent);
    foreach ($cardNames->resolve($drawn, range(1, $drawn->getEffectiveTotalCards() + $drawn->additional_cards)) as $cardId => $name) {
        drawCard("{$folder}/" . CardImageService::scanFileName($cardId), $cardId, $name, $paper, $ink, $accent);
    }
    $images->generateForDeck($drawn->deck_id);
}

echo "Filled {$path} with made-up data.\n"
    . 'Start the site with `task dev` and sign in at http://localhost:5173/login with the password ' . ACCOUNT_PASSWORD . ":\n"
    . "  {$reader->email} has a journal, spreads and daily cards; {$admin->email} is an admin.\n"
    . 'The reading that asks for a password opens with ' . READING_PASSWORD . ".\n";

// -- Helpers -------------------------------------------------------------------------

function refuse(string $message): never
{
    fwrite(STDERR, "Nothing was changed. {$message}\n");
    exit(1);
}

/** Whether the database has a row in any table but the ones its migrations fill. */
function holdsRows(string $path): bool
{
    if (!is_file($path) || filesize($path) === 0) {
        return false;
    }
    $db = new PDO('sqlite:' . $path);
    $tables = $db->prepare("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite\\_%' ESCAPE '\\' AND name NOT IN (?, 'spread_categories')");
    $tables->execute([Schema::LOG_TABLE]);
    foreach ($tables->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $row = $db->prepare("SELECT 1 FROM \"{$table}\" LIMIT 1");
        $row->execute();
        if ($row->fetchColumn() !== false) {
            return true;
        }
    }

    return false;
}

/**
 * The app's own instance of a class.
 *
 * @template T of object
 * @param class-string<T> $class
 * @return T
 */
function service(ContainerInterface $container, string $class): object
{
    $service = $container->get($class);

    return $service instanceof $class ? $service : throw new RuntimeException("The container has no {$class}.");
}

/**
 * What a repository made, or an error when it refused.
 *
 * @template T of object
 * @param T|null $made
 * @return T
 */
function made(?object $made, string $what): object
{
    return $made ?? throw new RuntimeException("The app refused {$what}.");
}

function at(int $time): string
{
    return gmdate(Clock::FORMAT, $time);
}

/**
 * A spread as a client sends one, through the checks a request goes through.
 *
 * @param list<array{0: string, 1: int, 2: int, 3?: string, 4?: int}> $positions Title, x, y, what it asks, rotation.
 * @return array<string,mixed>
 */
function spread(string $name, string $description, array $positions): array
{
    $layout = [];
    foreach ($positions as $i => $position) {
        $layout[] = [
            'order' => $i + 1,
            'title' => $position[0],
            'x' => $position[1],
            'y' => $position[2],
            'description' => $position[3] ?? '',
            'rotation' => $position[4] ?? 0,
        ];
    }
    SpreadInput::layout($layout, "{$name} has no positions.");

    return ['name' => SpreadInput::name($name), 'description' => $description, 'positions' => $layout];
}

/**
 * The spread library: each one's category, name, description and positions (spread()).
 *
 * @return list<array{string, string, string, list<array{0: string, 1: int, 2: int, 3?: string, 4?: int}>}>
 */
function publicSpreads(): array
{
    return [
        ['General', 'Past, Present, Future', 'Where a question has come from, where it stands and where it is heading.', [
            ['Past', 25, 50, 'What led here.'],
            ['Present', 50, 50, 'What is true now.'],
            ['Future', 75, 50, 'Where this is heading.'],
        ]],
        ['General', 'Celtic Cross', 'Ten cards around one question, for when three are too few.', [
            ['The heart of it', 38, 50, 'What the question is really about.'],
            ['What crosses it', 38, 50, 'What stands in the way.', 90],
            ['Beneath', 38, 85, 'What it rests on.'],
            ['Behind', 14, 50, 'What is passing.'],
            ['Above', 38, 15, 'What could come of it.'],
            ['Ahead', 62, 50, 'What comes next.'],
            ['Yourself', 88, 88],
            ['Around you', 88, 62],
            ['Hopes and fears', 88, 37],
            ['Outcome', 88, 12],
        ]],
        ['Love & relationships', 'Two Chairs', 'Two people and what sits between them.', [
            ['You', 20, 30],
            ['Them', 80, 30],
            ['Between you', 50, 50, 'What you share, easy or not.'],
            ['What you bring', 20, 75],
            ['What they bring', 80, 75],
        ]],
        ['Career', 'The Next Step', 'For a change of work, or a change in the work you have.', [
            ['What you have', 20, 50],
            ['What you want', 40, 50],
            ['What to learn', 60, 50],
            ['First step', 80, 50, 'Something small enough for this week.'],
        ]],
        ['Decisions', 'Two Roads', 'One choice, seen from both ends.', [
            ['The choice', 50, 80],
            ['This road', 25, 50],
            ['Where it leads', 20, 18],
            ['That road', 75, 50],
            ['Where it leads', 80, 18],
        ]],
        ['Self-reflection', 'Evening Check-In', 'A short look back over the day.', [
            ['What I noticed', 25, 50],
            ['What I missed', 50, 50],
            ['What to rest from', 75, 50],
        ]],
        ['Seasonal', 'Turn of the Season', 'For the first day of a new season.', [
            ['What is ending', 20, 60],
            ['What to keep', 40, 40],
            ['What to plant', 60, 40],
            ['What will grow', 80, 60],
        ]],
    ];
}

/**
 * What the reader wrote with each of their readings, newest first, as a request sends it.
 *
 * @return list<array<string,mixed>>
 */
function journal(): array
{
    $notes = "**First thoughts:** quieter than I expected.\n\n- The middle card is the one to sit with.\n- Look at this again in a month.\n\n> Nothing here needs deciding today.";

    return [
        ['reading_name' => 'A slow start', 'question' => 'What should this week be about?', 'tags' => ['weekly', 'rest'], 'reading_notes' => $notes],
        ['reading_name' => 'Before the interview', 'question' => 'What do I need to remember on the day?', 'tags' => ['career'], 'reading_notes' => $notes],
        ['reading_name' => 'For a friend', 'question' => 'Is now the time to move?', 'querent' => 'A friend', 'tags' => ['friends', 'home'], 'visibility' => 'password', 'password' => READING_PASSWORD],
        ['reading_name' => 'Not for sharing', 'question' => 'What am I avoiding?', 'tags' => ['self'], 'reading_notes' => $notes, 'visibility' => 'private'],
        ['reading_name' => 'Unsigned', 'question' => 'What does the group need from me?', 'hide_user' => true],
        ['reading_name' => 'The garden plan', 'question' => 'Where do I begin?', 'tags' => ['home', 'spring']],
        ['reading_name' => 'End of the month', 'tags' => ['monthly'], 'reading_notes' => $notes],
        ['reading_name' => 'Two offers', 'question' => 'Which of the two fits the life I have?', 'tags' => ['career', 'choices']],
        ['question' => 'What is worth finishing?'],
        ['reading_name' => 'After the call', 'querent' => 'Family', 'tags' => ['family']],
        ['reading_name' => 'New notebook', 'tags' => ['weekly'], 'reading_notes' => $notes],
        ['reading_name' => 'First of the season', 'question' => 'What is ready to change?', 'tags' => ['monthly', 'spring']],
    ];
}

/** @return array{name: string, keywords: string, meaning: string, advice: string, reversed_keywords: string, reversed_meaning: string, reversed_advice: string} */
function cardTexts(string $name, string $keywords): array
{
    $first = explode(', ', $keywords)[0];

    return [
        'name' => $name,
        'keywords' => $keywords,
        'meaning' => "{$name} speaks of {$keywords}. It asks where that already shows in the question.",
        'advice' => "Give {$first} a little more room than feels natural.",
        'reversed_keywords' => "{$first} held back",
        'reversed_meaning' => "{$name} reversed: {$first} is there, and something keeps it from moving.",
        'reversed_advice' => "Look for what is in the way of {$first} before pushing on.",
    ];
}

/** @return list<array<string,string>> The 78 cards of a tarot deck. */
function classicCards(): array
{
    $cards = [];
    foreach ([
        'The Fool' => 'beginnings, trust', 'The Magician' => 'skill, will', 'The High Priestess' => 'intuition, quiet',
        'The Empress' => 'care, abundance', 'The Emperor' => 'order, authority', 'The Hierophant' => 'tradition, teaching',
        'The Lovers' => 'choice, union', 'The Chariot' => 'drive, direction', 'Strength' => 'patience, courage',
        'The Hermit' => 'solitude, search', 'Wheel of Fortune' => 'change, cycles', 'Justice' => 'fairness, truth',
        'The Hanged Man' => 'pause, perspective', 'Death' => 'endings, renewal', 'Temperance' => 'balance, blending',
        'The Devil' => 'habit, attachment', 'The Tower' => 'upheaval, clearing', 'The Star' => 'hope, healing',
        'The Moon' => 'dreams, uncertainty', 'The Sun' => 'joy, clarity', 'Judgment' => 'reckoning, calling',
        'The World' => 'completion, wholeness',
    ] as $name => $keywords) {
        $cards[] = cardTexts($name, $keywords);
    }

    $ranks = [
        'Ace' => 'a first spark', 'Two' => 'a balance', 'Three' => 'growth', 'Four' => 'a resting place', 'Five' => 'a strain',
        'Six' => 'a passage', 'Seven' => 'a test', 'Eight' => 'movement', 'Nine' => 'nearness', 'Ten' => 'fullness',
        'Page' => 'a message', 'Knight' => 'a pursuit', 'Queen' => 'mastery within', 'King' => 'mastery shown',
    ];
    foreach (['Wands' => 'energy', 'Cups' => 'feeling', 'Swords' => 'thought', 'Pentacles' => 'work'] as $suit => $realm) {
        foreach ($ranks as $rank => $stage) {
            $cards[] = cardTexts("{$rank} of {$suit}", "{$stage}, {$realm}");
        }
    }

    return $cards;
}

/** @return list<array<string,string>> The 24 cards of an oracle deck. */
function woodlandCards(): array
{
    $cards = [];
    foreach ([
        'Acorn' => 'potential', 'Antler' => 'strength', 'Badger' => 'persistence', 'Bark' => 'protection',
        'Bramble' => 'boundaries', 'Brook' => 'flow', 'Burrow' => 'shelter', 'Canopy' => 'perspective',
        'Clearing' => 'clarity', 'Dew' => 'freshness', 'Ember' => 'warmth', 'Fern' => 'unfolding',
        'Fox' => 'wit', 'Frost' => 'stillness', 'Hare' => 'alertness', 'Hollow' => 'rest',
        'Lichen' => 'patience', 'Moss' => 'softness', 'Mushroom' => 'connection', 'Nest' => 'home',
        'Owl' => 'insight', 'Root' => 'grounding', 'Seed' => 'intention', 'Thicket' => 'complexity',
    ] as $name => $keywords) {
        $cards[] = cardTexts($name, $keywords);
    }

    return $cards;
}

/** A blank card with its border, in a deck's usual shape (5 to 8.6). Each color is 0xRRGGBB. */
function blankCard(int $paper, int $ink): GdImage
{
    $image = imagecreatetruecolor(250, 430);
    imagefill($image, 0, 0, $paper);
    foreach ([8, 9, 14] as $inset) {
        imagerectangle($image, $inset, $inset, 250 - $inset, 430 - $inset, $ink);
    }

    return $image;
}

/** A deck's back: rows of diamonds. */
function drawBack(string $file, int $paper, int $ink, int $accent): void
{
    $image = blankCard($paper, $ink);
    for ($row = 0; $row < 11; $row++) {
        for ($column = 0; $column < 6; $column++) {
            [$x, $y] = [40 + $column * 34, 45 + $row * 34];
            imagefilledpolygon($image, [$x, $y - 13, $x + 13, $y, $x, $y + 13, $x - 13, $y], ($row + $column) % 2 === 0 ? $ink : $accent);
        }
    }
    imagepng($image, $file);
}

/**
 * A card's face: its name under one to ten stars, whose number and points follow the card's
 * own number, so a grid of cards can be told apart.
 */
function drawCard(string $file, int $number, string $name, int $paper, int $ink, int $accent): void
{
    $image = blankCard($paper, $ink);
    $stars = ($number - 1) % 10 + 1;
    $points = intdiv($number - 1, 10) % 6 + 3;
    $columns = $stars > 3 ? 2 : 1;
    $rowHeight = 300 / ceil($stars / $columns);
    $radius = min(55.0, $rowHeight / 2 - 4);

    for ($i = 0; $i < $stars; $i++) {
        $alone = $columns === 1 || ($i === $stars - 1 && $stars % 2 === 1);
        $x = $alone ? 125 : 72 + 106 * ($i % 2);
        $y = 35 + $rowHeight * (intdiv($i, $columns) + 0.5);
        $corners = [];
        for ($corner = 0; $corner < 2 * $points; $corner++) {
            $reach = $corner % 2 === 0 ? $radius : $radius * 0.5;
            $corners[] = (int) round($x + $reach * sin(M_PI * $corner / $points));
            $corners[] = (int) round($y - $reach * cos(M_PI * $corner / $points));
        }
        imagefilledpolygon($image, $corners, $i % 2 === 0 ? $ink : $accent);
    }

    imagestring($image, 5, intdiv(250 - imagefontwidth(5) * strlen($name), 2), 375, $name, $ink);
    imagepng($image, $file);
}
