<?php

declare(strict_types=1);

use PlateGame\Database;
use PlateGame\Game;
use PlateGame\GameService;
use PlateGame\Leaderboard;
use PlateGame\PlateEntries;
use PlateGame\Player;
use PlateGame\Scoring;
use PlateGame\States;
$secureCookie = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => $secureCookie,
]);
session_start();

$requestedGameCode = $_GET['new_game'] ?? $_GET['code'] ?? null;
if (is_string($requestedGameCode)) {
    $requestedGameCode = strtoupper(trim($requestedGameCode));
    $currentGameCode = strtoupper((string) ($_SESSION['game_code'] ?? ''));
    if (preg_match('/^[A-Z]{5}$/', $requestedGameCode) === 1
        && $requestedGameCode !== $currentGameCode) {
        unset($_SESSION['player_id'], $_SESSION['game_code'], $_SESSION['confirm_leave']);
    }
}

if (!isset($_SESSION['player_csrf_token'])) {
    $_SESSION['player_csrf_token'] = bin2hex(random_bytes(32));
}

$config = require dirname(__DIR__) . '/autoload.php';
$database = new Database($config['database']);
$states = new States($database);
$games = new Game($database);
$players = new Player($database, $states);
$entries = new PlateEntries($database, $states);
$scoring = new Scoring($states, $database);
$service = new GameService($games, $players, $entries, $scoring);
$leaderboard = new Leaderboard($games, $players, $entries, $scoring);

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$formatTimeAgo = static function (string $timestamp): string {
    $entryTime = new DateTimeImmutable($timestamp);
    $secondsAgo = max(0, (new DateTimeImmutable())->getTimestamp() - $entryTime->getTimestamp());

    if ($secondsAgo < 60) {
        return 'just now';
    }
    if ($secondsAgo < 3600) {
        return (int) floor($secondsAgo / 60) . 'm ago';
    }
    if ($secondsAgo < 86400) {
        return (int) floor($secondsAgo / 3600) . 'h ago';
    }
    if ($secondsAgo < 2592000) {
        return (int) floor($secondsAgo / 86400) . 'd ago';
    }

    return $entryTime->format('M j');
};
$scoreLabels = [
    'state_count_points' => 'States found',
    'adjacent_state_points' => 'State connections',
    'capital_distance_points' => 'Capital miles',
    'bonus_points' => 'Bonus points',
];
$error = null;
$prefillCode = $_GET['new_game'] ?? $_GET['code'] ?? '';
$joinCode = is_string($prefillCode) ? strtoupper(trim($prefillCode)) : '';
$nickname = '';
$flash = $_SESSION['player_flash'] ?? null;
unset($_SESSION['player_flash']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = (string) ($_POST['csrf_token'] ?? '');

    if (!hash_equals($_SESSION['player_csrf_token'], $submittedToken)) {
        http_response_code(400);
        $error = 'This form expired. Please try again.';
    } else {
        $action = (string) ($_POST['action'] ?? '');
        try {
            if ($action === 'join') {
                $joinCode = strtoupper(trim((string) ($_POST['game_code'] ?? '')));
                $nickname = trim((string) ($_POST['nickname'] ?? ''));
                $homeStateValue = (string) ($_POST['home_state'] ?? '');
                $pin = (string) ($_POST['pin'] ?? '');
                $joined = $service->joinGame(
                    $joinCode,
                    $nickname,
                    $homeStateValue === '' ? null : $homeStateValue,
                    $pin
                );
                session_regenerate_id(true);
                $_SESSION['player_id'] = $joined['player']['id'];
                $_SESSION['game_code'] = $joined['game']['game_code'];
                $_SESSION['player_csrf_token'] = bin2hex(random_bytes(32));
                $_SESSION['player_flash'] = [
                    'kind' => 'success',
                    'message' => $joined['rejoined'] ? 'Welcome back. Your trip is ready.' : 'You’re in. Happy plate spotting!',
                ];
                header('Location: ' . $_SERVER['SCRIPT_NAME'], true, 303);
                exit;
            }

            if ($action === 'ask_leave') {
                if (!isset($_SESSION['player_id'])) {
                    throw new InvalidArgumentException('There is no active player session to leave.');
                }
                $_SESSION['confirm_leave'] = true;
                $_SESSION['player_csrf_token'] = bin2hex(random_bytes(32));
                header('Location: ' . $_SERVER['SCRIPT_NAME'], true, 303);
                exit;
            }

            if ($action === 'cancel_leave') {
                unset($_SESSION['confirm_leave']);
                $_SESSION['player_csrf_token'] = bin2hex(random_bytes(32));
                $_SESSION['player_flash'] = ['kind' => 'success', 'message' => 'You stayed in the game.'];
                header('Location: ' . $_SERVER['SCRIPT_NAME'], true, 303);
                exit;
            }

            if ($action === 'confirm_leave') {
                if (empty($_SESSION['confirm_leave'])) {
                    throw new InvalidArgumentException('Please request game exit before confirming.');
                }
                unset($_SESSION['player_id'], $_SESSION['game_code'], $_SESSION['confirm_leave']);
                $_SESSION['player_csrf_token'] = bin2hex(random_bytes(32));
                $_SESSION['player_flash'] = ['kind' => 'success', 'message' => 'You left the game on this device. Your trip entries are still saved.'];
                header('Location: ' . $_SERVER['SCRIPT_NAME'], true, 303);
                exit;
            }

            $playerId = (int) ($_SESSION['player_id'] ?? 0);
            if ($playerId < 1) {
                throw new InvalidArgumentException('Join a game before recording an entry.');
            }

            if ($action === 'select_state') {
                $service->selectState($playerId, (string) ($_POST['state_code'] ?? ''));
                $_SESSION['player_flash'] = ['kind' => 'success', 'message' => 'State added to your trip.'];
            } elseif ($action === 'record_bonus') {
                $service->recordBonus($playerId, (string) ($_POST['bonus_code'] ?? ''));
                $_SESSION['player_flash'] = ['kind' => 'success', 'message' => 'Bonus plate added to your score.'];
            } elseif ($action === 'remove_entry') {
                $removed = $service->removeEntry($playerId, (int) ($_POST['entry_id'] ?? 0));
                $_SESSION['player_flash'] = [
                    'kind' => $removed ? 'success' : 'warning',
                    'message' => $removed ? 'Entry removed.' : 'That entry could not be removed.',
                ];
            } else {
                throw new InvalidArgumentException('That action is not available.');
            }

            $_SESSION['player_csrf_token'] = bin2hex(random_bytes(32));
            header('Location: ' . $_SERVER['SCRIPT_NAME'], true, 303);
            exit;
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
        } catch (Throwable) {
            $error = 'That action could not be completed. Please try again.';
        }
    }
}

