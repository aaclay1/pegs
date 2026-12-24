-- Pegs and Jokers Online - database table
-- Import this via Hostinger hPanel -> Databases -> phpMyAdmin -> pick your database -> Import
-- (or paste it into the SQL tab). It's safe to put this in the same database as Cross Crib:
-- the table name is different.

CREATE TABLE IF NOT EXISTS pegs_games (
  room_code  VARCHAR(6) PRIMARY KEY,
  state      MEDIUMTEXT NOT NULL,          -- the whole game as JSON (hands stay on the server)
  version    INT NOT NULL DEFAULT 1,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
