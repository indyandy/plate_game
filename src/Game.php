<?php

declare(strict_types=1);

namespace PlateGame;

use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;

/** Creates games and handles their lifecycle and code lookups. */
final class Game
{
    private const CODE_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    public function __construct(private readonly Database $database)
    {
    }

    /** @return array{id:int, game_code:string, game_name:string, status:string, created_at:string, finished_at:?string} */
    public function start(string $name): array
    {
        $name = trim($name);
        if (preg_match('/^.{1,64}$/us', $name) !== 1) {
            throw new InvalidArgumentException('Game name must contain between 1 and 64 characters.');
        }

        $connection = $this->database->getConnection();
        $insert = $connection->prepare(
            'INSERT INTO games (game_code, game_name) VALUES (:game_code, :game_name)'
        );

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $code = $this->generateCode();

            try {
                $insert->execute(['game_code' => $code, 'game_name' => $name]);
                $game = $this->findByCode($code);
                if ($game !== null) {
                    return $game;
                }
            } catch (PDOException $exception) {
                // Retry only for a collision on the unique game_code constraint.
                if ($exception->getCode() !== '23000' || (int) ($exception->errorInfo[1] ?? 0) !== 1062) {
                    throw $exception;
                }
            }
        }

        throw new RuntimeException('Could not generate a unique game code after several attempts.');
    }

    /** @return array{id:int, game_code:string, game_name:string, status:string, created_at:string, finished_at:?string}|null */
    public function findByCode(string $code): ?array
    {
        $code = $this->normalizeCode($code);
        if ($code === null) {
            return null;
        }

        $statement = $this->database->getConnection()->prepare(
            'SELECT id, game_code, game_name, status, created_at, finished_at
             FROM games WHERE game_code = :game_code'
        );
        $statement->execute(['game_code' => $code]);
        $game = $statement->fetch(PDO::FETCH_ASSOC);

        return $game === false ? null : $this->formatGame($game);
    }

    /** @return array{id:int, game_code:string, game_name:string, status:string, created_at:string, finished_at:?string}|null */
    public function findActiveByCode(string $code): ?array
    {
        $game = $this->findByCode($code);

        return $game !== null && $game['status'] === 'active' ? $game : null;
    }

    /** Mark an active game as finished; return false if it was not active or was not found. */
    public function finish(string $code): bool
    {
        $code = $this->normalizeCode($code);
        if ($code === null) {
            return false;
        }

        $statement = $this->database->getConnection()->prepare(
            "UPDATE games SET status = 'finished', finished_at = CURRENT_TIMESTAMP
             WHERE game_code = :game_code AND status = 'active'"
        );
        $statement->execute(['game_code' => $code]);

        return $statement->rowCount() > 0;
    }

    /** @return list<array{id:int, game_code:string, game_name:string, status:string, created_at:string, finished_at:?string}> */
    public function getActiveGames(): array
    {
        return $this->getGames('active');
    }

    /** @param 'active'|'finished'|null $status @return list<array{id:int, game_code:string, game_name:string, status:string, created_at:string, finished_at:?string}> */
    public function getGames(?string $status = null): array
    {
        if ($status !== null && !in_array($status, ['active', 'finished'], true)) {
            throw new InvalidArgumentException('Game status must be active, finished, or null for all games.');
        }

        $sql = 'SELECT id, game_code, game_name, status, created_at, finished_at FROM games';
        if ($status !== null) {
            $sql .= ' WHERE status = :status';
        }
        $sql .= ' ORDER BY created_at DESC, id DESC';

        $statement = $this->database->getConnection()->prepare($sql);
        if ($status !== null) {
            $statement->execute(['status' => $status]);
        } else {
            $statement->execute();
        }

        return array_map(
            fn (array $game): array => $this->formatGame($game),
            $statement->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    private function generateCode(): string
    {
        $code = '';
        $lastIndex = strlen(self::CODE_ALPHABET) - 1;
        for ($position = 0; $position < 5; $position++) {
            $code .= self::CODE_ALPHABET[random_int(0, $lastIndex)];
        }

        return $code;
    }

    private function normalizeCode(string $code): ?string
    {
        $code = strtoupper(trim($code));

        return preg_match('/^[A-Z]{5}$/', $code) === 1 ? $code : null;
    }

    /** @param array<string, mixed> $game @return array{id:int, game_code:string, game_name:string, status:string, created_at:string, finished_at:?string} */
    private function formatGame(array $game): array
    {
        return [
            'id' => (int) $game['id'],
            'game_code' => $game['game_code'],
            'game_name' => $game['game_name'],
            'status' => $game['status'],
            'created_at' => $game['created_at'],
            'finished_at' => $game['finished_at'],
        ];
    }
}
