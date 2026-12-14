<?php
$r=array ("status" => "ok");
$memberId = trim(file_get_contents("php://input"));
//error_log("mid=$memberId");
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
    if ($person || $memberId=='kajakskur') {
        // Altid et nyt kodeord. Kun hashen gemmes; selve kodeordet står kun i mailen.
        $pw = generate_password();
        $hpw= '{SHA}' . base64_encode(sha1($pw, TRUE));
        if ($istmt = $link->prepare(
            "REPLACE INTO authentication (password,member_id) SELECT ?,id FROM Member WHERE MemberId=?")) {
            $istmt->bind_param('ss', $hpw,$memberId) || error_log($link->error);
            $istmt->execute() || error_log("pw update error: ". $link->error);
        } else {
            error_log("Prepare Error:". $link->error);
        }
        $body = "Kode til DSR for $memberId \n Din kode er: $pw\nDit brugernavn er dit medlemsnummer";
        $mail_error = send_email("Kode til DSR roprotokol og aftaler", $body, $person, $pw);
        if ($mail_error) {
            echo "<p class=\"error\">Fejl: Kunne ikke afsende mail til aftaler og roprotokol: $mail_error</p>\n";
        } else {
            $sent = true;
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
