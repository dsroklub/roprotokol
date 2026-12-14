-- Til "glemt password" med et link, hvor medlemmet selv vælger et nyt (public/getpw.php og public/resetpw.php).
-- Kør det, før den nye kode tages i brug. Kun hashen af linkets nøgle gemmes.
CREATE TABLE IF NOT EXISTS password_reset (
  member_id             INTEGER NOT NULL PRIMARY KEY,
  token_hash            CHAR(64) NOT NULL UNIQUE,
  created               DATETIME NOT NULL,
  FOREIGN KEY (member_id) REFERENCES Member(id) ON DELETE CASCADE
);
-- public/ logger ind som loginuser fra config.ini (pw i configuration/db.sql). Ret navnet, hvis det er et andet.
GRANT SELECT, INSERT, DELETE ON roprotokol.password_reset TO pw@'localhost';
