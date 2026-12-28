<?php

declare(strict_types=1);

use PlateGame\Database;
use PlateGame\Game;
use PlateGame\Player;
use PlateGame\States;

$secureCookie = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => $secureCookie,
]);
session_start();

if (!isset($_SESSION['admin_csrf_token'])) {
    $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
}

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$config = require dirname(__DIR__) . '/autoload.php';
$playerPageUrl = rtrim((string) ($config['app']['base_url'] ?? ''), '/');
$database = new Database($config['database']);
$games = new Game($database);
$players = new Player($database, new States($database));
$game = $_SESSION['admin_started_game'] ?? null;
unset($_SESSION['admin_started_game']);
$gameName = '';
$error = null;
$notice = $_SESSION['admin_notice'] ?? null;
unset($_SESSION['admin_notice']);
$pinReset = $_SESSION['admin_pin_reset'] ?? null;
unset($_SESSION['admin_pin_reset']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = (string) ($_POST['csrf_token'] ?? '');

    if (!hash_equals($_SESSION['admin_csrf_token'], $submittedToken)) {
        http_response_code(400);
        $error = 'This form expired. Please try again.';
    } else {
        try {
            $action = (string) ($_POST['action'] ?? '');
            if ($action === 'start_game') {
                $gameName = trim((string) ($_POST['game_name'] ?? ''));
                $game = $games->start($gameName);
                $_SESSION['admin_started_game'] = $game;
                $_SESSION['admin_notice'] = 'Game started. Share the code with your players.';
            } elseif ($action === 'finish_game') {
                $gameCode = strtoupper(trim((string) ($_POST['game_code'] ?? '')));
                if (!$games->finish($gameCode)) {
                    throw new InvalidArgumentException('That game is not active or could not be found.');
                }
                $_SESSION['admin_notice'] = "Game {$gameCode} has ended.";
            } elseif ($action === 'reset_player_pin') {
                $playerId = (int) ($_POST['player_id'] ?? 0);
                $playerToReset = $players->findById($playerId);
                if ($playerToReset === null) {
                    throw new InvalidArgumentException('That player could not be found.');
                }
                $_SESSION['admin_pin_reset'] = [
                    'nickname' => $playerToReset['nickname'],
                    'pin' => $players->resetPin($playerId),
                ];
            } else {
                throw new InvalidArgumentException('That admin action is not available.');
            }

            $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
            header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?') . '?status=active', true, 303);
            exit;
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
        } catch (Throwable) {
            $error = 'The request could not be completed. Please check the database connection and try again.';
        }
    }
}

$statusFilter = (string) ($_GET['status'] ?? 'all');
if (!in_array($statusFilter, ['all', 'active', 'finished'], true)) {
    $statusFilter = 'all';
}
$gameList = $games->getGames($statusFilter === 'all' ? null : $statusFilter);
$filterLabels = ['all' => 'All games', 'active' => 'Active', 'finished' => 'Inactive'];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title>Start a Game · License Plate Game</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bulma@1.0.4/css/bulma.min.css">
    <link rel="stylesheet" href="admin.css">
