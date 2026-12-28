<?php
require_once __DIR__ . '/db.php';
header('Cache-Control: no-store, private');
$user = requireAuth();
if (!empty($user['mustChangePassword'])) {
    jsonResponse(['success' => false, 'message' => 'Change your temporary password first.'], 423);
}
$role = (string)($user['role'] ?? '');
$rawFacility = trim((string)($user['institutionId'] ?? $user['institution_id'] ?? ''));
$facilityId = defaultServingInstitutionId();
if (in_array($role, ['STAFF', 'ADMIN', 'LAB_TECHNICIAN'], true)) {
    $facilityId = requireInventoryInstitutionId($user);
} elseif (preg_match('/^[1-9][0-9]*$/', $rawFacility)) {
    $facilityId = (int)$rawFacility;
} elseif (strtoupper($rawFacility) === 'FUSST-BB') {
    $facilityId = 1;
}
$secret = (string)getenv('SBB_SOCKET_SECRET');
if ($secret === '') jsonResponse(['success' => false, 'message' => 'Live updates are not configured.'], 503);
$payload = [
    'userId' => (int)($user['userId'] ?? $user['user_id'] ?? 0),
    'role' => $role,
    'facilityId' => $facilityId,
    'institutionId' => $rawFacility,
    'exp' => time() + 60
];
$encode = static function ($value) { return rtrim(strtr(base64_encode($value), '+/', '-_'), '='); };
$body = $encode(json_encode($payload));
$signature = $encode(hash_hmac('sha256', $body, $secret, true));
jsonResponse(['success' => true, 'ticket' => $body . '.' . $signature, 'expiresIn' => 60]);
