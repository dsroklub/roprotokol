<?php
// Gemmer det password, medlemmet vælger på resetpw.html, med nøglen fra linket i mailen fra getpw.php.
// Linket virker én gang og i en time.
require("inc/db.php");
header("Content-Type: application/json");

function answer($code, $message = null) {
    http_response_code($code);
    echo json_encode($code == 200 ? ["status" => "ok"] : ["status" => "error", "message" => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Allow: POST");
    answer(405, "kun POST");
}
$data = json_decode(file_get_contents("php://input"), true);
$token = is_array($data) && is_string($data["token"] ?? null) ? $data["token"] : "";
$pw = is_array($data) && is_string($data["pw"] ?? null) ? $data["pw"] : "";
if (!preg_match('/^[0-9a-f]{64}\z/', $token)) {
    answer(400, "Linket er ikke gyldigt. Bed om et nyt.");
}
if (!preg_match('/^.{8,200}\z/su', $pw)) {
    answer(400, "Dit password skal være mellem 8 og 200 tegn.");
}

$hash = hash('sha256', $token);
$link->begin_transaction();
$stmt = $link->prepare(
    "SELECT r.member_id FROM password_reset r JOIN Member m ON m.id = r.member_id
     WHERE r.token_hash = ? AND r.created > NOW() - INTERVAL 1 HOUR AND m.RemoveDate IS NULL");
$stmt->bind_param('s', $hash);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
// Bruges samme link to gange på én gang, er det kun den ene, der sletter det.
$stmt = $link->prepare("DELETE FROM password_reset WHERE token_hash = ?");
$stmt->bind_param('s', $hash);
$stmt->execute();
if (!$row || $stmt->affected_rows != 1) {
    $link->rollback();
    answer(400, "Linket er udløbet eller allerede brugt. Bed om et nyt.");
}
$hpw = '{SHA}' . base64_encode(sha1($pw, TRUE));
$stmt = $link->prepare(
    "INSERT INTO authentication (member_id, password) VALUES (?, ?) ON DUPLICATE KEY UPDATE password = ?, newpassword = NULL");
$stmt->bind_param('iss', $row['member_id'], $hpw, $hpw);
$stmt->execute();
$link->commit();
answer(200);
