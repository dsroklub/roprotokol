#!/usr/bin/php
<?php
// Henter klubbens medlemmer fra medlemsportalen og bringer Member-tabellen i takt med den.
// Afløser membercare/update.php, når medlemsportalen er klubbens medlemsregister.
// Beskrivelse: documentation/medlemsportal-member-sync.md
//
//   php medlemsportal/update.php [--dry-run] [--force]
//
//   --dry-run  viser hvad der ville ændres, og skriver intet
//   --force    tillader en kørsel, der melder mange ud på én gang (se MAX_REMOVALS)
//
// config.ini:
//   medlemsportal_url=https://<portal>/api/integrations/roprotokol/members
//   medlemsportal_token=<token; portalen har kun dens SHA-256>
//
// Udskriver kun antal og medlemsnumre, aldrig navne eller kontaktoplysninger.

// En kørsel melder højst så mange ud (andel af de aktive, dog mindst min): flere ligner en fejl, ikke udmeldelser.
const MAX_REMOVALS = ['share' => 0.1, 'min' => 10];
const GENDER = ['male' => 0, 'female' => 1]; // 'other' og null: NULL

$opts = getopt('', ['dry-run', 'force']);
$dryRun = isset($opts['dry-run']);
$force = isset($opts['force']);

function fail($msg) {
    fwrite(STDERR, "medlemsportal: $msg\n");
    exit(1);
}

$config = parse_ini_file(__DIR__ . '/../config.ini');
$url = $config['medlemsportal_url'] ?? '';
$token = $config['medlemsportal_token'] ?? '';
if (!$url || !$token) fail('config.ini mangler medlemsportal_url eller medlemsportal_token');
$host = parse_url($url, PHP_URL_HOST);
// Tokenet sendes med hver forespørgsel: kun https, undtagen mod en lokal testportal.
if (parse_url($url, PHP_URL_SCHEME) !== 'https' && !in_array($host, ['localhost', '127.0.0.1'], true)) {
    fail('medlemsportal_url skal være https://');
}

// ---- Hent listen ----
$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_TIMEOUT => 60,
    CURLOPT_HTTPHEADER => ['Accept: application/json', "Authorization: Bearer $token"],
]);
$body = curl_exec($ch);
if ($body === false) fail('kunne ikke hente listen: ' . curl_error($ch));
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
if ($code != 200) fail("portalen svarede HTTP $code" . ($code == 404 ? ' (udtrækket er slået fra i portalen, eller adressen er forkert)' : ''));
$data = json_decode($body, true);
if (!is_array($data) || !is_array($data['members'] ?? null) || !is_array($data['removed'] ?? null)) {
    fail('uventet svar fra portalen');
}
if (!$data['members']) fail('portalen sendte ingen medlemmer; intet ændret');

$isNumber = fn($n) => is_string($n) && preg_match('/^[1-9][0-9]{0,9}$/', $n);
$date = fn($d) => (is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) ? $d : null;
$text = fn($s, $max) => (is_string($s) && trim($s) !== '') ? mb_substr(trim($s), 0, $max) : null;

// ---- Roprotokollens medlemmer (kun numeriske medlemsnumre: k-numre og systemkonti røres aldrig) ----
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$rodb = new mysqli('localhost', $config['dbuser'], $config['dbpassword'], $config['database']);
$rodb->set_charset('utf8mb4');
$rows = [];
$res = $rodb->query(
    "SELECT MemberID, FirstName, LastName, Email, phone1, DATE(Birthday) AS Birthday, Gender, KommuneKode,
            membertype, RemoveDate
     FROM Member WHERE MemberID REGEXP '^[1-9][0-9]*$'"
);
while ($r = $res->fetch_assoc()) $rows[$r['MemberID']] = $r;
$active = count(array_filter($rows, fn($r) => $r['RemoveDate'] === null));

// ---- Hvad skal ændres ----
$inserts = [];   // MemberID => kolonner
$updates = [];   // MemberID => ændrede kolonner
$returned = [];  // MemberID, der får RemoveDate fjernet
$removals = [];  // MemberID => RemoveDate
$skipped = [];
$listed = [];

