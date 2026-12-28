<?php
// api/db.php - Database connection for Smart Blood Bank

// Start PHP session cleanly
if (session_status() === PHP_SESSION_NONE) {
    @session_start();
}

/**
 * Returns an active MySQLi database connection.
 * Automatically detects whether 'smart blood bank' (with space) or 'smart_blood_bank' (with underscore)
 * contains the project tables, handles WAMP ports (3306, 3307, 3308), and auto-creates tables if missing.
 */
function getDb() {
    static $conn = null;
    if ($conn !== null && @$conn->ping()) {
        return $conn;
    }

    $host = '127.0.0.1';
    $user = 'root';
    $pass = '';
    
    // WAMP ports (3306 default MySQL, 3307/3308 MariaDB/MySQL alternate)
    $ports = [3306, 3307, 3308];
    // A database override is useful for isolated integration tests and deployments.
    // When set, fail closed instead of falling back to a different Smart Blood Bank DB.
    $dbOverride = trim((string)getenv('SBB_DB_NAME'));
    // Notice: 'smart blood bank' (with space) is where tables were created in phpMyAdmin
    $dbCandidates = $dbOverride !== '' ? [$dbOverride] : ['smart blood bank', 'smart_blood_bank'];

    $lastError = '';

    // Pass 1: Look for a database that already has the `users` table
    foreach ($ports as $port) {
        foreach ($dbCandidates as $dbName) {
            try {
                $testConn = @new mysqli($host, $user, $pass, $dbName, $port);
                if (!$testConn->connect_error) {
                    $tblCheck = @$testConn->query("SHOW TABLES LIKE 'users'");
                    if ($tblCheck && $tblCheck->num_rows > 0) {
                        $testConn->set_charset('utf8mb4');
                        $conn = $testConn;
                        ensureTablesExist($conn);
                        requireTransactionalTables($conn);
                        $conn->autocommit(false);
                        $GLOBALS['SBB_DB_CONNECTION'] = $conn;
                        return $conn;
                    }
                }
            } catch (Throwable $e) {
                $lastError = $e->getMessage();
            }
        }
    }

    // Pass 2: Connect to any existing smart blood bank DB or create it
    foreach ($ports as $port) {
        foreach ($dbCandidates as $dbName) {
            try {
                $testConn = @new mysqli($host, $user, $pass, $dbName, $port);
                if (!$testConn->connect_error) {
                    $testConn->set_charset('utf8mb4');
                    $conn = $testConn;
                    ensureTablesExist($conn);
                    requireTransactionalTables($conn);
                    $conn->autocommit(false);
                    $GLOBALS['SBB_DB_CONNECTION'] = $conn;
                    return $conn;
                }
                $lastError = $testConn->connect_error;
            } catch (Throwable $e) {
                $lastError = $e->getMessage();
            }
        }

        // Pass 3: Inspect SHOW DATABASES for any wildcard match
        try {
            if ($dbOverride !== '') break;
            $rootConn = @new mysqli($host, $user, $pass, '', $port);
            if (!$rootConn->connect_error) {
                $res = $rootConn->query("SHOW DATABASES LIKE 'smart%blood%bank'");
                if ($res && $res->num_rows > 0) {
                    $row = $res->fetch_array();
                    $matchedDb = $row[0];
                    $rootConn->select_db($matchedDb);
                    $rootConn->set_charset('utf8mb4');
                    $conn = $rootConn;
                    ensureTablesExist($conn);
                    requireTransactionalTables($conn);
                    $conn->autocommit(false);
                    $GLOBALS['SBB_DB_CONNECTION'] = $conn;
                    return $conn;
                }
            }
        } catch (Throwable $e) {
            $lastError = $e->getMessage();
        }
    }

    // If still not connected, output error JSON
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Database connection failed: ' . ($lastError ?: 'Unable to connect to MySQL on localhost:3306. Please ensure WAMP is running (green icon).')
    ]);
    exit;
}

