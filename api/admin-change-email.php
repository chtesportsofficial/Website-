<?php
// Owner-only: change a user's LOGIN email (auth.users) and keep profiles.email in sync.
// Needs env var on Render: SUPABASE_SERVICE_KEY (already used by sync-wallet.php).
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function out($ok, $message = '', $extra = []) {
    echo json_encode(array_merge(['success' => $ok, 'message' => $message], $extra));
    exit;
}

require_once __DIR__ . '/../db.php'; // gives $conn (PDO) — wallet_users is keyed by email

// Same env var your sync-wallet.php already uses on Render
$SB_URL = rtrim(getenv('SUPABASE_URL') ?: 'https://myfficbwcbgbxbdqjexv.supabase.co', '/');
$SB_KEY = getenv('SUPABASE_SERVICE_KEY') ?: (getenv('SUPABASE_SERVICE_ROLE_KEY') ?: '');
if (!$SB_URL || !$SB_KEY) out(false, 'Server not configured.');
if (!isset($conn) || !($conn instanceof PDO)) out(false, 'Database connection is not available.');
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Same publishable key your other admin-*.php files use to verify the caller's session
$SB_ANON = 'sb_publishable__j8qkCkEOMtdymJnYpfceA_sscwkH_5';

function sb($method, $path, $bearer = null, $body = null, $extraHeaders = [], $apikey = null) {
    global $SB_URL, $SB_KEY;
    $ch = curl_init($SB_URL . $path);
    $key = $apikey ?: $SB_KEY;
    $headers = ['apikey: ' . $key, 'Content-Type: application/json'];
    if ($bearer) {
        $headers[] = 'Authorization: Bearer ' . $bearer;          // the caller's own session token
    } elseif (strpos($key, 'eyJ') === 0) {
        $headers[] = 'Authorization: Bearer ' . $key;              // legacy JWT service_role key
    }                                                              // new sb_secret_ keys: apikey header only
    $headers = array_merge($headers, $extraHeaders);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => 20,
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    $raw = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$status, json_decode($raw, true)];
}

$in = json_decode(file_get_contents('php://input'), true) ?: [];
$token    = trim($in['access_token'] ?? '');
$userId   = trim($in['user_id'] ?? '');
$newEmail = strtolower(trim($in['new_email'] ?? ''));

if (!$token || !$userId || !$newEmail) out(false, 'Missing fields.');
if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $userId)) out(false, 'Invalid user id.');
if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL) || strlen($newEmail) > 254) out(false, 'Invalid email.');

// 1) Who is calling? (verify the token with Supabase)
[$st, $caller] = sb('GET', '/auth/v1/user', $token, null, [], $SB_ANON);
if ($st !== 200 || empty($caller['id'])) out(false, 'Session expired. Please log in again.');

// 2) Caller must be the OWNER
[$st, $rows] = sb('GET', '/rest/v1/profiles?id=eq.' . rawurlencode($caller['id']) . '&select=is_owner');
if ($st !== 200 || empty($rows[0]['is_owner'])) out(false, 'Only the owner can change login emails.');

// 3) Target must exist
[$st, $rows] = sb('GET', '/rest/v1/profiles?id=eq.' . rawurlencode($userId) . '&select=id,email');
if ($st !== 200 || empty($rows[0])) out(false, 'User not found.');
$oldEmail = $rows[0]['email'] ?? null;
if ($oldEmail && strtolower($oldEmail) === $newEmail) out(false, 'This is already the current email.');

// 3b) New email must not already belong to another wallet account
try {
    $stmt = $conn->prepare("SELECT id FROM wallet_users WHERE email = ? AND COALESCE(supabase_uid::text, '') <> ?");
    $stmt->execute([$newEmail, $userId]);
    if ($stmt->fetch()) out(false, 'This email is already used by another wallet account.');
} catch (PDOException $e) {
    out(false, 'Database check failed.');
}

// 4) Change the login email (no confirmation mail needed — admin-set)
[$st, $res] = sb('PUT', '/auth/v1/admin/users/' . $userId, null, ['email' => $newEmail, 'email_confirm' => true]);
if ($st < 200 || $st >= 300) {
    $m = strtolower(json_encode($res));
    if (strpos($m, 'already') !== false || strpos($m, 'exists') !== false || strpos($m, 'registered') !== false) {
        out(false, 'This email is already used by another account.');
    }
    out(false, 'Could not change login email.', ['debug' => $res]);
}

// 5) Keep profiles.email in sync (roll back the login email if this fails)
[$st2, $res2] = sb('PATCH', '/rest/v1/profiles?id=eq.' . rawurlencode($userId), null, ['email' => $newEmail], ['Prefer: return=minimal']);
if ($st2 < 200 || $st2 >= 300) {
    if ($oldEmail) sb('PUT', '/auth/v1/admin/users/' . $userId, null, ['email' => $oldEmail, 'email_confirm' => true]);
    out(false, 'Could not update profile email, change was rolled back.', ['debug' => $res2]);
}

// 6) These tables also store the user's email — move them to the new email in ONE
//    transaction (wallet_users is the one used to find the wallet). Roll everything
//    back (login + profile too) if any of them fails.
//    NOT touched on purpose: wallet_balance_adjustments (old audit log) and
//    giveaway_registrations (form data submitted at that time).
if ($oldEmail) {
    try {
        $conn->beginTransaction();
        $stmt = $conn->prepare("UPDATE wallet_users SET email = ? WHERE supabase_uid::text = ? OR email = ?");
        $stmt->execute([$newEmail, $userId, $oldEmail]);
        foreach (['wallet_deposit_requests', 'wallet_withdraw_requests'] as $tbl) {
            $stmt = $conn->prepare("UPDATE $tbl SET email = ? WHERE email = ?");
            $stmt->execute([$newEmail, $oldEmail]);
        }
        $conn->commit();
    } catch (Exception $e) {
        if ($conn->inTransaction()) $conn->rollBack();
        sb('PATCH', '/rest/v1/profiles?id=eq.' . rawurlencode($userId), null, ['email' => $oldEmail], ['Prefer: return=minimal']);
        sb('PUT', '/auth/v1/admin/users/' . $userId, null, ['email' => $oldEmail, 'email_confirm' => true]);
        out(false, 'Could not move wallet data to the new email, change was rolled back.');
    }
}

out(true, 'Email changed.', ['email' => $newEmail]);
