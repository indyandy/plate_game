<?php

declare(strict_types=1);

namespace PlateGame;

use InvalidArgumentException;
use PDO;
use PDOException;

/** Records state selections and repeatable bonus plate categories for players. */
final class PlateEntries
{
    public function __construct(
        private readonly Database $database,
        private readonly States $states
    ) {
    }

    /** @return array{id:int, player_id:int, entry_type:string, state_abbrev:?string, bonus_code:?string, created_at:string} */
    public function recordState(int $playerId, string $stateCode): array
    {
        $this->requireActivePlayer($playerId);
        $state = $this->states->findByAbbreviation($stateCode);
        if ($state === null) {
            throw new InvalidArgumentException('The state abbreviation is not recognized.');
        }

        try {
            return $this->insertEntry($playerId, 'state', $state['state_abbrev'], null);
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000' && (int) ($exception->errorInfo[1] ?? 0) === 1062) {
                throw new InvalidArgumentException('This state has already been recorded for the player.', 0, $exception);
            }
            throw $exception;
        }
    }

    /** @return array{id:int, player_id:int, entry_type:string, state_abbrev:?string, bonus_code:?string, created_at:string} */
    public function recordBonus(int $playerId, string $bonusCode): array
    {
        $this->requireActivePlayer($playerId);
        $bonusCode = strtoupper(trim($bonusCode));

        $bonusCheck = $this->database->getConnection()->prepare(
            'SELECT bonus_code FROM bonus_points
             WHERE bonus_code = :bonus_code AND is_active = 1'
        );
        $bonusCheck->execute(['bonus_code' => $bonusCode]);
        $activeBonusCode = $bonusCheck->fetchColumn();
        if ($activeBonusCode === false) {
            throw new InvalidArgumentException('The bonus category is not recognized or is inactive.');
        }

        return $this->insertEntry($playerId, 'bonus', null, $activeBonusCode);
    }

    /** @return list<array{id:int, player_id:int, entry_type:string, state_abbrev:?string, bonus_code:?string, created_at:string}> */
    public function getForPlayer(int $playerId): array
    {
        if ($playerId < 1) {
            return [];
        }

        $statement = $this->database->getConnection()->prepare(
            'SELECT id, player_id, entry_type, state_abbrev, bonus_code, created_at
             FROM plate_entries WHERE player_id = :player_id ORDER BY created_at, id'
        );
        $statement->execute(['player_id' => $playerId]);

        return array_map(
            fn (array $entry): array => $this->formatEntry($entry),
            $statement->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    /** @return list<string> Distinct state abbreviations selected by this player. */
    public function getStateCodesForPlayer(int $playerId): array
    {
        if ($playerId < 1) {
            return [];
        }

        $statement = $this->database->getConnection()->prepare(
            "SELECT state_abbrev FROM plate_entries
             WHERE player_id = :player_id AND entry_type = 'state'
             ORDER BY state_abbrev"
        );
        $statement->execute(['player_id' => $playerId]);

        return $statement->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return list<string> Bonus codes with repeats preserved. */
    public function getBonusCodesForPlayer(int $playerId): array
    {
        if ($playerId < 1) {
            return [];
        }

        $statement = $this->database->getConnection()->prepare(
            "SELECT bonus_code FROM plate_entries
             WHERE player_id = :player_id AND entry_type = 'bonus'
             ORDER BY created_at, id"
        );
        $statement->execute(['player_id' => $playerId]);

        return $statement->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Remove one of this player's entries while their game is active. */
    public function remove(int $entryId, int $playerId): bool
    {
        if ($entryId < 1) {
            return false;
        }
        $this->requireActivePlayer($playerId);

        $statement = $this->database->getConnection()->prepare(
            'DELETE FROM plate_entries WHERE id = :entry_id AND player_id = :player_id'
        );
        $statement->execute(['entry_id' => $entryId, 'player_id' => $playerId]);

        return $statement->rowCount() > 0;
    }

    private function requireActivePlayer(int $playerId): void
    {
        if ($playerId < 1) {
            throw new InvalidArgumentException('A valid player ID is required.');
        }

        $statement = $this->database->getConnection()->prepare(
            "SELECT p.id FROM players p
             INNER JOIN games g ON g.id = p.game_id
             WHERE p.id = :player_id AND g.status = 'active'"
        );
        $statement->execute(['player_id' => $playerId]);
        if ($statement->fetchColumn() === false) {
            throw new InvalidArgumentException('The player was not found or their game is no longer active.');
        }
    }

    /** @return array{id:int, player_id:int, entry_type:string, state_abbrev:?string, bonus_code:?string, created_at:string} */
    private function insertEntry(int $playerId, string $type, ?string $stateCode, ?string $bonusCode): array
    {
        $statement = $this->database->getConnection()->prepare(
            'INSERT INTO plate_entries (player_id, entry_type, state_abbrev, bonus_code)
             VALUES (:player_id, :entry_type, :state_abbrev, :bonus_code)'
        );
        $statement->execute([
            'player_id' => $playerId,
            'entry_type' => $type,
            'state_abbrev' => $stateCode,
            'bonus_code' => $bonusCode,
        ]);

        $select = $this->database->getConnection()->prepare(
            'SELECT id, player_id, entry_type, state_abbrev, bonus_code, created_at
             FROM plate_entries WHERE id = :entry_id'
        );
        $select->execute(['entry_id' => (int) $this->database->getConnection()->lastInsertId()]);
        $entry = $select->fetch(PDO::FETCH_ASSOC);
        if ($entry === false) {
            throw new InvalidArgumentException('The plate entry could not be loaded after saving.');
        }

        return $this->formatEntry($entry);
    }

    /** @param array<string, mixed> $entry @return array{id:int, player_id:int, entry_type:string, state_abbrev:?string, bonus_code:?string, created_at:string} */
    private function formatEntry(array $entry): array
    {
        return [
            'id' => (int) $entry['id'],
            'player_id' => (int) $entry['player_id'],
            'entry_type' => $entry['entry_type'],
            'state_abbrev' => $entry['state_abbrev'],
            'bonus_code' => $entry['bonus_code'],
            'created_at' => $entry['created_at'],
        ];
    }
}
