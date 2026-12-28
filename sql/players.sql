CREATE TABLE players (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    game_id BIGINT UNSIGNED NOT NULL,
    nickname VARCHAR(32) NOT NULL,
    home_state CHAR(2) NOT NULL,
    pin_hash VARCHAR(255) NULL DEFAULT NULL,
    pin_failed_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    pin_locked_until DATETIME NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_players_game_nickname UNIQUE (game_id, nickname),
    CONSTRAINT fk_players_game FOREIGN KEY (game_id)
        REFERENCES games (id) ON DELETE CASCADE,
    CONSTRAINT fk_players_home_state FOREIGN KEY (home_state)
        REFERENCES state_capitals (state_abbrev)
);