$player = null;
$game = null;
$playerScores = null;
$playerStanding = null;
$playerEntries = [];
$availableStates = [];
$activeBonuses = [];
$rankings = [];
$entryStateDetails = [];
$statesList = $states->getAll();
$availableStates = $statesList;

if (isset($_SESSION['player_id'], $_SESSION['game_code'])) {
    $player = $players->findById((int) $_SESSION['player_id']);
    $game = $games->findByCode((string) $_SESSION['game_code']);
    if ($player === null || $game === null || $player['game_id'] !== $game['id']) {
        unset($_SESSION['player_id'], $_SESSION['game_code']);
        $player = null;
        $game = null;
    } else {
        $playerScores = $service->getPlayerScores($player['id']);
        $playerStanding = $leaderboard->getPlayerStanding($game['id'], $player['id']);
        $playerEntries = $entries->getForPlayer($player['id']);
        $selectedStateCodes = $entries->getStateCodesForPlayer($player['id']);
        $availableStates = array_values(array_filter(
            $statesList,
            static fn (array $state): bool => !in_array($state['state_abbrev'], $selectedStateCodes, true)
        ));
        $rankings = $leaderboard->getForGame($game['id']);
        $bonusStatement = $database->getConnection()->query(
            'SELECT bonus_code, bonus_name, points FROM bonus_points
             WHERE is_active = 1 ORDER BY bonus_name'
        );
        $activeBonuses = $bonusStatement->fetchAll(PDO::FETCH_ASSOC);
        foreach ($playerEntries as $entry) {
            if ($entry['entry_type'] !== 'state') {
                continue;
            }
            $state = $states->findByAbbreviation($entry['state_abbrev']);
            if ($state !== null) {
                $entryStateDetails[$entry['id']] = [
                    'state_name' => $state['state_name'],
                    'capital_name' => $state['capital_name'],
                    'state_connections' => $states->getDistanceInStates($player['home_state'], $entry['state_abbrev']) ?? 0,
                    'capital_miles' => $states->getCapitalDistanceMiles($player['home_state'], $entry['state_abbrev']) ?? 0,
                ];
            }
        }
    }
}

