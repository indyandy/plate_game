<?php

declare(strict_types=1);

namespace PlateGame;

use PDO;

/** Read-only lookups for state and capital data. */
final class States
{
    /** @var list<array{state_abbrev:string, state_name:string, capital_name:string, longitude:float, latitude:float}>|null */
    private ?array $statesCache = null;

    public function __construct(private readonly Database $database)
    {
    }

    /** @return list<array{state_abbrev:string, state_name:string, capital_name:string, longitude:float, latitude:float}> */
    public function getAll(): array
    {
        if ($this->statesCache === null) {
            $statement = $this->database->getConnection()->query(
                'SELECT state_abbrev, state_name, capital_name, longitude, latitude
                 FROM state_capitals
                 ORDER BY state_name'
            );

            $this->statesCache = array_map(
                static fn (array $state): array => [
                    'state_abbrev' => $state['state_abbrev'],
                    'state_name' => $state['state_name'],
                    'capital_name' => $state['capital_name'],
                    'longitude' => (float) $state['longitude'],
                    'latitude' => (float) $state['latitude'],
                ],
                $statement->fetchAll(PDO::FETCH_ASSOC)
            );
        }

        return $this->statesCache;
    }

    /** @return array{state_abbrev:string, state_name:string, capital_name:string, longitude:float, latitude:float}|null */
    public function findByAbbreviation(string $abbreviation): ?array
    {
        $abbreviation = $this->normalizeAbbreviation($abbreviation);
        if ($abbreviation === null) {
            return null;
        }

        foreach ($this->getAll() as $state) {
            if ($state['state_abbrev'] === $abbreviation) {
                return $state;
            }
        }

        return null;
    }

    /** Return the shortest number of state steps between two states, or null for unknown codes. */
    public function getDistanceInStates(string $from, string $to): ?int
    {
        $from = $this->normalizeAbbreviation($from);
        $to = $this->normalizeAbbreviation($to);
        if ($from === null || $to === null
            || $this->findByAbbreviation($from) === null
            || $this->findByAbbreviation($to) === null) {
            return null;
        }

        // The column identifier is a validated state code; the row value is bound.
        $statement = $this->database->getConnection()->prepare(
            "SELECT `{$to}` FROM state_adjacents WHERE state_abbrev = :from_state"
        );
        $statement->execute(['from_state' => $from]);
        $distance = $statement->fetchColumn();

        return $distance === false ? null : (int) $distance;
    }

    /** Return rounded straight-line capital distance in miles, or null for unknown codes. */
    public function getCapitalDistanceMiles(string $from, string $to): ?int
    {
        $fromState = $this->findByAbbreviation($from);
        $toState = $this->findByAbbreviation($to);
        if ($fromState === null || $toState === null) {
            return null;
        }

        $earthRadiusMiles = 3958.7613;
        $latitudeDelta = deg2rad($toState['latitude'] - $fromState['latitude']);
        $longitudeDelta = deg2rad($toState['longitude'] - $fromState['longitude']);
        $fromLatitude = deg2rad($fromState['latitude']);
        $toLatitude = deg2rad($toState['latitude']);

        $a = sin($latitudeDelta / 2) ** 2
            + cos($fromLatitude) * cos($toLatitude) * sin($longitudeDelta / 2) ** 2;
        $distance = 2 * $earthRadiusMiles * asin(min(1.0, sqrt($a)));

        return (int) round($distance);
    }

    private function normalizeAbbreviation(string $abbreviation): ?string
    {
        $abbreviation = strtoupper(trim($abbreviation));

        return preg_match('/^[A-Z]{2}$/', $abbreviation) === 1 ? $abbreviation : null;
    }
}
