-- Lookup table for bonus plate categories and their point values.
CREATE TABLE bonus_points (
    bonus_code VARCHAR(32) PRIMARY KEY,
    bonus_name VARCHAR(64) NOT NULL UNIQUE,
    points SMALLINT UNSIGNED NOT NULL,
    is_active BOOLEAN NOT NULL DEFAULT TRUE
);

INSERT INTO bonus_points (bonus_code, bonus_name, points, is_active)
VALUES
    ('FEDERAL', 'Federal Government', 50, TRUE),
    ('DIPLOMATIC', 'Diplomatic', 50, TRUE),
    ('CANADIAN', 'Canadian', 25, TRUE),
    ('MEXICAN', 'Mexican', 25, TRUE),
    ('US_TERRITORY', 'U.S. Territory', 15, TRUE),
    ('MILITARY', 'Military', 15, TRUE),
    ('STATE_GOVERNMENT', 'State Government', 25, TRUE),
    ('FARMING', 'Farming', 15, TRUE);
