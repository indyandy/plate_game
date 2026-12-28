<?php

declare(strict_types=1);

namespace PlateGame;

use InvalidArgumentException;

/** Coordinates game, player, entry, and scoring operations for application flows. */
final class GameService
{
    public function __construct(
        private readonly Game $games,
        private readonly Player $players,
        private readonly PlateEntries $plateEntries,
        private readonly Scoring $scoring
    ) {
    }

    /** @return array{id:int, game_code:string, game_name:string, status:string, created_at:string, finished_at:?string} */
    public function startGame(string $name): array
    {
        return $this->games->start($name);
    }

    /** @return array{game:array<string, mixed>, player:array<string, mixed>, rejoined:bool} */
    public function joinGame(string $code, string $nickname, ?string $homeState, string $pin): array
    {
        $game = $this->games->findActiveByCode($code);
        if ($game === null) {
            throw new InvalidArgumentException('The game code was not found or the game is no longer active.');
        }

        $player = $this->players->authenticateForGame($game['id'], $nickname, $pin);
        $rejoined = $player !== null;
        if ($player === null) {
            if ($homeState === null || trim($homeState) === '') {
                throw new InvalidArgumentException('Choose a home state when joining this game for the first time.');
            }
            $player = $this->players->register($game['id'], $nickname, $homeState, $pin);
        }

        return ['game' => $game, 'player' => $player, 'rejoined' => $rejoined];
    }

    /** @return array<string, mixed> */
    public function selectState(int $playerId, string $stateCode): array
    {
        return $this->plateEntries->recordState($playerId, $stateCode);
    }

    /** @return array<string, mixed> */
    public function recordBonus(int $playerId, string $bonusCode): array
    {
        return $this->plateEntries->recordBonus($playerId, $bonusCode);
    }

    public function removeEntry(int $playerId, int $entryId): bool
    {
        return $this->plateEntries->remove($entryId, $playerId);
    }

    /** @return array{state_count_points:int, adjacent_state_points:int, capital_distance_points:int, bonus_points:int}|null */
    public function getPlayerScores(int $playerId): ?array
    {
        $player = $this->players->findById($playerId);
        if ($player === null) {
            return null;
        }

        return $this->scoring->calculateScores(
            $player['home_state'],
            $this->plateEntries->getStateCodesForPlayer($playerId),
            $this->plateEntries->getBonusCodesForPlayer($playerId)
        );
    }

    public function finishGame(string $code): bool
    {
        return $this->games->finish($code);
    }
}
