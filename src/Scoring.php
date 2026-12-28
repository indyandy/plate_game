<?php

declare(strict_types=1);

namespace PlateGame;

use InvalidArgumentException;

/** Calculates the score breakdown from states found and bonus plate entries. */
final class Scoring
{
    public function __construct(
        private readonly States $states,
        private readonly Database $database
    ) {
    }

    /** Count each recognized state at most once. */
    public function calculateStateCountPoints(array $foundStates): int
    {
        return count($this->uniqueKnownStates($foundStates));
    }

    /** Return the state-to-state distance in points, or null for an unknown state. */
    public function calculateAdjacentStatePoints(string $homeState, string $foundState): ?int
    {
        return $this->states->getDistanceInStates($homeState, $foundState);
    }

    /** Return straight-line capital distance in miles/points, or null for an unknown state. */
    public function calculateCapitalDistancePoints(string $homeState, string $foundState): ?int
    {
        return $this->states->getCapitalDistanceMiles($homeState, $foundState);
    }

    /**
     * Sum active bonus values. Repeated codes count repeatedly, allowing multiple plates
     * in the same bonus category to earn points.
     *
     * @param list<string> $bonusCodes
     */
    public function calculateBonusPoints(array $bonusCodes): int
    {
        $statement = $this->database->getConnection()->prepare(
            'SELECT points FROM bonus_points
             WHERE bonus_code = :bonus_code AND is_active = 1'
        );

        $points = 0;
        foreach ($bonusCodes as $bonusCode) {
            $statement->execute(['bonus_code' => strtoupper(trim($bonusCode))]);
            $value = $statement->fetchColumn();
            if ($value !== false) {
                $points += (int) $value;
            }
        }

        return $points;
    }

    /**
     * @param list<string> $foundStates State abbreviations found during the trip.
     * @param list<string> $bonusCodes One code per bonus plate; repeated codes count again.
     * @return array{state_count_points:int, adjacent_state_points:int, capital_distance_points:int, bonus_points:int}
     */
    public function calculateScores(string $homeState, array $foundStates, array $bonusCodes = []): array
    {
        if ($this->states->findByAbbreviation($homeState) === null) {
            throw new InvalidArgumentException('The home state abbreviation is not recognized.');
        }

        $uniqueStates = $this->uniqueKnownStates($foundStates);
        $stateCountPoints = count($uniqueStates);
        $adjacentStatePoints = 0;
        $capitalDistancePoints = 0;

        foreach ($uniqueStates as $foundState) {
            $adjacentStatePoints += $this->states->getDistanceInStates($homeState, $foundState) ?? 0;
            $capitalDistancePoints += $this->states->getCapitalDistanceMiles($homeState, $foundState) ?? 0;
        }

        $bonusPoints = $this->calculateBonusPoints($bonusCodes);

        return [
            'state_count_points' => $stateCountPoints,
            'adjacent_state_points' => $adjacentStatePoints,
            'capital_distance_points' => $capitalDistancePoints,
            'bonus_points' => $bonusPoints,
        ];
    }

    /** @param list<string> $abbreviations @return list<string> */
    private function uniqueKnownStates(array $abbreviations): array
    {
        $unique = [];
        foreach ($abbreviations as $abbreviation) {
            $state = $this->states->findByAbbreviation($abbreviation);
            if ($state !== null) {
                $unique[$state['state_abbrev']] = $state['state_abbrev'];
            }
        }

        return array_values($unique);
    }
}
