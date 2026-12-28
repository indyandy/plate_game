<?php

declare(strict_types=1);

namespace PlateGame;

use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;

/** Registers and looks up players within a game. */
final class Player
{
    public function __construct(
        private readonly Database $database,
        private readonly States $states
    ) {
    }

    /** @return array{id:int, game_id:int, nickname:string, home_state:string, created_at:string} */
    public function register(int $gameId, string $nickname, string $homeState, string $pin): array
    {
        if ($gameId < 1) {
            throw new InvalidArgumentException('A valid game ID is required.');
        }

        $nickname = trim($nickname);
        if (preg_match('/^.{1,32}$/us', $nickname) !== 1) {
            throw new InvalidArgumentException('Nickname must contain between 1 and 32 characters.');
        }
        $this->validatePin($pin);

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
            'INSERT INTO players (game_id, nickname, home_state, pin_hash)
             VALUES (:game_id, :nickname, :home_state, :pin_hash)'
        );

        $pinHash = password_hash($pin, PASSWORD_DEFAULT);
        if ($pinHash === false) {
            throw new RuntimeException('Could not hash the player PIN.');
        }

        try {
            $insert->execute([
                'game_id' => $gameId,
                'nickname' => $nickname,
                'home_state' => $state['state_abbrev'],
                'pin_hash' => $pinHash,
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

    /** Authenticate a returning player. Returns null only when the game/nickname pair is new. */
    public function authenticateForGame(int $gameId, string $nickname, string $pin): ?array
    {
        if ($gameId < 1) {
            throw new InvalidArgumentException('A valid game ID is required.');
        }

        $nickname = trim($nickname);
        if (preg_match('/^.{1,32}$/us', $nickname) !== 1) {
            throw new InvalidArgumentException('Nickname must contain between 1 and 32 characters.');
        }
        $this->validatePin($pin);

        $connection = $this->database->getConnection();
        $statement = $connection->prepare(
            'SELECT id, game_id, nickname, home_state, created_at,
                    pin_hash, pin_failed_attempts, pin_locked_until
             FROM players WHERE game_id = :game_id AND nickname = :nickname'
        );
        $statement->execute(['game_id' => $gameId, 'nickname' => $nickname]);
        $player = $statement->fetch(PDO::FETCH_ASSOC);
        if ($player === false) {
            return null;
        }

        if ($player['pin_hash'] === null) {
            throw new InvalidArgumentException('This player needs a new PIN from the game admin.');
        }

        if ($player['pin_locked_until'] !== null) {
            $lockedUntil = new \DateTimeImmutable($player['pin_locked_until']);
            if ($lockedUntil > new \DateTimeImmutable()) {
                throw new InvalidArgumentException('Too many incorrect PINs. Please try again later.');
            }

            $resetLock = $connection->prepare(
                'UPDATE players SET pin_failed_attempts = 0, pin_locked_until = NULL WHERE id = :player_id'
            );
            $resetLock->execute(['player_id' => (int) $player['id']]);
        }

        if (!password_verify($pin, $player['pin_hash'])) {
            $failedAttempts = (int) $player['pin_failed_attempts'] + 1;
            if ($failedAttempts >= 5) {
                $recordFailure = $connection->prepare(
                    'UPDATE players SET pin_failed_attempts = 0,
                        pin_locked_until = DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 15 MINUTE)
                     WHERE id = :player_id'
                );
            } else {
                $recordFailure = $connection->prepare(
                    'UPDATE players SET pin_failed_attempts = :failed_attempts,
                        pin_locked_until = NULL WHERE id = :player_id'
                );
                $recordFailure->bindValue(':failed_attempts', $failedAttempts, PDO::PARAM_INT);
            }
            $recordFailure->bindValue(':player_id', (int) $player['id'], PDO::PARAM_INT);
            $recordFailure->execute();
            throw new InvalidArgumentException('That nickname and PIN did not match.');
        }

        $clearFailures = $connection->prepare(
            'UPDATE players SET pin_failed_attempts = 0, pin_locked_until = NULL WHERE id = :player_id'
        );
        $clearFailures->execute(['player_id' => (int) $player['id']]);

        return $this->formatPlayer($player);
    }

    /** Generate and store a new four-digit PIN; return it once for the admin to share. */
    public function resetPin(int $playerId): string
    {
        if ($playerId < 1) {
            throw new InvalidArgumentException('A valid player ID is required.');
        }

        $pin = str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
        $pinHash = password_hash($pin, PASSWORD_DEFAULT);
        if ($pinHash === false) {
            throw new RuntimeException('Could not hash the player PIN.');
        }

        $statement = $this->database->getConnection()->prepare(
            'UPDATE players SET pin_hash = :pin_hash, pin_failed_attempts = 0,
                pin_locked_until = NULL WHERE id = :player_id'
        );
        $statement->execute(['pin_hash' => $pinHash, 'player_id' => $playerId]);
        if ($statement->rowCount() === 0) {
            throw new InvalidArgumentException('Player was not found.');
        }

        return $pin;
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

    private function validatePin(string $pin): void
    {
        if (preg_match('/^[0-9]{4}$/D', $pin) !== 1) {
            throw new InvalidArgumentException('PIN must be exactly four digits.');
        }
    }
}
