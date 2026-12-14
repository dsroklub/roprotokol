<?php
// Rettighederne for bestemte medlemmer, til systemer der kun skal bruge dem, de selv kender (medlemsportalen).
//
//   POST /backend/rower_rights.php   body: ["2001","2002"] (JSON-liste af medlemsnumre, højst MAX_IDS)
//   [{"id":"2001","rights":[{"member_right":"cox","arg":"","acquired":"2024-05-01 00:00:00"}]}, …]
//
// Samme medlemmer og rettigheder som rowers.php, men kun for de numre, der spørges om, og uden navne, klub, status og
// hvem der gav retten. Et nummer, der ikke er et nuværende medlem, er ikke med i svaret. En tom liste giver [] og kan
// bruges som forbindelsestest. Numrene står i body og ikke i URL'en: så mange numre bliver for lange til en URL, og de
// havner ikke i adgangsloggen. Bag samme Basic auth som resten af backend (remote_access).

// Over det er det ikke medlemmer, der spørges om (klubben har et par tusind), og listen bliver til lige så mange ?'er.
const MAX_IDS = 5000;

include("inc/common.php");

function badRequest($why) {
    http_response_code(400);
    echo json_encode(["status" => "error", "error" => $why]);
    exit(1);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit(1);
}
$ids = json_decode(file_get_contents("php://input"));
if (!is_array($ids)) badRequest("body skal være en JSON-liste af medlemsnumre");
if (count($ids) > MAX_IDS) badRequest("højst " . MAX_IDS . " medlemsnumre");
foreach ($ids as $id) {
    // Medlemsnumre og k-numre: Member.MemberID er varchar(10).
    if (!(is_string($id) || is_int($id)) || !preg_match('/^[0-9A-Za-z]{1,10}$/', (string)$id)) {
        badRequest("ugyldigt medlemsnummer");
    }
}
$ids = array_values(array_unique(array_map('strval', $ids)));
if (!$ids) {
    echo '[]';
    exit;
}

$s="
SELECT
  JSON_OBJECT(
      'id',Member.MemberID,
      'rights', IF(COUNT(MemberRight)>0,
           JSON_ARRAYAGG(JSON_OBJECT('member_right',MemberRight,'arg',argument,'acquired',Acquired)), JSON_ARRAY())
   ) AS json
   FROM
      Member LEFT JOIN MemberRights ON MemberRights.member_id=Member.id
   WHERE
     Member.MemberID IN (" . implode(',', array_fill(0, count($ids), '?')) . ") AND
     Member.MemberID!='0' AND
     Member.id>=0 AND (Member.RemoveDate IS NULL OR Member.RemoveDate>=NOW()) AND
     (Member.membertype <> 'udmeldt' OR Member.membertype IS NULL)
   GROUP BY Member.id";

$stmt = $rodb->prepare($s) or dbErr($rodb,$res,"rower rights p");
$stmt->bind_param(str_repeat('s', count($ids)), ...$ids) || dbErr($rodb,$res,"rower rights b");
$stmt->execute() || dbErr($rodb,$res,"rower rights e");
$result = $stmt->get_result() or dbErr($rodb,$res,"rower rights r");
output_json($result);
$rodb->close();
