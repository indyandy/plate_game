<?php

declare(strict_types=1);

use PlateGame\Database;
use PlateGame\Game;
use PlateGame\Leaderboard;
use PlateGame\PlateEntries;
use PlateGame\Player;
use PlateGame\Scoring;
use PlateGame\States;

$config = require dirname(__DIR__) . '/autoload.php';
$database = new Database($config['database']);
$states = new States($database);
$games = new Game($database);
$players = new Player($database, $states);
$entries = new PlateEntries($database, $states);
$scoring = new Scoring($states, $database);
$leaderboard = new Leaderboard($games, $players, $entries, $scoring);

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$codeInput = $_GET['code'] ?? '';
$code = is_string($codeInput) ? strtoupper(trim($codeInput)) : '';
$result = $code !== '' ? $leaderboard->getForGameCode($code) : null;
$scoreLabels = [
    'state_count_points' => 'States found',
    'adjacent_state_points' => 'State connections',
    'capital_distance_points' => 'Capital miles',
    'bonus_points' => 'Bonus points',
];

if ($code !== '' && $result === null) {
    http_response_code(404);
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title><?= $result !== null ? $escape($result['game']['game_name']) . ' · Results' : 'Game Results · License Plate Game' ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bulma@1.0.4/css/bulma.min.css">
    <link rel="stylesheet" href="player.css">
</head>
<body>
<main class="section player-shell">
    <div class="container player-container">
        <header class="brand-row">
            <span class="brand-mark" aria-hidden="true">✦</span>
            <span>License Plate Game</span>
            <?php if ($result !== null): ?>
                <span class="tag is-rounded trip-tag"><?= $result['game']['status'] === 'active' ? 'Current standings' : 'Final results' ?></span>
            <?php endif; ?>
        </header>

        <?php if ($result === null): ?>
            <section class="box join-card" aria-labelledby="page-title">
                <p class="eyebrow">Check the crew standings</p>
                <h1 class="title is-2" id="page-title">Game results</h1>
                <?php if ($code !== ''): ?>
                    <div class="notification is-warning is-light" role="alert">We couldn’t find an active or finished game with that code.</div>
                <?php else: ?>
                    <p class="intro">Enter a game code to see the current or final results.</p>
                <?php endif; ?>
                <form method="get" action="results.php">
                    <div class="field">
                        <label class="label" for="code">Five-letter game code</label>
                        <div class="control">
                            <input class="input is-medium code-input" id="code" name="code" type="text"
                                minlength="5" maxlength="5" pattern="[A-Za-z]{5}" autocomplete="off"
                                autocapitalize="characters" value="<?= $escape($code) ?>" required>
                        </div>
                    </div>
                    <button class="button is-primary is-medium is-fullwidth" type="submit">See results</button>
                </form>
            </section>
        <?php else: ?>
            <section class="results-heading">
                <div>
                    <p class="eyebrow"><?= $result['game']['status'] === 'active' ? 'Current standings' : 'Final results' ?></p>
                    <h1 class="title is-2"><?= $escape($result['game']['game_name']) ?></h1>
                    <p class="player-greeting">Game code <strong><?= $escape($result['game']['game_code']) ?></strong></p>
                </div>
                <?php if ($result['game']['status'] === 'active'): ?>
                    <a class="button is-primary is-rounded" href="./?new_game=<?= rawurlencode($result['game']['game_code']) ?>">Join this game</a>
                <?php endif; ?>
            </section>

            <?php if ($result['rankings']['state_count_points'] === []): ?>
                <section class="box results-card">
                    <p class="muted-copy">No players have joined this game yet.</p>
                </section>
            <?php else: ?>
                <div class="columns is-multiline results-boards">
                    <?php foreach ($scoreLabels as $category => $label): ?>
                        <div class="column is-6">
                            <section class="box results-card" aria-labelledby="board-<?= $escape($category) ?>">
                                <div class="results-board-heading">
                                    <div>
                                        <p class="eyebrow">Independent ranking</p>
                                        <h2 class="title is-4" id="board-<?= $escape($category) ?>"><?= $escape($label) ?></h2>
                                    </div>
                                    <span class="tag is-rounded player-count"><?= count($result['rankings'][$category]) ?> players</span>
                                </div>
                                <div class="table-container">
                                    <table class="table is-fullwidth leaderboard-table">
                                        <thead>
                                            <tr><th>Rank</th><th>Player</th><th class="has-text-right">Points</th></tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($result['rankings'][$category] as $ranking): ?>
                                                <tr>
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
        <?php endif; ?>
    </div>
</main>
</body>
</html>
