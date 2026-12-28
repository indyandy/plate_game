CREATE TABLE plate_entries (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    player_id BIGINT UNSIGNED NOT NULL,
    entry_type ENUM('state', 'bonus') NOT NULL,
    state_abbrev CHAR(2) NULL,
    bonus_code VARCHAR(32) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_plate_entries_player_state UNIQUE (player_id, state_abbrev),
    CONSTRAINT fk_plate_entries_player FOREIGN KEY (player_id)
        REFERENCES players (id) ON DELETE CASCADE,
    CONSTRAINT fk_plate_entries_state FOREIGN KEY (state_abbrev)
        REFERENCES state_capitals (state_abbrev),
    CONSTRAINT fk_plate_entries_bonus FOREIGN KEY (bonus_code)
        REFERENCES bonus_points (bonus_code),
    CONSTRAINT chk_plate_entries_kind CHECK (
        (entry_type = 'state' AND state_abbrev IS NOT NULL AND bonus_code IS NULL)
        OR (entry_type = 'bonus' AND state_abbrev IS NULL AND bonus_code IS NOT NULL)
    )
);