$scriptPath = $escape($_SERVER['SCRIPT_NAME']);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title><?= $player !== null ? $escape($game['game_name']) . ' · License Plate Game' : 'Join a Game · License Plate Game' ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bulma@1.0.4/css/bulma.min.css">
    <link rel="stylesheet" href="player.css">
</head>
<body>
<main class="section player-shell">
    <div class="container player-container">
        <header class="brand-row">
            <span class="brand-mark" aria-hidden="true">✦</span>
            <span>License Plate Game</span>
            <span class="tag is-rounded trip-tag">Road trip mode</span>
        </header>

        <?php if ($error !== null): ?>
            <div class="notification is-danger is-light" role="alert"><?= $escape($error) ?></div>
        <?php elseif (is_array($flash)): ?>
            <div class="notification <?= $flash['kind'] === 'success' ? 'is-success' : 'is-warning' ?> is-light" role="status">
                <?= $escape($flash['message']) ?>
            </div>
        <?php endif; ?>

        <?php if ($player === null): ?>
            <section class="box join-card" aria-labelledby="page-title">
                <p class="eyebrow">Your next stop: everywhere</p>
                <h1 class="title is-2" id="page-title">Join the game</h1>
                <p class="intro">Enter the code from your trip admin, pick a nickname, and tell us your home state.</p>

                <form method="post" action="<?= $scriptPath ?>">
                    <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['player_csrf_token']) ?>">
                    <input type="hidden" name="action" value="join">

                    <div class="field">
                        <label class="label" for="game_code">Five-letter game code</label>
                        <div class="control">
                            <input class="input is-medium code-input" id="game_code" name="game_code"
                                type="text" minlength="5" maxlength="5" pattern="[A-Za-z]{5}"
                                autocomplete="off" autocapitalize="characters" value="<?= $escape($joinCode) ?>" required>
                        </div>
                    </div>

                    <div class="field">
                        <label class="label" for="nickname">Your nickname</label>
                        <div class="control">
                            <input class="input is-medium" id="nickname" name="nickname" type="text"
                                maxlength="32" autocomplete="nickname" value="<?= $escape($nickname) ?>" required>
                        </div>
                    </div>

                    <div class="field">
                        <label class="label" for="pin">Four-digit PIN</label>
                        <div class="control">
                            <input class="input is-medium pin-input" id="pin" name="pin" type="password"
                                inputmode="numeric" pattern="[0-9]{4}" minlength="4" maxlength="4"
                                autocomplete="off" required>
                        </div>
                        <p class="help">Choose a PIN the first time. Reuse it with your nickname to rejoin later.</p>
                    </div>

                    <div class="field">
                        <label class="label" for="home_state">Home state <span class="optional-label">(new players)</span></label>
                        <div class="control select is-medium is-fullwidth">
                            <select id="home_state" name="home_state">
                                <option value="">Choose your state if joining for the first time</option>
                                <?php foreach ($statesList as $state): ?>
                                    <option value="<?= $escape($state['state_abbrev']) ?>">
                                        <?= $escape($state['state_name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="field action-field">
                        <button class="button is-primary is-medium is-fullwidth" type="submit">
                            Join the crew <span aria-hidden="true">↗</span>
                        </button>
                    </div>
                </form>
            </section>
            <p class="footer-note">Spot a plate. Add a state. Cheer on your crew.</p>
        <?php else: ?>
            <section class="game-heading">
                <div>
                    <p class="eyebrow">You’re playing</p>
                    <h1 class="title is-2"><?= $escape($game['game_name']) ?></h1>
                    <p class="player-greeting">Hi, <?= $escape($player['nickname']) ?> from <?= $escape($player['home_state']) ?>!</p>
                </div>
                <div class="game-code-badge" aria-label="Game code <?= $escape($game['game_code']) ?>">
                    <span>Game code</span>
                    <strong><?= $escape($game['game_code']) ?></strong>
                </div>
                <a class="public-results-link" href="results.php?code=<?= rawurlencode($game['game_code']) ?>">Public results</a>
            </section>

            <?php if ($game['status'] === 'finished'): ?>
                <div class="notification is-warning is-light" role="status">This game is finished. Here are the final standings.</div>
            <?php endif; ?>

            <div class="columns is-variable is-4 dashboard-columns">
                <div class="column is-5">
                    <section class="box score-card" aria-labelledby="score-title">
                        <p class="eyebrow">Your scores</p>
                        <h2 class="title is-4 score-heading" id="score-title">Four ways to lead</h2>
                        <div class="score-grid">
                            <?php foreach ($scoreLabels as $category => $label): ?>
                                <div class="score-metric">
                                    <span class="metric-label"><?= $escape($label) ?></span>
                                    <strong><?= number_format($playerScores[$category]) ?></strong>
                                    <span class="metric-rank">
                                        Rank <?= $playerStanding['ranks'][$category] ?> of <?= count($rankings[$category]) ?>
                                    </span>
                                    <details class="score-hint">
                                        <summary>How counted?</summary>
                                        <p>
                                            <?php if ($category === 'state_count_points'): ?>
                                                One point for each different state you select.
                                            <?php elseif ($category === 'adjacent_state_points'): ?>
                                                Add the shortest state-to-state connections from your home state to each selected state.
                                            <?php elseif ($category === 'capital_distance_points'): ?>
                                                Add the straight-line miles from your home capital to each selected state capital, rounded to the nearest mile.
                                            <?php else: ?>
                                                Add the point value of every bonus entry. Repeated bonus categories count again.
                                            <?php endif; ?>
                                        </p>
                                    </details>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </section>

                    <section class="box entry-card" aria-labelledby="entry-title">
                        <p class="eyebrow">Keep spotting</p>
                        <h2 class="title is-4" id="entry-title">Add to your trip</h2>
                        <?php if ($game['status'] === 'active'): ?>
                            <?php if ($availableStates !== []): ?>
                                <form class="entry-form" method="post" action="<?= $scriptPath ?>">
                                    <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['player_csrf_token']) ?>">
                                    <input type="hidden" name="action" value="select_state">
                                    <div class="field">
                                        <label class="label" for="state_code">State plate</label>
                                        <div class="field has-addons">
                                            <div class="control select is-fullwidth">
                                                <select id="state_code" name="state_code" required>
                                                    <option value="">Choose a state</option>
                                                    <?php foreach ($availableStates as $state): ?>
                                                        <option value="<?= $escape($state['state_abbrev']) ?>">
                                                            <?= $escape($state['state_name']) ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                            <div class="control">
                                                <button class="button is-link" type="submit">Add</button>
                                            </div>
                                        </div>
                                    </div>
                                </form>
                            <?php else: ?>
                                <p class="all-states-found">You found all 50 states. Nice spotting!</p>
                            <?php endif; ?>
                            <form class="entry-form" method="post" action="<?= $scriptPath ?>">
                                <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['player_csrf_token']) ?>">
                                <input type="hidden" name="action" value="record_bonus">
                                <div class="field">
                                    <label class="label" for="bonus_code">Bonus plate</label>
                                    <div class="field has-addons">
                                        <div class="control select is-fullwidth">
                                            <select id="bonus_code" name="bonus_code" required>
                                                <option value="">Choose a bonus</option>
                                                <?php foreach ($activeBonuses as $bonus): ?>
                                                    <option value="<?= $escape($bonus['bonus_code']) ?>">
                                                        <?= $escape($bonus['bonus_name']) ?> (+<?= (int) $bonus['points'] ?>)
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="control">
                                            <button class="button is-link" type="submit">Add</button>
                                        </div>
                                    </div>
                                </div>
                            </form>
                        <?php else: ?>
                            <p class="muted-copy">Entries are closed for this game.</p>
                        <?php endif; ?>
                    </section>
                </div>

                <div class="column is-7">
                    <section class="box leaderboard-card" aria-labelledby="leaderboard-title">
                        <div class="section-heading">
                            <div>
                                <p class="eyebrow">Crew standings</p>
                                <h2 class="title is-4" id="leaderboard-title">Category leaders</h2>
                            </div>
                            <span class="tag is-rounded player-count"><?= count($rankings['state_count_points']) ?> players</span>
                        </div>
                        <?php if ($rankings['state_count_points'] === []): ?>
                            <p class="muted-copy">Your crew’s scores will show up here.</p>
                        <?php else: ?>
                            <div class="columns is-multiline metric-boards">
                                <?php foreach ($scoreLabels as $category => $label): ?>
                                    <div class="column is-6">
                                        <section class="metric-board" aria-label="<?= $escape($label) ?> leaderboard">
                                            <h3 class="metric-board-title"><?= $escape($label) ?></h3>
                                            <div class="table-container">
                                                <table class="table is-fullwidth leaderboard-table">
                                                    <thead>
                                                        <tr><th>Rank</th><th>Player</th><th class="has-text-right">Points</th></tr>
                                                    </thead>
                                                    <tbody>
                                                        <?php foreach ($rankings[$category] as $ranking): ?>
                                                            <tr class="<?= $ranking['player_id'] === $player['id'] ? 'is-current-player' : '' ?>">
                                                                <td><span class="rank-pill"><?= $ranking['rank'] ?></span></td>
                                                                <td>
                                                                    <span class="rank-name"><?= $escape($ranking['nickname']) ?></span>
                                                                    <span class="rank-home"><?= $escape($ranking['home_state']) ?></span>
                                                                </td>
                                                                <td class="has-text-right points-cell"><?= number_format($ranking['points']) ?></td>
                                                            </tr>
                                                        <?php endforeach; ?>
                                                    </tbody>
                                                </table>
                                            </div>
                                        </section>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </section>

                    <section class="box found-card" aria-labelledby="found-title">
                        <div class="section-heading">
                            <div>
                                <p class="eyebrow">Your finds</p>
                                <h2 class="title is-4" id="found-title">Trip log</h2>
                            </div>
                        </div>
                        <?php if ($playerEntries === []): ?>
                            <p class="muted-copy">Your first find is waiting out there.</p>
                        <?php else: ?>
                            <ul class="entry-list">
                                <?php foreach ($playerEntries as $entry): ?>
                                    <li>
                                        <?php $entryTime = new DateTimeImmutable($entry['created_at']); ?>
                                        <?php if ($entry['entry_type'] === 'state'): ?>
                                            <?php $stateDetails = $entryStateDetails[$entry['id']]; ?>
                                            <details class="trip-entry-details">
                                                <summary>
                                                    <span class="entry-label">
                                                        <span class="entry-icon state-icon" aria-hidden="true">✦</span>
                                                        <span class="entry-state-link"><?= $escape($stateDetails['state_name']) ?> state plate</span>
                                                    </span>
                                                    <time class="entry-time"
                                                        datetime="<?= $escape($entryTime->format(DateTimeInterface::ATOM)) ?>"
                                                        title="<?= $escape($entryTime->format('M j, Y g:i a')) ?>">
                                                        Seen <?= $escape($formatTimeAgo($entry['created_at'])) ?>
                                                    </time>
                                                </summary>
                                                <dl class="state-entry-info">
                                                    <div><dt>State capital:</dt><dd><?= $escape($stateDetails['capital_name']) ?></dd></div>
                                                    <div><dt>State connections:</dt><dd><?= $stateDetails['state_connections'] ?> points</dd></div>
                                                    <div><dt>Capital miles:</dt><dd><?= number_format($stateDetails['capital_miles']) ?> miles (<?= number_format($stateDetails['capital_miles']) ?> points)</dd></div>
                                                </dl>
                                            </details>
                                        <?php else: ?>
                                            <div class="entry-main">
                                                <span class="entry-label">
                                                <span class="entry-icon bonus-icon" aria-hidden="true">★</span>
                                                <?php
                                                $bonusName = $entry['bonus_code'];
                                                foreach ($activeBonuses as $bonus) {
                                                    if ($bonus['bonus_code'] === $entry['bonus_code']) {
                                                        $bonusName = $bonus['bonus_name'];
                                                        break;
                                                    }
                                                }
                                                ?>
                                                <?= $escape($bonusName) ?> bonus
                                                </span>
                                                <time class="entry-time"
                                                    datetime="<?= $escape($entryTime->format(DateTimeInterface::ATOM)) ?>"
                                                    title="<?= $escape($entryTime->format('M j, Y g:i a')) ?>">
                                                    Seen <?= $escape($formatTimeAgo($entry['created_at'])) ?>
                                                </time>
                                            </div>
                                        <?php endif; ?>
                                        <?php if ($game['status'] === 'active'): ?>
                                            <form method="post" action="<?= $scriptPath ?>">
                                                <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['player_csrf_token']) ?>">
                                                <input type="hidden" name="action" value="remove_entry">
                                                <input type="hidden" name="entry_id" value="<?= $entry['id'] ?>">
                                                <button class="button is-small is-ghost remove-button" type="submit" aria-label="Remove entry">
                                                    Remove
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </section>
                </div>
            </div>

            <?php if (!empty($_SESSION['confirm_leave'])): ?>
                <section class="box leave-confirm" aria-labelledby="leave-confirm-title">
                    <p class="eyebrow">One last check</p>
                    <h2 class="title is-5" id="leave-confirm-title">Are you sure you want to leave?</h2>
                    <p class="muted-copy">Your trip entries will stay saved. This device will return to the join page.</p>
                    <div class="leave-actions">
                        <form method="post" action="<?= $scriptPath ?>">
                            <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['player_csrf_token']) ?>">
                            <input type="hidden" name="action" value="cancel_leave">
                            <button class="button is-light is-rounded" type="submit">Stay in game</button>
                        </form>
                        <form method="post" action="<?= $scriptPath ?>">
                            <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['player_csrf_token']) ?>">
                            <input type="hidden" name="action" value="confirm_leave">
                            <button class="button is-danger is-light is-rounded" type="submit">Yes, leave</button>
                        </form>
                    </div>
                </section>
            <?php else: ?>
                <form class="leave-form" method="post" action="<?= $scriptPath ?>">
                    <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['player_csrf_token']) ?>">
                    <input type="hidden" name="action" value="ask_leave">
                    <button class="button is-text" type="submit">Leave this game</button>
                </form>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</main>
</body>
</html>