foreach ($data['members'] as $m) {
    $n = $m['memberNumber'] ?? null;
    $first = $text($m['firstName'] ?? null, 100);
    $last = $text($m['lastName'] ?? null, 100);
    if (!$isNumber($n) || !$first || !$last) {
        $skipped[] = is_scalar($n) ? (string)$n : '?';
        continue;
    }
    $listed[$n] = true;
    $type = $text($m['memberType'] ?? null, 100);
    $cols = [
        'FirstName' => $first,
        'LastName' => $last,
        'Email' => $text($m['email'] ?? null, 255),
        'phone1' => $text($m['phone'] ?? null, 20),
        'Birthday' => $date($m['birthDate'] ?? null),
        'Gender' => GENDER[$m['gender'] ?? ''] ?? null,
        'KommuneKode' => is_int($m['municipalityCode'] ?? null) ? $m['municipalityCode'] : null,
        'membertype' => $type === null ? null : mb_strtolower($type),
    ];
    if (!isset($rows[$n])) {
        $inserts[$n] = $cols + ['JoinDate' => $date($m['joinDate'] ?? null)];
        continue;
    }
    $r = $rows[$n];
    $changed = [];
    foreach ($cols as $k => $v) {
        // Navne følger altid portalen; et tomt felt i portalen sletter ikke roprotokollens værdi.
        if ($v === null) continue;
        if ((string)$r[$k] !== (string)$v) $changed[$k] = $v;
    }
    if ($r['RemoveDate'] !== null) $returned[] = $n;
    if ($changed) $updates[$n] = $changed;
}

foreach ($data['removed'] as $m) {
    $n = $m['memberNumber'] ?? null;
    $d = $date($m['removeDate'] ?? null);
    if (!$isNumber($n) || !$d) continue;
    if (isset($listed[$n]) || !isset($rows[$n]) || $rows[$n]['RemoveDate'] !== null) continue;
    $removals[$n] = $d;
}

$limit = max(MAX_REMOVALS['min'], (int)floor($active * MAX_REMOVALS['share']));
echo ($dryRun ? "Tørkørsel, intet ændres.\n" : '') .
    count($data['members']) . " medlemmer i portalen, $active aktive i roprotokollen:\n" .
    '  ' . count($inserts) . " nye\n" .
    '  ' . count($updates) . " opdateres\n" .
    '  ' . count($returned) . " kommer tilbage (RemoveDate fjernes)\n" .
    '  ' . count($removals) . " meldes ud (RemoveDate sættes)\n" .
    ($skipped ? '  ' . count($skipped) . ' sprunget over (mangler nummer eller navn): ' . implode(', ', $skipped) . "\n" : '');
if ($dryRun) {
    foreach ($inserts as $n => $_) echo "  ny: $n\n";
    foreach ($updates as $n => $c) echo "  opdateres: $n (" . implode(', ', array_keys($c)) . ")\n";
    foreach ($returned as $n) echo "  tilbage: $n\n";
    foreach ($removals as $n => $d) echo "  udmeldt: $n pr. $d\n";
    exit(0);
}
if (count($removals) > $limit && !$force) {
    fail(count($removals) . " ville blive meldt ud (grænsen er $limit). Tjek med --dry-run, og kør med --force, hvis det er rigtigt.");
}

// ---- Skriv, alt eller intet ----
$rodb->begin_transaction();
try {
    $ins = $rodb->prepare(
        'INSERT INTO Member (MemberID, FirstName, LastName, Email, phone1, Birthday, Gender, KommuneKode, membertype, JoinDate)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    foreach ($inserts as $n => $c) {
        $n = (string)$n;
        $ins->bind_param('ssssssiiss', $n, $c['FirstName'], $c['LastName'], $c['Email'], $c['phone1'], $c['Birthday'],
            $c['Gender'], $c['KommuneKode'], $c['membertype'], $c['JoinDate']);
        $ins->execute();
    }
    foreach ($updates as $n => $c) {
        // Kolonnenavnene kommer fra $cols ovenfor, aldrig fra portalens svar.
        $set = implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($c)));
        $stmt = $rodb->prepare("UPDATE Member SET $set, Updated = NOW() WHERE MemberID = ?");
        $values = array_merge(array_values($c), [(string)$n]);
        $stmt->bind_param(str_repeat('s', count($values)), ...$values);
        $stmt->execute();
    }
    $back = $rodb->prepare('UPDATE Member SET RemoveDate = NULL, Updated = NOW() WHERE MemberID = ?');
    foreach ($returned as $n) {
        $n = (string)$n;
        $back->bind_param('s', $n);
        $back->execute();
    }
    $out = $rodb->prepare('UPDATE Member SET RemoveDate = ?, Updated = NOW() WHERE MemberID = ? AND RemoveDate IS NULL');
    foreach ($removals as $n => $d) {
        $n = (string)$n;
        $out->bind_param('ss', $d, $n);
        $out->execute();
    }
    $rodb->commit();
} catch (Throwable $e) {
    $rodb->rollback();
    fail('fejl, intet ændret: ' . $e->getMessage());
}

// Som externaladmin/memberupload.php: klienterne henter medlemslisten igen.
if (class_exists('Memcached')) {
    $mem = new Memcached();
    $mem->setOption(Memcached::OPT_BINARY_PROTOCOL, true);
    $mem->addServer('127.0.0.1', 11211);
    $mem->increment('member', 1, time());
}
echo "Færdig.\n";