/** Reject writes unless every core mutable table can participate in transactions. */
function requireTransactionalTables($conn) {
    $required = ['users', 'contact_messages', 'donors', 'donor_profiles', 'donation_appointments', 'blood_units', 'blood_requests', 'transactions', 'audit_logs', 'settings'];
    $escaped = array_map(function ($name) use ($conn) {
        return "'" . $conn->real_escape_string($name) . "'";
    }, $required);
    $result = @$conn->query(
        "SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES " .
        "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (" . implode(',', $escaped) . ")"
    );
    $engines = [];
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $engines[$row['TABLE_NAME']] = strtoupper((string)$row['ENGINE']);
        }
    }
    $invalid = [];
    foreach ($required as $table) {
        $engine = $engines[$table] ?? null;
        if ($engine !== 'INNODB') {
            $invalid[] = $table . ' (' . ($engine ?: 'missing') . ')';
        }
    }
    if ($invalid) {
        http_response_code(503);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode([
            'success' => false,
            'message' => 'Transactional storage is required before the application can accept changes. Import database-transactional-engines.sql. Tables needing migration: ' . implode(', ', $invalid) . '.'
        ]);
        exit;
    }
}
/**
 * Ensures essential tables exist in the connected database.
 */
function ensureTablesExist($conn) {
    @$conn->query("CREATE TABLE IF NOT EXISTS `users` (
      `user_id` int NOT NULL AUTO_INCREMENT,
      `username` varchar(50) NOT NULL UNIQUE,
      `full_name` varchar(60) NOT NULL,
      `email` varchar(120) NOT NULL UNIQUE,
      `phone` varchar(20) DEFAULT NULL,
      `password_hash` varchar(255) NOT NULL,
      `must_change_password` tinyint(1) NOT NULL DEFAULT 0,
      `role` enum('ADMIN','STAFF','LAB_TECHNICIAN','HOSPITAL_REQUESTER','USER') NOT NULL,
      `blood_group` varchar(8) DEFAULT NULL,
      `institution_id` varchar(12) NOT NULL,
      `institution_verified` tinyint(1) NOT NULL DEFAULT 0,
      `approval_status` enum('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'APPROVED',
      `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`user_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    @$conn->query("CREATE TABLE IF NOT EXISTS `contact_messages` (
      `message_id` int NOT NULL AUTO_INCREMENT,
      `full_name` varchar(60) NOT NULL,
      `email` varchar(120) NOT NULL,
      `phone` varchar(20) DEFAULT NULL,
      `role` enum('ADMIN','STAFF','LAB_TECHNICIAN','HOSPITAL_REQUESTER','USER') NOT NULL,
      `subject` varchar(80) NOT NULL,
      `message` varchar(1000) NOT NULL,
      `sent_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`message_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $donorUserColumn = @$conn->query("SHOW COLUMNS FROM `donors` LIKE 'user_id'");
    if ($donorUserColumn && $donorUserColumn->num_rows === 0) {
        @$conn->query("ALTER TABLE `donors` ADD COLUMN `user_id` int DEFAULT NULL AFTER `managed_by`");
    }
    $donorUserIndex = @$conn->query("SHOW INDEX FROM `donors` WHERE Key_name = 'uq_donors_user_id'");
    if ($donorUserIndex && $donorUserIndex->num_rows === 0) {
        @$conn->query("ALTER TABLE `donors` ADD UNIQUE KEY `uq_donors_user_id` (`user_id`)");
    }

    @$conn->query("CREATE TABLE IF NOT EXISTS `donor_profiles` (
      `user_id` int NOT NULL,
      `facility_id` int NOT NULL,
      `blood_group` varchar(16) NOT NULL,
      `profile_status` enum('PENDING','VERIFIED','REJECTED') NOT NULL DEFAULT 'PENDING',
      `consent_at` datetime NOT NULL,
      `donor_id` int DEFAULT NULL,
      `reviewed_by` int DEFAULT NULL,
      `reviewed_at` datetime DEFAULT NULL,
      `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
      `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      PRIMARY KEY (`user_id`),
      UNIQUE KEY `uq_donor_profiles_donor_id` (`donor_id`),
      KEY `idx_donor_profiles_facility_status` (`facility_id`, `profile_status`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    @$conn->query("CREATE TABLE IF NOT EXISTS `donation_appointments` (
      `appointment_id` int NOT NULL AUTO_INCREMENT,
      `donor_id` int NOT NULL,
      `facility_id` int NOT NULL,
      `requested_date` date NOT NULL,
      `requested_time` time NOT NULL,
      `scheduled_date` date DEFAULT NULL,
      `scheduled_time` time DEFAULT NULL,
      `status` enum('PENDING','CONFIRMED','DECLINED','CANCELLED','COMPLETED','NO_SHOW') NOT NULL DEFAULT 'PENDING',
      `staff_note` varchar(300) DEFAULT NULL,
      `reviewed_by` int DEFAULT NULL,
      `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
      `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      PRIMARY KEY (`appointment_id`),
      KEY `idx_donation_appointments_facility_status` (`facility_id`, `status`, `requested_date`),
      KEY `idx_donation_appointments_donor` (`donor_id`, `created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $verifiedColumn = @$conn->query("SHOW COLUMNS FROM `users` LIKE 'institution_verified'");
    if ($verifiedColumn && $verifiedColumn->num_rows === 0) {
        @$conn->query("ALTER TABLE `users` ADD COLUMN `institution_verified` tinyint(1) NOT NULL DEFAULT 0 AFTER `institution_id`");
    }

    $passwordResetColumn = @$conn->query("SHOW COLUMNS FROM `users` LIKE 'must_change_password'");
    if ($passwordResetColumn && $passwordResetColumn->num_rows === 0) {
        @$conn->query("ALTER TABLE `users` ADD COLUMN `must_change_password` tinyint(1) NOT NULL DEFAULT 0 AFTER `password_hash`");
    }

    // Existing accounts remain approved; new role applications use this status.
    $userRoleColumn = @$conn->query("SHOW COLUMNS FROM `users` LIKE 'role'");
    $userRoleType = $userRoleColumn ? (string)($userRoleColumn->fetch_assoc()['Type'] ?? '') : '';
    if ($userRoleType !== '' && strpos($userRoleType, "'USER'") === false) {
        @$conn->query("ALTER TABLE `users` MODIFY `role` enum('ADMIN','STAFF','LAB_TECHNICIAN','HOSPITAL_REQUESTER','USER') NOT NULL");
    }
    $approvalColumn = @$conn->query("SHOW COLUMNS FROM `users` LIKE 'approval_status'");
    if ($approvalColumn && $approvalColumn->num_rows === 0) {
        @$conn->query("ALTER TABLE `users` ADD COLUMN `approval_status` enum('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'APPROVED' AFTER `institution_verified`");
    }
    $contactRoleColumn = @$conn->query("SHOW COLUMNS FROM `contact_messages` LIKE 'role'");
    $contactRoleType = $contactRoleColumn ? (string)($contactRoleColumn->fetch_assoc()['Type'] ?? '') : '';
    if ($contactRoleType !== '' && strpos($contactRoleType, "'USER'") === false) {
        @$conn->query("ALTER TABLE `contact_messages` MODIFY `role` enum('ADMIN','STAFF','LAB_TECHNICIAN','HOSPITAL_REQUESTER','USER') NOT NULL");
    }

    @$conn->query("CREATE TABLE IF NOT EXISTS `audit_logs` (
      `log_id` int NOT NULL AUTO_INCREMENT,
      `user_id` int DEFAULT NULL,
      `action` varchar(80) NOT NULL,
      `entity_id` int DEFAULT NULL,
      `timestamp` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
      `details` varchar(500) DEFAULT NULL,
      PRIMARY KEY (`log_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Older local databases may predate the hospital reference field.
    $requestColumns = @$conn->query("SHOW COLUMNS FROM `blood_requests` LIKE 'patient_ref'");
    if ($requestColumns && $requestColumns->num_rows === 0) {
        @$conn->query("ALTER TABLE `blood_requests` ADD COLUMN `patient_ref` varchar(150) DEFAULT NULL AFTER `request_date`");
    }

    // Assign legacy requests to the installation's default blood-bank facility.
    $servingColumns = @$conn->query("SHOW COLUMNS FROM `blood_requests` LIKE 'serving_institution_id'");
    if ($servingColumns && $servingColumns->num_rows === 0) {
        @$conn->query("ALTER TABLE `blood_requests` ADD COLUMN `serving_institution_id` int NOT NULL DEFAULT 1 AFTER `submitted_by`");
    }

    @$conn->query("CREATE TABLE IF NOT EXISTS `settings` (
      `setting_key` varchar(100) NOT NULL PRIMARY KEY,
      `setting_value` text,
      `updated_by` int DEFAULT NULL,
      `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/**
 * Sends a JSON response with proper headers and exits.
 */
function jsonResponse($data, $statusCode = 200) {
    $conn = $GLOBALS['SBB_DB_CONNECTION'] ?? null;
    if ($conn instanceof mysqli) {
        if ($statusCode >= 400) {
            @$conn->rollback();
        } else {
            @$conn->commit();
            flushRealtimeEvents();
        }
    }
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($data);
    exit;
}

/**
 * Maps display blood group (e.g. O+) to DB enum (e.g. O_POSITIVE).
 */
function toDbBloodGroup($group) {
    $clean = strtoupper(trim((string)$group));
    $map = [
        'O-'  => 'O_NEGATIVE',
        'O+'  => 'O_POSITIVE',
        'A-'  => 'A_NEGATIVE',
        'A+'  => 'A_POSITIVE',
        'B-'  => 'B_NEGATIVE',
        'B+'  => 'B_POSITIVE',
        'AB-' => 'AB_NEGATIVE',
        'AB+' => 'AB_POSITIVE',
    ];
    return $map[$clean] ?? $clean;
}

/**
 * Maps DB enum (e.g. O_POSITIVE) to display blood group (e.g. O+).
 */
function toDisplayBloodGroup($dbGroup) {
    $clean = strtoupper(trim((string)$dbGroup));
    $map = [
        'O_NEGATIVE'  => 'O-',
        'O_POSITIVE'  => 'O+',
        'A_NEGATIVE'  => 'A-',
        'A_POSITIVE'  => 'A+',
        'B_NEGATIVE'  => 'B-',
        'B_POSITIVE'  => 'B+',
        'AB_NEGATIVE' => 'AB-',
        'AB_POSITIVE' => 'AB+',
    ];
    return $map[$clean] ?? $clean;
}

/**
 * Helper to ensure current user is logged in, optionally checking allowed roles.
 */
function requireAuth($allowedRoles = [], $allowPasswordChange = false) {
    if (empty($_SESSION['user'])) {
        jsonResponse(['success' => false, 'message' => 'Authentication required. Please sign in.'], 401);
    }
    $sessionUserId = (int)($_SESSION['user']['userId'] ?? $_SESSION['user']['user_id'] ?? 0);
    if ($sessionUserId > 0) {
        $authConn = getDb();
        $resetCheck = $authConn->prepare('SELECT must_change_password, approval_status, role, institution_id, institution_verified FROM users WHERE user_id = ? LIMIT 1');
        if (!$resetCheck) {
            jsonResponse(['success' => false, 'message' => 'Could not verify account status.'], 503);
        }
        $resetCheck->bind_param('i', $sessionUserId);
        $resetCheck->execute();
        $account = $resetCheck->get_result()->fetch_assoc();
        $resetCheck->close();
        if (!$account) {
            jsonResponse(['success' => false, 'message' => 'This account is no longer available. Please sign in again.'], 401);
        }
        if (($account['approval_status'] ?? 'APPROVED') !== 'APPROVED') {
            unset($_SESSION['user']);
            jsonResponse(['success' => false, 'message' => 'This account is not approved for access.'], 403);
        }
        $_SESSION['user']['role'] = $account['role'];
        $_SESSION['user']['institutionId'] = $account['institution_id'];
        $_SESSION['user']['institutionVerified'] = (bool)$account['institution_verified'];
        $_SESSION['user']['mustChangePassword'] = (bool)$account['must_change_password'];
    }
    if (!empty($allowedRoles)) {
        $userRole = $_SESSION['user']['role'] ?? '';
        if (!in_array($userRole, $allowedRoles, true) && $userRole !== 'ADMIN') {
            jsonResponse(['success' => false, 'message' => 'Access denied for your role (' . $userRole . ').'], 403);
        }
    }
    if (!empty($_SESSION['user']['mustChangePassword']) && !$allowPasswordChange) {
        jsonResponse([
            'success' => false,
            'password_change_required' => true,
            'message' => 'Change your temporary password before using the application.'
        ], 423);
    }
    return $_SESSION['user'];
}

/**
 * Resolve the account's facility to the integer key used by inventory records.
 * The demo account's legacy FUSST-BB label is the existing facility 1 used by
 * the WAMP seed data; unsupported/non-numeric labels fail closed.
 */
function requireInventoryInstitutionId($user) {
    $raw = strtoupper(trim((string)($user['institutionId'] ?? $user['institution_id'] ?? '')));
    if ($raw === 'FUSST-BB') return 1;
    if (preg_match('/^[1-9][0-9]*$/', $raw) && (float)$raw <= 2147483647) {
        return (int)$raw;
    }
    jsonResponse(['success' => false, 'message' => 'Your account is not linked to a supported inventory facility.'], 403);
}

/** Validate donor-selected numeric facilities against this installation's known facilities. */
function isKnownInventoryFacilityId($conn, $facilityId) {
    $facilityId = (int)$facilityId;
    if ($facilityId < 1) return false;
    if ($facilityId === (int)defaultServingInstitutionId()) return true;
    $facilityLabel = (string)$facilityId;
    $stmt = $conn->prepare(
        "SELECT user_id FROM users WHERE role IN ('ADMIN','STAFF','LAB_TECHNICIAN') " .
        "AND (institution_id = ? OR (? = '1' AND UPPER(institution_id) = 'FUSST-BB')) LIMIT 1"
    );
    if (!$stmt) return false;
    $defaultLabel = $facilityLabel;
    $stmt->bind_param('ss', $facilityLabel, $defaultLabel);
    $stmt->execute();
    $known = $stmt->get_result()->num_rows > 0;
    $stmt->close();
    return $known;
}

/** Facility receiving new hospital requests in this single-bank installation. */
function defaultServingInstitutionId() {
    $raw = trim((string)getenv('SBB_DEFAULT_FACILITY_ID'));
    return preg_match('/^[1-9][0-9]*$/', $raw) && (float)$raw <= 2147483647 ? (int)$raw : 1;
}

/** Return both legacy and canonical string labels for donor-manager scoping. */
function userInstitutionCodes($user) {
    $raw = trim((string)($user['institutionId'] ?? $user['institution_id'] ?? ''));
    if ($raw === '') return ['', ''];
    if (strtoupper($raw) === 'FUSST-BB') return ['FUSST-BB', '1'];
    return [$raw, $raw];
}

/**
 * Retrieves request data either from JSON body or $_POST.
 */
function getRequestData() {
    $raw = file_get_contents('php://input');
    if (!empty($raw)) {
        $json = json_decode($raw, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($json)) {
            return $json;
        }
    }
    return $_POST;
}

/** Shared server-side validation rules for values submitted by browser forms. */
function isValidDateValue($value) {
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) return false;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $errors = DateTimeImmutable::getLastErrors();
    return $date !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0)) && $date->format('Y-m-d') === $value;
}

function isValidFullName($value, $minLength = 3, $maxLength = 60) {
    return is_string($value) && preg_match("/^[A-Za-z][A-Za-z .'-]{" . ($minLength - 1) . ',' . ($maxLength - 1) . "}$/", trim($value)) === 1;
}

function isValidPhoneNumber($value, $required = true) {
    if (!is_string($value)) return false;
    $phone = preg_replace('/[\s-]/', '', trim($value));
    if ($phone === '') return !$required;
    return preg_match('/^(?:\\+92|0)3[0-9]{9}$/', $phone) === 1;
}

function isValidPhoneOrEmail($value) {
    if (!is_string($value)) return false;
    $clean = trim($value);
    return isValidPhoneNumber($clean, false) || (strlen($clean) <= 254 && filter_var($clean, FILTER_VALIDATE_EMAIL) !== false);
}

function isDateNoLaterThanToday($value) {
    return isValidDateValue($value) && $value <= (new DateTimeImmutable('now', new DateTimeZone('Asia/Karachi')))->format('Y-m-d');
}

function isValidStrongPassword($value) {
    return is_string($value) && preg_match('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\\d)(?=.*[@$!%*?&#^()_\\-+=.]).{8,64}$/', $value) === 1;
}

function isValidIntegerRange($value, $min, $max) {
    if (!is_int($value) && !is_string($value)) return false;
    $text = (string)$value;
    if (!preg_match('/^(0|[1-9][0-9]*)$/', $text)) return false;
    $number = filter_var($text, FILTER_VALIDATE_INT);
    return $number !== false && $number >= $min && $number <= $max;
}

/**
 * Helper to log actions into audit_logs table if it exists.
 */
function logAudit($conn, $userId, $action, $entityId = null, $details = null) {
    try {
        $stmt = $conn->prepare("INSERT INTO audit_logs (user_id, action, entity_id, timestamp, details) VALUES (?, ?, ?, NOW(), ?)");
        if (!$stmt) {
            jsonResponse(['success' => false, 'message' => 'The change could not be recorded in the audit trail. No changes were saved.'], 500);
        }
        $stmt->bind_param("isis", $userId, $action, $entityId, $details);
        $ok = $stmt->execute();
        $stmt->close();
        if (!$ok) {
            jsonResponse(['success' => false, 'message' => 'The change could not be recorded in the audit trail. No changes were saved.'], 500);
        }
        if ($ok) {
            queueRealtimeAuditEvent($conn, $action, $entityId, (int)$userId);
        }
        return true;
    } catch (Throwable $t) {
        jsonResponse(['success' => false, 'message' => 'The change could not be recorded in the audit trail. No changes were saved.'], 500);
    }
}

/** Queue a non-sensitive live update, published only after jsonResponse commits. */
function queueRealtimeAuditEvent($conn, $action, $entityId, $userId) {
    $topicByAction = [
        'BLOOD_REQUEST_CREATED' => ['orders.changed'], 'HOSPITAL_ORDER_PLACED' => ['orders.changed'],
        'REQUEST_FULFILLED' => ['orders.changed', 'inventory.changed'],
        'REQUEST_PARTIALLY_FULFILLED' => ['orders.changed', 'inventory.changed'],
        'DONATION_LOGGED' => ['inventory.changed', 'lab.changed', 'donors.changed'],
        'DONATION_APPOINTMENT_COMPLETED' => ['appointments.changed', 'donorqueue.changed'],
        'UNIT_AUTO_EXPIRED' => ['inventory.changed'], 'INVENTORY_DELETED' => ['inventory.changed'],
        'UNIT_DISCARDED' => ['inventory.changed'], 'INVENTORY_UPDATED' => ['inventory.changed'],
        'LAB_UNIT_CLEARED' => ['inventory.changed', 'lab.changed'], 'LAB_UNIT_REJECTED' => ['inventory.changed', 'lab.changed'],
        'DONOR_CREATED' => ['donors.changed'], 'DONOR_UPDATED' => ['donors.changed'], 'DONOR_DELETED' => ['donors.changed'],
        'DONOR_PROFILE_SUBMITTED' => ['donorqueue.changed', 'donorportal.changed'],
        'DONOR_PROFILE_UPDATED' => ['donorqueue.changed', 'donorportal.changed'],
        'DONOR_PROFILE_VERIFIED' => ['donorqueue.changed', 'donorportal.changed'],
        'DONOR_PROFILE_REJECTED' => ['donorqueue.changed', 'donorportal.changed'],
        'DONATION_APPOINTMENT_REQUESTED' => ['appointments.changed', 'donorqueue.changed', 'donorportal.changed'],
        'DONATION_APPOINTMENT_CANCELLED' => ['appointments.changed', 'donorqueue.changed', 'donorportal.changed'],
        'DONATION_APPOINTMENT_CONFIRMED' => ['appointments.changed', 'donorqueue.changed', 'donorportal.changed'],
        'DONATION_APPOINTMENT_DECLINED' => ['appointments.changed', 'donorqueue.changed', 'donorportal.changed'],
        'DONATION_APPOINTMENT_NO_SHOW' => ['appointments.changed', 'donorqueue.changed', 'donorportal.changed'],
        'ROLE_APPLICATION_SUBMITTED' => ['accounts.changed'], 'ROLE_APPLICATION_APPROVED' => ['accounts.changed'],
        'ROLE_APPLICATION_REJECTED' => ['accounts.changed'], 'USER_PROVISIONED' => ['accounts.changed'],
        'USER_REGISTERED' => ['accounts.changed'], 'THRESHOLD_UPDATE' => ['dashboard.changed'],
        'PROFILE_UPDATE' => ['profile.changed'], 'ADMIN_PASSWORD_RESET' => ['profile.changed']
    ];
    if (!isset($topicByAction[$action])) return;
    $topicByAction[$action][] = 'audit.changed';
    $user = $_SESSION['user'] ?? [];
    $rawFacility = trim((string)($user['institutionId'] ?? $user['institution_id'] ?? ''));
    $facilityId = (preg_match('/^[1-9][0-9]*$/', $rawFacility) ? (int)$rawFacility : defaultServingInstitutionId());
    if (strtoupper($rawFacility) === 'FUSST-BB') $facilityId = 1;
    if (in_array(($user['role'] ?? ''), ['STAFF', 'ADMIN', 'LAB_TECHNICIAN'], true)) {
        $facilityId = preg_match('/^[1-9][0-9]*$/', $rawFacility) ? (int)$rawFacility : (strtoupper($rawFacility) === 'FUSST-BB' ? 1 : defaultServingInstitutionId());
    }
    $targetUserId = 0;
    $hospitalInstitutionId = '';
    if (in_array($action, ['BLOOD_REQUEST_CREATED', 'HOSPITAL_ORDER_PLACED', 'REQUEST_FULFILLED', 'REQUEST_PARTIALLY_FULFILLED'], true)) {
        $lookup = $conn->prepare('SELECT r.serving_institution_id, u.institution_id FROM blood_requests r LEFT JOIN users u ON u.user_id = r.submitted_by WHERE r.request_id = ? LIMIT 1');
        if ($lookup) {
            $requestId = (int)$entityId;
            $lookup->bind_param('i', $requestId);
            $lookup->execute();
            $request = $lookup->get_result()->fetch_assoc();
            $lookup->close();
            if ($request) {
                $facilityId = (int)$request['serving_institution_id'];
                $hospitalInstitutionId = (string)($request['institution_id'] ?? '');
            }
        }
    }
    if (strpos($action, 'DONOR_PROFILE_') === 0) {
        $targetUserId = (int)$entityId;
    } elseif ($action === 'ADMIN_PASSWORD_RESET') {
        $targetUserId = (int)$entityId;
    } elseif (strpos($action, 'DONATION_APPOINTMENT_') === 0) {
        $lookup = $conn->prepare('SELECT dp.user_id, da.facility_id FROM donation_appointments da LEFT JOIN donor_profiles dp ON dp.donor_id = da.donor_id WHERE da.appointment_id = ? LIMIT 1');
        if ($lookup) {
            $appointmentId = (int)$entityId;
            $lookup->bind_param('i', $appointmentId);
            $lookup->execute();
            $appointment = $lookup->get_result()->fetch_assoc();
            $lookup->close();
            if ($appointment) {
                $targetUserId = (int)($appointment['user_id'] ?? 0);
                $facilityId = (int)$appointment['facility_id'];
            }
        }
    }
    foreach ($topicByAction[$action] as $topic) {
        $GLOBALS['SBB_REALTIME_EVENTS'][] = [
            'type' => $topic, 'entityId' => (int)$entityId,
            'facilityId' => $facilityId, 'actorId' => (int)$userId,
            'actorRole' => (string)($user['role'] ?? ''),
            'userId' => (int)$userId, 'targetUserId' => $targetUserId,
            'hospitalInstitutionId' => $hospitalInstitutionId
        ];
    }
}

/** Publish queued notices to the local WebSocket process; failure never blocks saved work. */
function flushRealtimeEvents() {
    $events = $GLOBALS['SBB_REALTIME_EVENTS'] ?? [];
    if (!$events) return;
    unset($GLOBALS['SBB_REALTIME_EVENTS']);
    $secret = (string)getenv('SBB_SOCKET_SECRET');
    if ($secret === '') return;
    $payload = json_encode(['events' => $events]);
    if (!is_string($payload)) return;
    $signature = hash_hmac('sha256', $payload, $secret);
    $context = stream_context_create(['http' => [
        'method' => 'POST', 'timeout' => 0.35, 'ignore_errors' => true,
        'header' => "Content-Type: application/json\r\nX-SBB-Signature: {$signature}\r\n",
        'content' => $payload
    ]]);
    @file_get_contents('http://127.0.0.1:8766/publish', false, $context);
}
