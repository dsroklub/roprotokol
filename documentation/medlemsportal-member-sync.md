# Medlemmer fra medlemsportalen

Forslag til, hvordan roprotokollen henter sine medlemmer, når DSR's nye medlemsportal afløser Membersite
(MemberCare) som klubbens medlemsregister. Det er et tilbud: tag det, ret i det eller lad være.

Kort fortalt: `medlemsportal/update.php` afløser `membercare/update.php`. Det henter en fuld medlemsliste fra
portalen med et token og bringer `Member` i takt med den. Portalens side er bygget, men slået fra (svarer 404),
indtil klubben vil skifte: den slås til ved at sætte tokenets SHA-256 i portalens miljø
(`ROPROTOKOL_EXPORT_TOKEN_SHA256`). Indstillingen "roprotokol" på portalens admin-side er noget andet: den styrer
portalens import af roretter fra roprotokollen, den modsatte vej.

## Hvorfor

- Når portalen er medlemsregistret, er det den, roprotokollen skal læse fra.
- `membercare/update.php` sætter kun `RemoveDate`, når et medlem oprettes (fra `disaffiliateDate`). Et eksisterende
  medlem, hvis medlemskab udløber, forsvinder bare fra MemberCares liste og bliver stående som aktivt, så
  `cron.d/purge.php` (3 år efter `RemoveDate`) når dem aldrig. Portalen sender udmeldelser med dato, så det bliver løst.

## Hvad portalen sender

```
GET https://<portal>/api/integrations/roprotokol/members
Authorization: Bearer <token>
```

```json
{
  "generatedAt": "2026-12-10T04:00:00.000Z",
  "members": [
    {
      "memberNumber": "2001",
      "firstName": "Rikke",
      "lastName": "Roer",
      "email": "rikke@example.dk",
      "phone": "+45 11 22 33 44",
      "birthDate": "1990-05-01",
      "gender": "female",
      "municipalityCode": 101,
      "memberType": "Aktiv",
      "joinDate": "2020-03-01"
    }
  ],
  "removed": [{ "memberNumber": "1987", "removeDate": "2026-11-30" }]
}
```

- `members`: alle aktive medlemmer med et medlemsnummer, hver gang hele listen. En kørsel, der fejler eller
  springes over, rettes af den næste, og roprotokollen skal ikke huske noget mellem kørsler.
- `removed`: medlemmer, der er meldt ud inden for de sidste 400 dage, kun med nummer og dato (portalen anonymiserer
  ved udmeldelse).
- `memberNumber` er en streng som `Member.MemberID`. Datoer er `YYYY-MM-DD`. `gender` er `female`, `male`, `other`
  eller null. `municipalityCode` er kommunekoden (101-860) eller null. `memberType` er portalens navn på typen.
- Sendes ikke: adresse, CPR og andet, roprotokollen ikke gemmer. `CprNo` røres ikke; klubben beslutter senere, om
  portalen skal have CPR-numre.

Svar: 200 med listen; 401 uden token eller med forkert token; 404 når udtrækket er slået fra i portalen; 429 ved mere
end 60 kald i timen.

## Hvad scriptet gør

Kun numeriske medlemsnumre fra 1 og op: k-numre, `0` og systemkonti røres aldrig.

For hvert medlem i `members`:

- findes ikke i roprotokollen: oprettes (`MemberID`, navn, e-mail, telefon, fødselsdag, køn, kommunekode,
  medlemstype, `JoinDate`);
- har en `RemoveDate`: den fjernes, og medlemmet opdateres (et medlem, der kommer tilbage);
- ellers: navn, e-mail, telefon, fødselsdag, køn, kommunekode og medlemstype opdateres, hvor de er forskellige. Et
  tomt felt i portalen sletter ikke roprotokollens værdi (køn og kommunekode er nye i portalen og tomme for de fleste i
  starten).

For hvert medlem i `removed`: `RemoveDate` sættes, hvis medlemmet findes og ikke allerede har en.

Køn: `male` = 0, `female` = 1 (som `membercare/update.php` og den gamle Access-import), `other` = NULL. Medlemstypen
gemmes med små bogstaver i `membertype`, som i dag. Portalens type hedder `Associeret`, så MemberCares stavefejl
(`accocieret`) skal ikke rettes her, og rækker, der står med `accocieret`, bliver rettet til `associeret` ved
første kørsel.

Sikkerhed:

- Melder en kørsel mere end 10 % af de aktive ud (mindst 10), stopper den uden at skrive noget. `--force` kører
  alligevel.
- `--dry-run` viser, hvad der ville ændres, og skriver intet.
- Alt skrives i én transaktion. Bagefter tælles memcached-nøglen `member` op, som `externaladmin/memberupload.php`
  gør.
- Scriptet udskriver kun antal og medlemsnumre, aldrig navne eller kontaktoplysninger.
- Tokenet sendes kun over https (undtagen mod en lokal testportal på localhost). Portalen gemmer kun tokenets
  SHA-256 og kan have to gyldige tokens, mens det skiftes.

## Opsætning

1. Lav et token: `openssl rand -base64 32`. Giv portalens drift tokenets SHA-256 (`printf %s "$TOKEN" | sha256sum`).
2. I `config.ini`:

   ```ini
   medlemsportal_url=https://<portal>/api/integrations/roprotokol/members
   medlemsportal_token=<token>
   ```

3. Kør `php medlemsportal/update.php --dry-run` ved siden af MemberCare-cronjobbet i et par uger, og sammenlign.
4. Skift cronjobbet fra `membercare/update.php` til `medlemsportal/update.php`, men først når nye medlemmer
   indmeldes i portalen. Indtil da opretter portalen ikke selv nye medlemmer fra Membersite (den spørger kun
   Membersite om dem, den allerede har), så nye medlemmer kommer først med, når de er lagt ind i portalen. Under
   tørkørslen i punkt 3 er det forventeligt, at nogle nye medlemmer fra MemberCare mangler i portalens liste.

## Ikke løst endnu

- Medlemmer, som portalen har lukket ude, fordi de ikke har betalt, står i ingen af listerne, så roprotokollen lader
  dem være. Klubben vil nok behandle dem som udmeldte senere.
- Et medlem, der melder sig ind igen, får i dag et nyt nummer i portalen. Roprotokollen klarer allerede at få et
  gammelt nummer tilbage (her og i `membercare/update.php` siden 509acb93: `RemoveDate` fjernes), men portalen kan
  endnu ikke give et medlem sit gamle nummer tilbage.

## Afprøvet

Kørt i PHP 8.3 med MariaDB og roprotokollens egen `db_setup/mkdb.sql` mod et falsk portal-svar: tørkørsel, nye,
opdaterede, et medlem der kommer tilbage, udmeldelse, anden kørsel uden ændringer, forkert token (401) og grænsen
for udmeldelser med og uden `--force`.
