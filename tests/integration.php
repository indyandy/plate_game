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

$config = require dirname(__DIR__) . '/autoload.php';
$database = new Database($config['database']);
$pdo = $database->getConnection();

$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$expectException = static function (callable $callback, string $message): void {
    try {
        $callback();
    } catch (InvalidArgumentException) {
        return;
    }

    throw new RuntimeException($message);
};

$pdo->beginTransaction();
try {
    $states = new States($database);
    $check(count($states->getAll()) === 50, 'Expected 50 state-capital records.');
    $check($states->getDistanceInStates('IN', 'OH') === 1, 'IN to OH should be one state step.');
    $check($states->getDistanceInStates('IN', 'TN') === 2, 'IN to TN should be two state steps.');
    $check($states->getDistanceInStates('IN', 'FL') === 4, 'IN to FL should be four state steps.');
    $check($states->getCapitalDistanceMiles('IN', 'FL') === 653, 'IN to FL capital distance should be 653 miles.');

    $scoring = new Scoring($states, $database);
    $scores = $scoring->calculateScores('IN', ['IL', 'IL', 'TN'], ['CANADIAN', 'CANADIAN']);
    $check($scores['state_count_points'] === 2, 'Repeated state codes should count once.');
    $check($scores['adjacent_state_points'] === 3, 'Expected adjacency points for IL and TN.');
    $check($scores['bonus_points'] === 50, 'Repeated Canadian bonus codes should count twice.');
    $check(!array_key_exists('total_points', $scores), 'Scores should remain separate without a combined total.');

    $game = new Game($database);
    $players = new Player($database, $states);
    $entries = new PlateEntries($database, $states);
    $gameService = new GameService($game, $players, $entries, $scoring);

    $started = $gameService->startGame('Integration Test Game');
    $check(preg_match('/^[A-Z]{5}$/', $started['game_code']) === 1, 'Game code should contain five uppercase letters.');
    $check($game->findActiveByCode(strtolower($started['game_code'])) !== null, 'Case-insensitive active game lookup failed.');
    $check(count($game->getActiveGames()) > 0, 'Active game listing did not include the new game.');
    $check(count($game->getGames()) > 0, 'Unfiltered game listing did not include the new game.');

    $first = $gameService->joinGame($started['game_code'], 'Alice', 'IN', '1234');
    $second = $gameService->joinGame($started['game_code'], 'Bob', 'TX', '5678');
    $third = $gameService->joinGame($started['game_code'], 'Cara', 'CA', '0000');
    $check($first['player']['home_state'] === 'IN', 'Player home state was not normalized.');
    $check(!$first['rejoined'], 'A new player should not be marked as rejoined.');
    $check(!array_key_exists('pin_hash', $first['player']), 'Player details must not expose the PIN hash.');
    $check($players->findByNickname($started['id'], 'Alice') !== null, 'Player nickname lookup failed.');
    $check(count($players->getForGame($started['id'])) === 3, 'Game player listing should return three players.');

    $rejoinedAlice = $gameService->joinGame($started['game_code'], 'Alice', null, '1234');
    $check($rejoinedAlice['rejoined'] && $rejoinedAlice['player']['id'] === $first['player']['id'], 'Correct PIN should restore the existing player.');
    $expectException(
        static fn () => $gameService->joinGame($started['game_code'], 'Alice', null, '9999'),
        'Incorrect PIN should be rejected.'
    );
    $expectException(
        static fn () => $gameService->joinGame($started['game_code'], 'Bad State', 'ZZ', '2468'),
        'Unknown home state should be rejected.'
    );

    for ($attempt = 0; $attempt < 4; $attempt++) {
        $expectException(
            static fn () => $gameService->joinGame($started['game_code'], 'Alice', null, '9999'),
            'Incorrect PIN attempt should be rejected.'
        );
    }
    $expectException(
        static fn () => $gameService->joinGame($started['game_code'], 'Alice', null, '1234'),
        'Player should be temporarily locked after five incorrect PIN attempts.'
    );
    $temporaryPin = $players->resetPin($first['player']['id']);
    $check(preg_match('/^[0-9]{4}$/', $temporaryPin) === 1, 'Admin PIN reset should issue four digits.');
    $resetRejoin = $gameService->joinGame($started['game_code'], 'Alice', null, $temporaryPin);
    $check($resetRejoin['rejoined'] && $resetRejoin['player']['id'] === $first['player']['id'], 'Reset PIN should restore the existing player.');

    $stateEntry = $gameService->selectState($first['player']['id'], 'il');
    $check($stateEntry['state_abbrev'] === 'IL', 'State selection was not normalized.');
    $expectException(
        static fn () => $gameService->selectState($first['player']['id'], 'IL'),
        'Duplicate state selection should be rejected.'
    );
    $gameService->selectState($first['player']['id'], 'TN');
    $gameService->selectState($first['player']['id'], 'OH');
    $gameService->selectState($second['player']['id'], 'CA');
    $gameService->selectState($second['player']['id'], 'AZ');

    $bonusOne = $gameService->recordBonus($first['player']['id'], 'FARMING');
    $gameService->recordBonus($first['player']['id'], 'FARMING');
    $bonusThree = $gameService->recordBonus($first['player']['id'], 'FARMING');
    $check($entries->getStateCodesForPlayer($first['player']['id']) === ['IL', 'OH', 'TN'], 'State entry list is incorrect.');
    $check(count($entries->getBonusCodesForPlayer($first['player']['id'])) === 3, 'Repeated bonus entries should be retained.');
    $check($gameService->removeEntry($first['player']['id'], $bonusOne['id']), 'Entry removal failed.');
    $check(!$gameService->removeEntry($first['player']['id'], $bonusThree['id'] + 1000000), 'Missing entry should not be removed.');

    $playerScores = $gameService->getPlayerScores($first['player']['id']);
    $check($playerScores !== null, 'Player score lookup failed.');
    $check($playerScores['state_count_points'] === 3, 'Player should receive one state-count point per distinct state.');
    $check($playerScores['adjacent_state_points'] === 4, 'State-step points should remain separate.');
    $check($playerScores['bonus_points'] === 30, 'Two remaining farming bonuses should be worth 30 points.');

    $leaderboard = new Leaderboard($game, $players, $entries, $scoring);
    $board = $leaderboard->getForGameCode($started['game_code']);
    $check($board !== null && count($board['rankings']['state_count_points']) === 3, 'Each category leaderboard should contain all three players.');
    $check($board['rankings']['state_count_points'][0]['player_id'] === $first['player']['id'], 'Alice should lead states found.');
    $check($board['rankings']['adjacent_state_points'][0]['player_id'] === $second['player']['id'], 'Bob should lead state steps.');
    $check($board['rankings']['capital_distance_points'][0]['player_id'] === $second['player']['id'], 'Bob should lead capital miles.');
    $check($board['rankings']['bonus_points'][0]['player_id'] === $first['player']['id'], 'Alice should lead bonus points.');
    $check(
        $board['rankings']['bonus_points'][1]['rank'] === 2 && $board['rankings']['bonus_points'][2]['rank'] === 2,
        'Players with the same bonus points should share rank two.'
    );
    $standing = $leaderboard->getPlayerStanding($started['id'], $second['player']['id']);
    $check(
        $standing !== null
            && $standing['ranks']['state_count_points'] === 2
            && $standing['ranks']['capital_distance_points'] === 1,
        'Player standing should include independent category ranks.'
    );

    $check($gameService->finishGame($started['game_code']), 'Game should finish successfully.');
    $check(!$gameService->finishGame($started['game_code']), 'Finishing an already finished game should return false.');
    $check($game->findActiveByCode($started['game_code']) === null, 'Finished game should not be active.');
    $check($game->findByCode($started['game_code'])['status'] === 'finished', 'Finished game should remain findable.');
    $check(
        $game->getGames('finished')[0]['game_code'] === $started['game_code'],
        'Finished game filter should include the ended game.'
    );
    $expectException(
        static fn () => $gameService->joinGame($started['game_code'], 'New Player', 'NY', '1357'),
        'Joining a finished game should be rejected.'
    );
    $expectException(
        static fn () => $gameService->selectState($second['player']['id'], 'NY'),
        'Recording a state after game finish should be rejected.'
    );

    echo "Integration checks passed.\n";
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}
