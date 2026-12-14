-- authentication.newpassword bruges ikke længere: setpw.php og getpw.php gemmer kun hashen i password.
-- Tømmer de gamle værdier. Kør det efter opdateringen; det ændrer ikke, hvem der kan logge ind.
UPDATE authentication SET newpassword = NULL WHERE newpassword IS NOT NULL;
