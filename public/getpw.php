<?php
// Glemt password: sender en mail med et link, hvor medlemmet selv vælger et nyt password (resetpw.html).
// Det nuværende password virker, indtil et nyt er valgt.
$r=array ("status" => "ok");
$memberId = trim(file_get_contents("php://input"));
require("inc/db.php");
require("inc/mail_sender.php");
if ($memberId=="ombord") {
    $mid="ombord";
} else {
    $mid=(int) $memberId;
}

$res = $link->query("SELECT * FROM Member WHERE RemoveDate IS NULL AND MemberId = '" . $mid ."'");
if ($res) {
    error_log("got member $memberId");
    $person = $res->fetch_assoc();
    if ($person) {
        // Højst én mail pr. medlem hvert 5. minut.
        $stmt = $link->prepare("SELECT 1 FROM password_reset WHERE member_id=? AND created > NOW() - INTERVAL 5 MINUTE");
        $stmt->bind_param('i', $person['id']);
        $stmt->execute();
        if (!$stmt->get_result()->fetch_row()) {
            // Kun hashen af nøglen gemmes, og et nyt link erstatter det gamle.
            $token = bin2hex(random_bytes(32));
            $hash = hash('sha256', $token);
            $stmt = $link->prepare("REPLACE INTO password_reset (member_id, token_hash, created) VALUES (?, ?, NOW())");
            $stmt->bind_param('is', $person['id'], $hash);
            $stmt->execute();
            $url = ($config["baseurl"] ?? "https://aftaler.danskestudentersroklub.dk") . "/public/resetpw.html#" . $token;
            $body = "Hej " . $person['FirstName'] . "\n\n"
                . "Der er bedt om et nyt password til DSR's roprotokol og aftaler for medlemsnummer " . $person['MemberID'] . ".\n"
                . "Vælg dit nye password her. Linket virker én gang og i en time:\n\n"
                . $url . "\n\n"
                . "Har du ikke bedt om det, kan du se bort fra mailen. Dit nuværende password virker stadig.\n"
                . "Dit brugernavn er dit medlemsnummer.\n";
            $mail_error = send_email("Nyt password til DSR roprotokol og aftaler", $body, $person);
            if ($mail_error) {
                $stmt = $link->prepare("DELETE FROM password_reset WHERE member_id=?");
                $stmt->bind_param('i', $person['id']);
                $stmt->execute();
                $r["status"]="error";
                $r["message"]=$mail_error;
            }
        }
    } else {
        $r["status"]="not member";
        $r["message"]="medlemsnummeret findes ikke";
    }
    $res->close();
} else {
    $r["status"]="member login db error";
}
echo json_encode($r);
