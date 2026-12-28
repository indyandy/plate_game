<?php

declare(strict_types=1);

namespace PlateGame;

use InvalidArgumentException;
use PDO;
use PDOException;

/** Registers and looks up players within a game. */
final class Player
{
    public function __construct(
        private readonly Database $database,
        private readonly States $states
    ) {
    }

    /** @return array{id:int, game_id:int, nickname:string, home_state:string, created_at:string} */
    public function register(int $gameId, string $nickname, string $homeState): array
    {
        if ($gameId < 1) {
            throw new InvalidArgumentException('A valid game ID is required.');
        }

        $nickname = trim($nickname);
        if (preg_match('/^.{1,32}$/us', $nickname) !== 1) {
            throw new InvalidArgumentException('Nickname must contain between 1 and 32 characters.');
        }

        $state = $this->states->findByAbbreviation($homeState);
        if ($state === null) {
            throw new InvalidArgumentException('The home state abbreviation is not recognized.');
        }

        $connection = $this->database->getConnection();
        $activeGame = $connection->prepare(
            "SELECT id FROM games WHERE id = :game_id AND status = 'active'"
        );
        $activeGame->execute(['game_id' => $gameId]);
        if ($activeGame->fetchColumn() === false) {
            throw new InvalidArgumentException('The game was not found or is no longer active.');
        }

        $insert = $connection->prepare(
            'INSERT INTO players (game_id, nickname, home_state)
             VALUES (:game_id, :nickname, :home_state)'
        );

        try {
            $insert->execute([
                'game_id' => $gameId,
                'nickname' => $nickname,
                'home_state' => $state['state_abbrev'],
            ]);
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000' && (int) ($exception->errorInfo[1] ?? 0) === 1062) {
                throw new InvalidArgumentException('That nickname is already in use for this game.', 0, $exception);
            }
            throw $exception;
        }

        $player = $this->findById((int) $connection->lastInsertId());
        if ($player === null) {
            throw new InvalidArgumentException('The player could not be loaded after registration.');
        }

        return $player;
    }

    /** @return array{id:int, game_id:int, nickname:string, home_state:string, created_at:string}|null */
    public function findById(int $playerId): ?array
    {
        if ($playerId < 1) {
            return null;
        }

        $statement = $this->database->getConnection()->prepare(
            'SELECT id, game_id, nickname, home_state, created_at
             FROM players WHERE id = :player_id'
        );
        $statement->execute(['player_id' => $playerId]);
        $player = $statement->fetch(PDO::FETCH_ASSOC);

        return $player === false ? null : $this->formatPlayer($player);
    }

    /** @return array{id:int, game_id:int, nickname:string, home_state:string, created_at:string}|null */
    public function findByNickname(int $gameId, string $nickname): ?array
    {
        $nickname = trim($nickname);
        if ($gameId < 1 || preg_match('/^.{1,32}$/us', $nickname) !== 1) {
            return null;
        }

        $statement = $this->database->getConnection()->prepare(
            'SELECT id, game_id, nickname, home_state, created_at
             FROM players WHERE game_id = :game_id AND nickname = :nickname'
        );
        $statement->execute(['game_id' => $gameId, 'nickname' => $nickname]);
        $player = $statement->fetch(PDO::FETCH_ASSOC);

        return $player === false ? null : $this->formatPlayer($player);
    }

    /** @return list<array{id:int, game_id:int, nickname:string, home_state:string, created_at:string}> */
    public function getForGame(int $gameId): array
    {
        if ($gameId < 1) {
            return [];
        }

        $statement = $this->database->getConnection()->prepare(
            'SELECT id, game_id, nickname, home_state, created_at
             FROM players WHERE game_id = :game_id ORDER BY nickname'
        );
        $statement->execute(['game_id' => $gameId]);

        return array_map(
            fn (array $player): array => $this->formatPlayer($player),
            $statement->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    /** @param array<string, mixed> $player @return array{id:int, game_id:int, nickname:string, home_state:string, created_at:string} */
    private function formatPlayer(array $player): array
    {
        return [
            'id' => (int) $player['id'],
            'game_id' => (int) $player['game_id'],
            'nickname' => $player['nickname'],
            'home_state' => $player['home_state'],
            'created_at' => $player['created_at'],
        ];
    }
}
