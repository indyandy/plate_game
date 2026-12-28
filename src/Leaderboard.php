<?php

declare(strict_types=1);

namespace PlateGame;

/** Builds independent rankings for each score category in a game. */
final class Leaderboard
{
    private const SCORE_CATEGORIES = [
        'state_count_points',
        'adjacent_state_points',
        'capital_distance_points',
        'bonus_points',
    ];

    public function __construct(
        private readonly Game $games,
        private readonly Player $players,
        private readonly PlateEntries $plateEntries,
        private readonly Scoring $scoring
    ) {
    }

    /**
     * @return array<string, list<array{rank:int, player_id:int, nickname:string, home_state:string, points:int}>>
     */
    public function getForGame(int $gameId): array
    {
        $scoresByPlayer = [];
        foreach ($this->players->getForGame($gameId) as $player) {
            $scoresByPlayer[$player['id']] = [
                'player_id' => $player['id'],
                'nickname' => $player['nickname'],
                'home_state' => $player['home_state'],
                'scores' => $this->scoring->calculateScores(
                    $player['home_state'],
                    $this->plateEntries->getStateCodesForPlayer($player['id']),
                    $this->plateEntries->getBonusCodesForPlayer($player['id'])
                ),
            ];
        }

        $rankings = [];
        foreach (self::SCORE_CATEGORIES as $category) {
            $categoryRows = [];
            foreach ($scoresByPlayer as $player) {
                $categoryRows[] = [
                    'rank' => 0,
                    'player_id' => $player['player_id'],
                    'nickname' => $player['nickname'],
                    'home_state' => $player['home_state'],
                    'points' => $player['scores'][$category],
                ];
            }

            usort($categoryRows, static function (array $left, array $right): int {
                $pointsOrder = $right['points'] <=> $left['points'];
                if ($pointsOrder !== 0) {
                    return $pointsOrder;
                }

                $nicknameOrder = strcasecmp($left['nickname'], $right['nickname']);
                return $nicknameOrder !== 0 ? $nicknameOrder : $left['player_id'] <=> $right['player_id'];
            });

            $previousPoints = null;
            foreach ($categoryRows as $index => &$row) {
                if ($row['points'] !== $previousPoints) {
                    $row['rank'] = $index + 1;
                    $previousPoints = $row['points'];
                } else {
                    $row['rank'] = $categoryRows[$index - 1]['rank'];
                }
            }
            unset($row);
            $rankings[$category] = $categoryRows;
        }

        return $rankings;
    }

    /** @return array{game:array<string, mixed>, rankings:array<string, list<array<string, mixed>>>}|null */
    public function getForGameCode(string $code): ?array
    {
        $game = $this->games->findByCode($code);
        if ($game === null) {
            return null;
        }

        return [
            'game' => $game,
            'rankings' => $this->getForGame($game['id']),
        ];
    }

    /** @return array{player_id:int, nickname:string, home_state:string, scores:array<string, int>, ranks:array<string, int>}|null */
    public function getPlayerStanding(int $gameId, int $playerId): ?array
    {
        $rankings = $this->getForGame($gameId);
        $standing = null;

        foreach (self::SCORE_CATEGORIES as $category) {
            foreach ($rankings[$category] as $row) {
                if ($row['player_id'] !== $playerId) {
                    continue;
                }

                if ($standing === null) {
                    $standing = [
                        'player_id' => $row['player_id'],
                        'nickname' => $row['nickname'],
                        'home_state' => $row['home_state'],
                        'scores' => [],
                        'ranks' => [],
                    ];
                }
                $standing['scores'][$category] = $row['points'];
                $standing['ranks'][$category] = $row['rank'];
                break;
            }
        }

        return $standing;
    }
}