</head>
<body>
<main class="section admin-shell">
    <div class="container admin-container">
        <header class="brand-row">
            <span class="brand-mark" aria-hidden="true">✦</span>
            <span>License Plate Game</span>
            <span class="tag is-rounded admin-tag">Admin</span>
        </header>

        <section class="box start-card" aria-labelledby="page-title">
            <p class="eyebrow">Road trip control desk</p>
            <h1 class="title is-2" id="page-title">Start a game</h1>
            <p class="intro">Give your trip a name, then share its join code with the crew.</p>

            <?php if ($error !== null): ?>
                <div class="notification is-danger is-light" role="alert">
                    <?= $escape($error) ?>
                </div>
            <?php endif; ?>
            <?php if (is_string($notice)): ?>
                <div class="notification is-success is-light" role="status">
                    <?= $escape($notice) ?>
                </div>
            <?php endif; ?>
            <?php if (is_array($pinReset)): ?>
                <div class="notification is-warning is-light pin-reset-notice" role="status">
                    <strong>New PIN for <?= $escape($pinReset['nickname']) ?>:</strong>
                    <code><?= $escape($pinReset['pin']) ?></code>
                    <p>Share this PIN with the player now. It is shown only once.</p>
                </div>
            <?php endif; ?>

            <?php if (is_array($game)): ?>
                <div class="game-result" aria-live="polite">
                    <p class="result-label">Your game is ready</p>
                    <h2 class="title is-4 result-name"><?= $escape($game['game_name']) ?></h2>
                    <p class="code-label">Share this five-letter code</p>
                    <p class="game-code" aria-label="Game code <?= $escape($game['game_code']) ?>">
                        <?= $escape($game['game_code']) ?>
                    </p>
                    <p class="help result-help">Players can use this code to join the game.</p>
                    <div class="field share-link-field">
                        <label class="label" for="new-game-link">Player link</label>
                        <div class="control">
                            <input class="input" id="new-game-link" type="url" readonly
                                value="<?= $escape($playerPageUrl . '?new_game=' . rawurlencode($game['game_code'])) ?>">
                        </div>
                        <p class="help result-help">Select and copy this link to share it.</p>
                    </div>
                    <a class="button is-link is-light is-rounded" href="<?= $escape($playerPageUrl . '/results.php?code=' . rawurlencode($game['game_code'])) ?>">
                        View public results
                    </a>
                </div>
            <?php endif; ?>

            <form method="post" action="">
                <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['admin_csrf_token']) ?>">
                <input type="hidden" name="action" value="start_game">
                <div class="field">
                    <label class="label" for="game_name">Game name</label>
                    <div class="control">
                        <input
                            class="input is-medium"
                            id="game_name"
                            name="game_name"
                            type="text"
                            maxlength="64"
                            autocomplete="off"
                            placeholder="The great westward adventure"
                            value="<?= $escape($gameName) ?>"
                            required
                        >
                    </div>
                    <p class="help">Up to 64 characters.</p>
                </div>

                <div class="field action-field">
                    <div class="control">
                        <button class="button is-primary is-medium is-fullwidth" type="submit">
                            Start game <span aria-hidden="true">↗</span>
                        </button>
                    </div>
                </div>
            </form>
        </section>

        <section class="box games-card" aria-labelledby="games-title">
            <div class="games-heading">
                <div>
                    <p class="eyebrow">Game shelf</p>
                    <h2 class="title is-4" id="games-title">Your games</h2>
                </div>
                <span class="tag is-rounded games-count"><?= count($gameList) ?> shown</span>
            </div>

            <nav class="filter-tabs" aria-label="Filter games">
                <?php foreach ($filterLabels as $filter => $label): ?>
                    <a class="filter-tab <?= $statusFilter === $filter ? 'is-selected' : '' ?>"
                        href="?status=<?= $escape($filter) ?>" <?= $statusFilter === $filter ? 'aria-current="page"' : '' ?>>
                        <?= $escape($label) ?>
                    </a>
                <?php endforeach; ?>
            </nav>

            <?php if ($gameList === []): ?>
                <p class="empty-games">No <?= $statusFilter === 'all' ? '' : $escape($filterLabels[$statusFilter] . ' ') ?>games yet.</p>
            <?php else: ?>
                <div class="game-list">
                    <?php foreach ($gameList as $listedGame): ?>
                        <article class="game-row">
                            <div class="game-row-main">
                                <div class="game-row-title">
                                    <h3><?= $escape($listedGame['game_name']) ?></h3>
                                    <span class="tag is-rounded <?= $listedGame['status'] === 'active' ? 'status-active' : 'status-finished' ?>">
                                        <?= $listedGame['status'] === 'active' ? 'Active' : 'Inactive' ?>
                                    </span>
                                </div>
                                <p class="game-row-code">Join code <strong><?= $escape($listedGame['game_code']) ?></strong></p>
                                <p class="game-row-date">
                                    Started <time datetime="<?= $escape((new DateTimeImmutable($listedGame['created_at']))->format(DateTimeInterface::ATOM)) ?>">
                                        <?= $escape((new DateTimeImmutable($listedGame['created_at']))->format('M j, Y g:i a')) ?>
                                    </time>
                                    <?php if ($listedGame['finished_at'] !== null): ?>
                                        <span aria-hidden="true"> · </span>Ended <?= $escape((new DateTimeImmutable($listedGame['finished_at']))->format('M j, Y g:i a')) ?>
                                    <?php endif; ?>
                                </p>
                                <?php if ($listedGame['status'] === 'active'): ?>
                                    <div class="field game-row-share">
                                        <label class="label" for="share-<?= $listedGame['id'] ?>">Player link</label>
                                        <div class="control">
                                            <input class="input is-small" id="share-<?= $listedGame['id'] ?>" type="url" readonly
                                                value="<?= $escape($playerPageUrl . '?new_game=' . rawurlencode($listedGame['game_code'])) ?>">
                                        </div>
                                    </div>
                                <?php endif; ?>
                                <a class="game-results-link" href="<?= $escape($playerPageUrl . '/results.php?code=' . rawurlencode($listedGame['game_code'])) ?>">
                                    View public results
                                </a>
                                <?php $gamePlayers = $players->getForGame($listedGame['id']); ?>
                                <div class="admin-player-list">
                                    <h4>Players <span>(<?= count($gamePlayers) ?>)</span></h4>
                                    <?php if ($gamePlayers === []): ?>
                                        <p class="admin-no-players">No one has joined yet.</p>
                                    <?php else: ?>
                                        <?php foreach ($gamePlayers as $gamePlayer): ?>
                                            <div class="admin-player-row">
                                                <span>
                                                    <strong><?= $escape($gamePlayer['nickname']) ?></strong>
                                                    <small><?= $escape($gamePlayer['home_state']) ?></small>
                                                </span>
                                                <?php if ($listedGame['status'] === 'active'): ?>
                                                    <form method="post" action="">
                                                        <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['admin_csrf_token']) ?>">
                                                        <input type="hidden" name="action" value="reset_player_pin">
                                                        <input type="hidden" name="player_id" value="<?= $gamePlayer['id'] ?>">
                                                        <button class="button is-small is-warning is-light is-rounded" type="submit">
                                                            Issue new PIN
                                                        </button>
                                                    </form>
                                                <?php endif; ?>
                                            </div>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php if ($listedGame['status'] === 'active'): ?>
                                <form class="end-game-form" method="post" action="">
                                    <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['admin_csrf_token']) ?>">
                                    <input type="hidden" name="action" value="finish_game">
                                    <input type="hidden" name="game_code" value="<?= $escape($listedGame['game_code']) ?>">
                                    <button class="button is-danger is-light is-rounded" type="submit">End game</button>
                                </form>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <p class="footer-note">Pack snacks. Spot plates. Keep score.</p>
    </div>
</main>
</body>
</html>
