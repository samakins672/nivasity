<?php

require_once __DIR__ . '/../config/fw.php';
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/mail.php';

// Wallet PIN lockout: consecutive wrong PINs before locking, and lock duration.
if (!defined('NIVASITY_WALLET_PIN_MAX_ATTEMPTS')) {
    define('NIVASITY_WALLET_PIN_MAX_ATTEMPTS', 5);
}
if (!defined('NIVASITY_WALLET_PIN_LOCK_MINUTES')) {
    define('NIVASITY_WALLET_PIN_LOCK_MINUTES', 30);
}

if (!function_exists('nivasityWalletLog')) {
    function nivasityWalletLog($message, $context = []) {
        $payload = '[NIVASITY_WALLET] ' . $message;
        if (!empty($context)) {
            $payload .= ' ' . json_encode($context);
        }
        error_log($payload);
    }
}

if (!function_exists('nivasityFormatWalletAmount')) {
    function nivasityFormatWalletAmount($amount) {
        return 'NGN ' . number_format((int)round((float)$amount), 2);
    }
}

if (!function_exists('nivasityGetWalletUserProfile')) {
    function nivasityGetWalletUserProfile($conn, $userId) {
        $userId = (int)$userId;
        if ($userId <= 0) {
            return null;
        }

        $sql = "SELECT id, first_name, last_name, email FROM users WHERE id = $userId LIMIT 1";
        $rs = mysqli_query($conn, $sql);
        if ($rs && mysqli_num_rows($rs) > 0) {
            return mysqli_fetch_assoc($rs);
        }

        return null;
    }
}

if (!function_exists('nivasityUsersHasWalletPinHashColumn')) {
    function nivasityUsersHasWalletPinHashColumn($conn) {
        static $hasColumn = null;

        if ($hasColumn !== null) {
            return $hasColumn;
        }

        $rs = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'wallet_pin_hash'");
        $hasColumn = $rs && mysqli_num_rows($rs) > 0;
        return $hasColumn;
    }
}

if (!function_exists('nivasityUsersHasWalletPinUpdatedAtColumn')) {
    function nivasityUsersHasWalletPinUpdatedAtColumn($conn) {
        static $hasColumn = null;

        if ($hasColumn !== null) {
            return $hasColumn;
        }

        $rs = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'wallet_pin_updated_at'");
        $hasColumn = $rs && mysqli_num_rows($rs) > 0;
        return $hasColumn;
    }
}

if (!function_exists('nivasityWalletPinTokensTableExists')) {
    function nivasityWalletPinTokensTableExists($conn) {
        static $exists = null;

        if ($exists !== null) {
            return $exists;
        }

        $rs = mysqli_query($conn, "SHOW TABLES LIKE 'wallet_pin_tokens'");
        $exists = $rs && mysqli_num_rows($rs) > 0;
        return $exists;
    }
}

if (!function_exists('nivasityWalletPinTokensHasColumn')) {
    function nivasityWalletPinTokensHasColumn($conn, $columnName) {
        static $columns = [];

        if (array_key_exists($columnName, $columns)) {
            return $columns[$columnName];
        }

        $columnNameSafe = mysqli_real_escape_string($conn, (string)$columnName);
        $rs = mysqli_query($conn, "SHOW COLUMNS FROM wallet_pin_tokens LIKE '$columnNameSafe'");
        $columns[$columnName] = $rs && mysqli_num_rows($rs) > 0;
        return $columns[$columnName];
    }
}

if (!function_exists('nivasityWalletFundingTransactionsHasColumn')) {
    function nivasityWalletFundingTransactionsHasColumn($conn, $columnName) {
        static $columns = [];

        if (array_key_exists($columnName, $columns)) {
            return $columns[$columnName];
        }

        $columnNameSafe = mysqli_real_escape_string($conn, (string)$columnName);
        $rs = mysqli_query($conn, "SHOW COLUMNS FROM wallet_funding_transactions LIKE '$columnNameSafe'");
        $columns[$columnName] = $rs && mysqli_num_rows($rs) > 0;
        return $columns[$columnName];
    }
}

if (!function_exists('nivasityWalletPreCreditsTableExists')) {
    function nivasityWalletPreCreditsTableExists($conn) {
        static $exists = null;

        if ($exists !== null) {
            return $exists;
        }

        $rs = mysqli_query($conn, "SHOW TABLES LIKE 'wallet_pre_credits'");
        $exists = $rs && mysqli_num_rows($rs) > 0;
        return $exists;
    }
}

if (!function_exists('nivasityWalletPreCreditsHasColumn')) {
    function nivasityWalletPreCreditsHasColumn($conn, $columnName) {
        static $columns = [];

        if (array_key_exists($columnName, $columns)) {
            return $columns[$columnName];
        }

        if (!nivasityWalletPreCreditsTableExists($conn)) {
            $columns[$columnName] = false;
            return false;
        }

        $columnNameSafe = mysqli_real_escape_string($conn, (string)$columnName);
        $rs = mysqli_query($conn, "SHOW COLUMNS FROM wallet_pre_credits LIKE '$columnNameSafe'");
        $columns[$columnName] = $rs && mysqli_num_rows($rs) > 0;
        return $columns[$columnName];
    }
}

if (!function_exists('nivasityGetWalletPreCreditByReference')) {
    function nivasityGetWalletPreCreditByReference($conn, $reference) {
        $reference = trim((string)$reference);
        if ($reference === '' || !nivasityWalletPreCreditsTableExists($conn)) {
            return null;
        }

        $fields = [
            'id',
            'wallet_id',
            'user_id',
            'provider_reference',
            'amount',
            'status',
        ];

        $optionalFields = [
            'confirmed_amount',
            'confirmed_provider_transaction_id',
            'confirmation_source',
            'reconciliation_note',
            'confirmed_at',
            'confirmed_payload',
        ];

        foreach ($optionalFields as $field) {
            if (nivasityWalletPreCreditsHasColumn($conn, $field)) {
                $fields[] = $field;
            }
        }

        $referenceSafe = mysqli_real_escape_string($conn, $reference);
        $sql = "SELECT " . implode(', ', $fields) . "
                FROM wallet_pre_credits
                WHERE provider_reference = '$referenceSafe'
                LIMIT 1";
        $rs = mysqli_query($conn, $sql);
        if ($rs && mysqli_num_rows($rs) > 0) {
            return mysqli_fetch_assoc($rs);
        }

        return null;
    }
}

if (!function_exists('nivasityReconcileWalletPreCredit')) {
    function nivasityReconcileWalletPreCredit($conn, $reference, $amount, $payload, $source = 'webhook') {
        $reference = trim((string)$reference);
        $amount = (int)round((float)$amount);
        if ($reference === '' || $amount <= 0) {
            return [
                'matched' => false,
            ];
        }

        $preCredit = nivasityGetWalletPreCreditByReference($conn, $reference);
        if (!$preCredit) {
            return [
                'matched' => false,
            ];
        }

        $expectedAmount = (int)($preCredit['amount'] ?? 0);
        $amountMatches = $expectedAmount === $amount;
        $status = $amountMatches ? 'confirmed' : 'amount_disputed';
        $source = trim((string)$source);
        if ($source === '') {
            $source = 'webhook';
        }

        $providerTransactionId = trim((string)($payload['id'] ?? ''));
        $currentNote = trim((string)($preCredit['reconciliation_note'] ?? ''));
        $newNote = $amountMatches
            ? 'Paystack ' . $source . ' confirmed the manual wallet pre-credit reference ' . $reference . '.'
            : 'Paystack ' . $source . ' reported amount ' . $amount . ' for wallet pre-credit reference ' . $reference . ', but the manual pre-credit amount is ' . $expectedAmount . '.';

        if ($currentNote !== '' && stripos($currentNote, $newNote) === false) {
            $newNote = $currentNote . "\n" . $newNote;
        }

        $updates = [
            "status = '" . mysqli_real_escape_string($conn, $status) . "'",
            'updated_at = NOW()',
        ];

        if (nivasityWalletPreCreditsHasColumn($conn, 'confirmed_amount')) {
            $updates[] = 'confirmed_amount = ' . $amount;
        }

        if (nivasityWalletPreCreditsHasColumn($conn, 'confirmed_provider_transaction_id')) {
            $providerTransactionIdSafe = mysqli_real_escape_string($conn, $providerTransactionId);
            $updates[] = $providerTransactionId !== ''
                ? "confirmed_provider_transaction_id = '$providerTransactionIdSafe'"
                : 'confirmed_provider_transaction_id = NULL';
        }

        if (nivasityWalletPreCreditsHasColumn($conn, 'confirmation_source')) {
            $sourceSafe = mysqli_real_escape_string($conn, $source);
            $updates[] = "confirmation_source = '$sourceSafe'";
        }

        if (nivasityWalletPreCreditsHasColumn($conn, 'reconciliation_note')) {
            $newNoteSafe = mysqli_real_escape_string($conn, $newNote);
            $updates[] = "reconciliation_note = '$newNoteSafe'";
        }

        if (nivasityWalletPreCreditsHasColumn($conn, 'confirmed_payload')) {
            $payloadJson = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($payloadJson === false) {
                $payloadJson = '{}';
            }
            $payloadSafe = mysqli_real_escape_string($conn, $payloadJson);
            $updates[] = "confirmed_payload = '$payloadSafe'";
        }

        if (nivasityWalletPreCreditsHasColumn($conn, 'confirmed_at')) {
            $updates[] = $amountMatches
                ? 'confirmed_at = COALESCE(confirmed_at, NOW())'
                : 'confirmed_at = NULL';
        }

        $preCreditId = (int)($preCredit['id'] ?? 0);
        $updateSql = 'UPDATE wallet_pre_credits SET ' . implode(', ', $updates) . ' WHERE id = ' . $preCreditId . ' LIMIT 1';
        if (!mysqli_query($conn, $updateSql)) {
            throw new Exception('Failed to reconcile wallet pre-credit row: ' . mysqli_error($conn));
        }

        return [
            'matched' => true,
            'status' => $status,
            'amount_matches' => $amountMatches,
            'pre_credit' => nivasityGetWalletPreCreditByReference($conn, $reference),
        ];
    }
}

if (!function_exists('nivasityWalletTransfersTableExists')) {
    function nivasityWalletTransfersTableExists($conn) {
        static $exists = null;

        if ($exists !== null) {
            return $exists;
        }

        $rs = mysqli_query($conn, "SHOW TABLES LIKE 'wallet_transfers'");
        $exists = $rs && mysqli_num_rows($rs) > 0;
        return $exists;
    }
}

if (!function_exists('nivasityWalletTransfersHasColumn')) {
    function nivasityWalletTransfersHasColumn($conn, $columnName) {
        static $columns = [];

        if (array_key_exists($columnName, $columns)) {
            return $columns[$columnName];
        }

        $columnNameSafe = mysqli_real_escape_string($conn, (string)$columnName);
        $rs = mysqli_query($conn, "SHOW COLUMNS FROM wallet_transfers LIKE '$columnNameSafe'");
        $columns[$columnName] = $rs && mysqli_num_rows($rs) > 0;
        return $columns[$columnName];
    }
}

if (!function_exists('nivasitySchoolPayableLedgerHasColumn')) {
    function nivasitySchoolPayableLedgerHasColumn($conn, $columnName) {
        static $columns = [];

        if (array_key_exists($columnName, $columns)) {
            return $columns[$columnName];
        }

        $columnNameSafe = mysqli_real_escape_string($conn, (string)$columnName);
        $rs = mysqli_query($conn, "SHOW COLUMNS FROM school_payable_ledger LIKE '$columnNameSafe'");
        $columns[$columnName] = $rs && mysqli_num_rows($rs) > 0;
        return $columns[$columnName];
    }
}

if (!function_exists('nivasityRefundReservationsTableExists')) {
    function nivasityRefundReservationsTableExists($conn) {
        static $exists = null;

        if ($exists !== null) {
            return $exists;
        }

        $rs = mysqli_query($conn, "SHOW TABLES LIKE 'refund_reservations'");
        $exists = $rs && mysqli_num_rows($rs) > 0;
        return $exists;
    }
}

if (!function_exists('nivasityRefundsTableExists')) {
    function nivasityRefundsTableExists($conn) {
        static $exists = null;

        if ($exists !== null) {
            return $exists;
        }

        $rs = mysqli_query($conn, "SHOW TABLES LIKE 'refunds'");
        $exists = $rs && mysqli_num_rows($rs) > 0;
        return $exists;
    }
}

if (!function_exists('nivasityManualBulkPaymentBatchesTableExists')) {
    function nivasityManualBulkPaymentBatchesTableExists($conn) {
        static $exists = null;

        if ($exists !== null) {
            return $exists;
        }

        $rs = mysqli_query($conn, "SHOW TABLES LIKE 'manual_bulk_payment_batches'");
        $exists = $rs && mysqli_num_rows($rs) > 0;
        return $exists;
    }
}

if (!function_exists('nivasityManualBulkPaymentStudentsTableExists')) {
    function nivasityManualBulkPaymentStudentsTableExists($conn) {
        static $exists = null;

        if ($exists !== null) {
            return $exists;
        }

        $rs = mysqli_query($conn, "SHOW TABLES LIKE 'manual_bulk_payment_students'");
        $exists = $rs && mysqli_num_rows($rs) > 0;
        return $exists;
    }
}

if (!function_exists('nivasityIsSuccessfulBulkStudentPurchaseRef')) {
    function nivasityIsSuccessfulBulkStudentPurchaseRef($conn, $refId) {
        static $cache = [];

        $refId = trim((string)$refId);
        if ($refId === '') {
            return false;
        }

        if (array_key_exists($refId, $cache)) {
            return $cache[$refId];
        }

        if (!nivasityManualBulkPaymentStudentsTableExists($conn) || !nivasityManualBulkPaymentBatchesTableExists($conn)) {
            $cache[$refId] = false;
            return $cache[$refId];
        }

        $refIdSafe = mysqli_real_escape_string($conn, $refId);
        $rs = mysqli_query(
            $conn,
            "SELECT 1
             FROM manual_bulk_payment_students mbps
             INNER JOIN manual_bulk_payment_batches mbpb ON mbpb.id = mbps.batch_id
             WHERE mbps.ref_id = '$refIdSafe'
               AND mbpb.payment_status = 'successful'
             LIMIT 1"
        );

        $cache[$refId] = $rs && mysqli_num_rows($rs) > 0;
        return $cache[$refId];
    }
}

if (!function_exists('nivasityRequireWalletPinInfrastructure')) {
    function nivasityRequireWalletPinInfrastructure($conn) {
        if (
            !nivasityUsersHasWalletPinHashColumn($conn)
            || !nivasityUsersHasWalletPinUpdatedAtColumn($conn)
            || !nivasityWalletPinTokensTableExists($conn)
            || !nivasityWalletPinTokensHasColumn($conn, 'verified_at')
            || !nivasityWalletPinTokensHasColumn($conn, 'verification_token_hash')
            || !nivasityWalletPinTokensHasColumn($conn, 'verification_token_expires_at')
        ) {
            throw new Exception('Wallet PIN management is not available until the latest wallet PIN SQL update is applied.');
        }
    }
}

if (!function_exists('nivasityRequireWalletTransferInfrastructure')) {
    function nivasityRequireWalletTransferInfrastructure($conn) {
        if (
            !nivasityWalletTransfersTableExists($conn)
            || !nivasityWalletTransfersHasColumn($conn, 'transfer_reference')
            || !nivasityWalletTransfersHasColumn($conn, 'request_token')
            || !nivasityWalletTransfersHasColumn($conn, 'recipient_lookup_value')
            || !nivasityWalletTransfersHasColumn($conn, 'sender_balance_after')
            || !nivasityWalletTransfersHasColumn($conn, 'recipient_balance_after')
            || !nivasityWalletTransfersHasColumn($conn, 'status')
            || !nivasityWalletTransfersHasColumn($conn, 'completed_at')
        ) {
            throw new Exception('Wallet transfer is not available until the latest wallet transfer SQL update is applied.');
        }
    }
}

if (!function_exists('nivasityIsValidWalletPin')) {
    function nivasityIsValidWalletPin($pin) {
        return preg_match('/^\d{4}$/', (string)$pin) === 1;
    }
}

if (!function_exists('nivasityUserHasWalletPin')) {
    function nivasityUserHasWalletPin($conn, $userId) {
        $userId = (int)$userId;
        if ($userId <= 0 || !nivasityUsersHasWalletPinHashColumn($conn)) {
            return false;
        }

        $sql = "SELECT wallet_pin_hash FROM users WHERE id = $userId LIMIT 1";
        $rs = mysqli_query($conn, $sql);
        if (!$rs || mysqli_num_rows($rs) < 1) {
            return false;
        }

        $row = mysqli_fetch_assoc($rs);
        return trim((string)($row['wallet_pin_hash'] ?? '')) !== '';
    }
}

if (!function_exists('nivasitySendWalletPinCode')) {
    function nivasitySendWalletPinCode($conn, $userId) {
        $userId = (int)$userId;
        if ($userId <= 0) {
            throw new Exception('Authentication required');
        }

        nivasityRequireWalletPinInfrastructure($conn);

        $wallet = nivasityGetUserWallet($conn, $userId);
        if (!$wallet || (int)($wallet['id'] ?? 0) <= 0) {
            throw new Exception('Create your wallet before setting a Wallet PIN');
        }

        $user = nivasityGetWalletUserProfile($conn, $userId);
        if (!$user || empty($user['email'])) {
            throw new Exception('User email address was not found');
        }

        $purpose = nivasityUserHasWalletPin($conn, $userId) ? 'update' : 'create';
        $code = (string)rand(100000, 999999);
        $expiresAt = date('Y-m-d H:i:s', strtotime('+10 minutes'));
        $codeSafe = mysqli_real_escape_string($conn, $code);
        $purposeSafe = mysqli_real_escape_string($conn, $purpose);
        $expiresAtSafe = mysqli_real_escape_string($conn, $expiresAt);

        mysqli_query($conn, "DELETE FROM wallet_pin_tokens WHERE user_id = $userId");
        $insertSql = "INSERT INTO wallet_pin_tokens (user_id, code, purpose, expires_at, created_at) VALUES ($userId, '$codeSafe', '$purposeSafe', '$expiresAtSafe', NOW())";
        if (!mysqli_query($conn, $insertSql)) {
            throw new Exception('Failed to create Wallet PIN verification code: ' . mysqli_error($conn));
        }

        $displayName = trim((string)(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')));
        if ($displayName === '') {
            $displayName = 'there';
        }
        $subject = $purpose === 'create' ? 'Create your Nivasity Wallet PIN' : 'Update your Nivasity Wallet PIN';
        $body = '<p>Hello ' . htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8') . ',</p>'
            . '<p>Your Wallet PIN verification code is <b>' . htmlspecialchars($code, ENT_QUOTES, 'UTF-8') . '</b>.</p>'
            . '<p>This code expires in 10 minutes. Use it to ' . ($purpose === 'create' ? 'create' : 'update') . ' your 4-digit Wallet PIN.</p>'
            . '<p>If you did not request this, please ignore this email.</p><p>Regards,<br><b>Nivasity Team</b></p>';

        $mailStatus = function_exists('sendBrevoMail') ? sendBrevoMail($subject, $body, (string)$user['email']) : sendMail($subject, $body, (string)$user['email']);
        if ($mailStatus !== 'success' && function_exists('sendMail')) {
            $mailStatus = sendMail($subject, $body, (string)$user['email']);
        }
        if ($mailStatus !== 'success') {
            throw new Exception('Failed to send Wallet PIN code to your email');
        }

        return [
            'status' => 'sent',
            'purpose' => $purpose,
            'expires_at' => $expiresAt,
        ];
    }
}

if (!function_exists('nivasitySaveWalletPin')) {
    function nivasityVerifyWalletPinCode($conn, $userId, $code) {
        $userId = (int)$userId;
        $code = trim((string)$code);

        if ($userId <= 0) {
            throw new Exception('Authentication required');
        }

        nivasityRequireWalletPinInfrastructure($conn);

        if (!preg_match('/^\d{6}$/', $code)) {
            throw new Exception('Enter the 6-digit code sent to your email');
        }

        $wallet = nivasityGetUserWallet($conn, $userId);
        if (!$wallet || (int)($wallet['id'] ?? 0) <= 0) {
            throw new Exception('Create your wallet before setting a Wallet PIN');
        }

        $codeSafe = mysqli_real_escape_string($conn, $code);
        $nowSafe = mysqli_real_escape_string($conn, date('Y-m-d H:i:s'));
        $tokenSql = "SELECT * FROM wallet_pin_tokens WHERE user_id = $userId AND code = '$codeSafe' AND consumed_at IS NULL AND expires_at >= '$nowSafe' ORDER BY id DESC LIMIT 1";
        $tokenRs = mysqli_query($conn, $tokenSql);
        if (!$tokenRs || mysqli_num_rows($tokenRs) < 1) {
            throw new Exception('Invalid or expired Wallet PIN code');
        }

        $tokenRow = mysqli_fetch_assoc($tokenRs);
        $verificationToken = bin2hex(random_bytes(24));
        $verificationTokenHash = mysqli_real_escape_string($conn, password_hash($verificationToken, PASSWORD_DEFAULT));
        $verificationTokenExpiresAt = date('Y-m-d H:i:s', strtotime('+10 minutes'));
        $verificationTokenExpiresAtSafe = mysqli_real_escape_string($conn, $verificationTokenExpiresAt);
        $tokenId = (int)($tokenRow['id'] ?? 0);

        $updateSql = "UPDATE wallet_pin_tokens SET verified_at = NOW(), verification_token_hash = '$verificationTokenHash', verification_token_expires_at = '$verificationTokenExpiresAtSafe' WHERE id = $tokenId LIMIT 1";
        if (!mysqli_query($conn, $updateSql)) {
            throw new Exception('Failed to verify Wallet PIN code: ' . mysqli_error($conn));
        }

        return [
            'status' => 'verified',
            'purpose' => (string)($tokenRow['purpose'] ?? (nivasityUserHasWalletPin($conn, $userId) ? 'update' : 'create')),
            'pin_token' => $verificationToken,
            'token_expires_at' => $verificationTokenExpiresAt,
        ];
    }
}

if (!function_exists('nivasitySaveWalletPin')) {
    function nivasitySaveWalletPin($conn, $userId, $pinToken, $pin, $confirmPin) {
        $userId = (int)$userId;
        $pinToken = trim((string)$pinToken);
        $pin = trim((string)$pin);
        $confirmPin = trim((string)$confirmPin);

        if ($userId <= 0) {
            throw new Exception('Authentication required');
        }

        nivasityRequireWalletPinInfrastructure($conn);

        if (!nivasityIsValidWalletPin($pin)) {
            throw new Exception('Wallet PIN must be exactly 4 digits');
        }
        if ($pin !== $confirmPin) {
            throw new Exception('Wallet PIN confirmation does not match');
        }
        if ($pinToken === '') {
            throw new Exception('Wallet PIN verification token is required');
        }

        $wallet = nivasityGetUserWallet($conn, $userId);
        if (!$wallet || (int)($wallet['id'] ?? 0) <= 0) {
            throw new Exception('Create your wallet before setting a Wallet PIN');
        }

        $nowSafe = mysqli_real_escape_string($conn, date('Y-m-d H:i:s'));
        $tokenSql = "SELECT * FROM wallet_pin_tokens WHERE user_id = $userId AND consumed_at IS NULL AND verified_at IS NOT NULL AND verification_token_expires_at >= '$nowSafe' ORDER BY id DESC LIMIT 5";
        $tokenRs = mysqli_query($conn, $tokenSql);
        if (!$tokenRs || mysqli_num_rows($tokenRs) < 1) {
            throw new Exception('Invalid or expired Wallet PIN verification session');
        }

        $verifiedTokenRow = null;
        while ($row = mysqli_fetch_assoc($tokenRs)) {
            $storedHash = (string)($row['verification_token_hash'] ?? '');
            if ($storedHash !== '' && password_verify($pinToken, $storedHash)) {
                $verifiedTokenRow = $row;
                break;
            }
        }

        if (!$verifiedTokenRow) {
            throw new Exception('Invalid or expired Wallet PIN verification session');
        }

        $pinHashSafe = mysqli_real_escape_string($conn, password_hash($pin, PASSWORD_DEFAULT));
        $verifiedTokenId = (int)($verifiedTokenRow['id'] ?? 0);
        mysqli_begin_transaction($conn);
        try {
            $updates = ["wallet_pin_hash = '$pinHashSafe'"];
            if (nivasityUsersHasWalletPinUpdatedAtColumn($conn)) {
                $updates[] = 'wallet_pin_updated_at = NOW()';
            }
            if (nivasityUsersHasWalletPinLockoutColumns($conn)) {
                $updates[] = 'wallet_pin_failed_attempts = 0';
                $updates[] = 'wallet_pin_locked_until = NULL';
            }
            $updateSql = 'UPDATE users SET ' . implode(', ', $updates) . " WHERE id = $userId LIMIT 1";
            if (!mysqli_query($conn, $updateSql)) {
                throw new Exception('Failed to save Wallet PIN: ' . mysqli_error($conn));
            }

            $consumeSql = "UPDATE wallet_pin_tokens SET consumed_at = NOW(), verification_token_hash = NULL, verification_token_expires_at = NULL WHERE id = $verifiedTokenId LIMIT 1";
            if (!mysqli_query($conn, $consumeSql)) {
                throw new Exception('Failed to consume Wallet PIN verification session: ' . mysqli_error($conn));
            }

            mysqli_commit($conn);
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            throw $e;
        }

        return [
            'status' => 'saved',
            'has_pin' => true,
        ];
    }
}

if (!function_exists('nivasitySetWalletPinDirect')) {
    // Web flow: create a PIN without an email code. Changing an existing PIN
    // requires the current PIN; a forgotten PIN goes through nivasitySaveWalletPin (email code).
    function nivasitySetWalletPinDirect($conn, $userId, $pin, $confirmPin, $currentPin = '') {
        $userId = (int)$userId;
        $pin = trim((string)$pin);
        $confirmPin = trim((string)$confirmPin);
        $currentPin = trim((string)$currentPin);

        if ($userId <= 0) {
            throw new Exception('Authentication required');
        }

        nivasityRequireWalletPinInfrastructure($conn);

        if (!nivasityIsValidWalletPin($pin)) {
            throw new Exception('Wallet PIN must be exactly 4 digits');
        }
        if ($pin !== $confirmPin) {
            throw new Exception('Wallet PIN confirmation does not match');
        }

        $wallet = nivasityGetUserWallet($conn, $userId);
        if (!$wallet || (int)($wallet['id'] ?? 0) <= 0) {
            throw new Exception('Create your wallet before setting a Wallet PIN');
        }

        $hadPin = nivasityUserHasWalletPin($conn, $userId);
        if ($hadPin) {
            if ($currentPin === '') {
                throw new Exception('Enter your current Wallet PIN to change it');
            }
            try {
                nivasityVerifyWalletPin($conn, $userId, $currentPin);
            } catch (Throwable $e) {
                // Keep lockout and validation messages; only reword a plain wrong PIN.
                if ($e->getMessage() === 'Incorrect Wallet PIN') {
                    throw new Exception('Current Wallet PIN is incorrect');
                }
                throw $e;
            }
        }

        $pinHashSafe = mysqli_real_escape_string($conn, password_hash($pin, PASSWORD_DEFAULT));
        mysqli_begin_transaction($conn);
        try {
            $updates = ["wallet_pin_hash = '$pinHashSafe'"];
            if (nivasityUsersHasWalletPinUpdatedAtColumn($conn)) {
                $updates[] = 'wallet_pin_updated_at = NOW()';
            }
            if (nivasityUsersHasWalletPinLockoutColumns($conn)) {
                $updates[] = 'wallet_pin_failed_attempts = 0';
                $updates[] = 'wallet_pin_locked_until = NULL';
            }
            $updateSql = 'UPDATE users SET ' . implode(', ', $updates) . " WHERE id = $userId LIMIT 1";
            if (!mysqli_query($conn, $updateSql)) {
                throw new Exception('Failed to save Wallet PIN: ' . mysqli_error($conn));
            }
            if (!mysqli_query($conn, "DELETE FROM wallet_pin_tokens WHERE user_id = $userId")) {
                throw new Exception('Failed to clear Wallet PIN verification codes: ' . mysqli_error($conn));
            }
            mysqli_commit($conn);
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            throw $e;
        }

        return [
            'status' => 'saved',
            'has_pin' => true,
            'purpose' => $hadPin ? 'update' : 'create',
        ];
    }
}

if (!function_exists('nivasityVerifyWalletPin')) {
    function nivasityVerifyWalletPin($conn, $userId, $pin) {
        $userId = (int)$userId;
        $pin = trim((string)$pin);
        if ($userId <= 0) {
            throw new Exception('Authentication required');
        }

        nivasityRequireWalletPinInfrastructure($conn);

        if (!nivasityIsValidWalletPin($pin)) {
            throw new Exception('Enter your 4-digit Wallet PIN to continue');
        }

        $lockoutEnabled = nivasityUsersHasWalletPinLockoutColumns($conn);
        $lockoutSelect = $lockoutEnabled
            ? ', wallet_pin_failed_attempts, wallet_pin_locked_until, NOW() AS db_now'
            : '';
        $sql = "SELECT wallet_pin_hash$lockoutSelect FROM users WHERE id = $userId LIMIT 1";
        $rs = mysqli_query($conn, $sql);
        if (!$rs || mysqli_num_rows($rs) < 1) {
            throw new Exception('Unable to verify Wallet PIN for this user');
        }

        $row = mysqli_fetch_assoc($rs);
        $walletPinHash = (string)($row['wallet_pin_hash'] ?? '');
        if ($walletPinHash === '') {
            throw new Exception('Set up your Wallet PIN before paying with wallet');
        }

        if ($lockoutEnabled) {
            $lockedUntil = (string)($row['wallet_pin_locked_until'] ?? '');
            $dbNow = (string)($row['db_now'] ?? '');
            if ($lockedUntil !== '' && $dbNow !== '' && strtotime($lockedUntil) > strtotime($dbNow)) {
                $minutesLeft = max(1, (int)ceil((strtotime($lockedUntil) - strtotime($dbNow)) / 60));
                throw new Exception(nivasityWalletPinLockedMessage($minutesLeft));
            }
        }

        if (!password_verify($pin, $walletPinHash)) {
            if ($lockoutEnabled) {
                nivasityRecordWalletPinFailure($conn, $userId);
            }
            throw new Exception('Incorrect Wallet PIN');
        }

        if ($lockoutEnabled && ((int)($row['wallet_pin_failed_attempts'] ?? 0) > 0 || !empty($row['wallet_pin_locked_until']))) {
            nivasityResetWalletPinFailures($conn, $userId);
        }

        return true;
    }
}

if (!function_exists('nivasityUsersHasWalletPinLockoutColumns')) {
    function nivasityUsersHasWalletPinLockoutColumns($conn) {
        static $hasColumns = null;

        if ($hasColumns !== null) {
            return $hasColumns;
        }

        $attemptsRs = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'wallet_pin_failed_attempts'");
        $lockedRs = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'wallet_pin_locked_until'");
        $hasColumns = $attemptsRs && mysqli_num_rows($attemptsRs) > 0
            && $lockedRs && mysqli_num_rows($lockedRs) > 0;
        return $hasColumns;
    }
}

if (!function_exists('nivasityWalletPinLockedMessage')) {
    function nivasityWalletPinLockedMessage($minutesLeft) {
        $minutesLeft = max(1, (int)$minutesLeft);
        return 'Too many wrong Wallet PIN attempts. Try again in ' . $minutesLeft
            . ' minute' . ($minutesLeft === 1 ? '' : 's')
            . ', or reset your Wallet PIN with the email code.';
    }
}

if (!function_exists('nivasityRecordWalletPinFailure')) {
    // Counts a wrong PIN; on the Nth consecutive failure the PIN is locked and the counter restarts.
    function nivasityRecordWalletPinFailure($conn, $userId) {
        $userId = (int)$userId;
        $maxAttempts = NIVASITY_WALLET_PIN_MAX_ATTEMPTS;
        $lockMinutes = NIVASITY_WALLET_PIN_LOCK_MINUTES;

        $sql = "UPDATE users SET
                    wallet_pin_locked_until = IF(wallet_pin_failed_attempts + 1 >= $maxAttempts, DATE_ADD(NOW(), INTERVAL $lockMinutes MINUTE), wallet_pin_locked_until),
                    wallet_pin_failed_attempts = IF(wallet_pin_failed_attempts + 1 >= $maxAttempts, 0, wallet_pin_failed_attempts + 1)
                WHERE id = $userId LIMIT 1";
        if (!mysqli_query($conn, $sql)) {
            error_log('[NIVASITY_WALLET_PIN_LOCKOUT] Failed to record PIN failure for user ' . $userId . ': ' . mysqli_error($conn));
            return;
        }

        $rs = mysqli_query($conn, "SELECT wallet_pin_locked_until > NOW() AS is_locked FROM users WHERE id = $userId LIMIT 1");
        $row = $rs ? mysqli_fetch_assoc($rs) : null;
        if ($row && (int)($row['is_locked'] ?? 0) === 1) {
            throw new Exception(nivasityWalletPinLockedMessage($lockMinutes));
        }
    }
}

if (!function_exists('nivasityResetWalletPinFailures')) {
    function nivasityResetWalletPinFailures($conn, $userId) {
        $userId = (int)$userId;
        if ($userId <= 0 || !nivasityUsersHasWalletPinLockoutColumns($conn)) {
            return;
        }

        if (!mysqli_query($conn, "UPDATE users SET wallet_pin_failed_attempts = 0, wallet_pin_locked_until = NULL WHERE id = $userId LIMIT 1")) {
            error_log('[NIVASITY_WALLET_PIN_LOCKOUT] Failed to reset PIN failures for user ' . $userId . ': ' . mysqli_error($conn));
        }
    }
}

if (!function_exists('nivasityIsValidWalletTransferRequestToken')) {
    function nivasityIsValidWalletTransferRequestToken($requestToken) {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9:_-]{15,99}$/', (string)$requestToken) === 1;
    }
}

if (!function_exists('nivasityGenerateWalletTransferReference')) {
    function nivasityGenerateWalletTransferReference() {
        try {
            $suffix = strtoupper(bin2hex(random_bytes(5)));
        } catch (Throwable $e) {
            $suffix = strtoupper(substr(sha1(uniqid((string)mt_rand(), true)), 0, 10));
        }

        return 'nwt_' . date('YmdHis') . '_' . $suffix;
    }
}

if (!function_exists('nivasityNormalizeWalletTransferLookupValue')) {
    function nivasityNormalizeWalletTransferLookupValue($value) {
        return strtolower(trim((string)$value));
    }
}

if (!function_exists('nivasitySanitizeWalletTransferDescription')) {
    function nivasitySanitizeWalletTransferDescription($description, $fallback = 'Wallet transfer') {
        $description = preg_replace('/\s+/', ' ', trim((string)$description));
        if ($description === '') {
            $description = trim((string)$fallback);
        }

        if (strlen($description) > 160) {
            $description = substr($description, 0, 160);
        }

        return $description !== '' ? $description : 'Wallet transfer';
    }
}

if (!function_exists('nivasityResolveStudentWalletTransferRecipient')) {
    function nivasityResolveStudentWalletTransferRecipient($conn, $schoolId, $recipientIdentifier, $excludeUserId = 0) {
        $schoolId = (int)$schoolId;
        $excludeUserId = (int)$excludeUserId;
        $lookupValue = nivasityNormalizeWalletTransferLookupValue($recipientIdentifier);

        if ($schoolId <= 0) {
            throw new Exception('Unable to resolve the sender school for wallet transfer');
        }
        if ($lookupValue === '') {
            throw new Exception('Enter the recipient email or matric number');
        }

        $lookupValueSafe = mysqli_real_escape_string($conn, $lookupValue);
        $excludeSql = $excludeUserId > 0 ? "AND u.id <> $excludeUserId" : '';

        $sql = "SELECT
                    u.id AS user_id,
                    u.first_name,
                    u.last_name,
                    u.email,
                    u.matric_no,
                    u.role,
                    u.status AS user_status,
                    w.id AS wallet_id,
                    w.school_id,
                    w.balance,
                    w.status AS wallet_status
                FROM users u
                INNER JOIN user_wallets w ON w.user_id = u.id
                WHERE u.school = $schoolId
                  AND w.school_id = $schoolId
                  AND u.role IN ('student', 'hoc')
                  AND u.status = 'verified'
                  AND w.status = 'active'
                  $excludeSql
                  AND (
                    LOWER(TRIM(u.email)) = '$lookupValueSafe'
                    OR LOWER(TRIM(COALESCE(u.matric_no, ''))) = '$lookupValueSafe'
                  )
                LIMIT 2";

        $rs = mysqli_query($conn, $sql);
        if (!$rs) {
            throw new Exception('Failed to search for recipient student: ' . mysqli_error($conn));
        }

        if (mysqli_num_rows($rs) < 1) {
            throw new Exception('Recipient student was not found. Use the verified student email or matric number.');
        }

        if (mysqli_num_rows($rs) > 1) {
            throw new Exception('More than one student matched that email or matric number. Use the student email instead.');
        }

        $recipient = mysqli_fetch_assoc($rs);
        $displayName = trim((string)(($recipient['first_name'] ?? '') . ' ' . ($recipient['last_name'] ?? '')));
        if ($displayName === '') {
            $displayName = trim((string)($recipient['email'] ?? 'Student'));
        }

        $recipient['display_name'] = $displayName;
        $recipient['lookup_value'] = $lookupValue;
        return $recipient;
    }
}

if (!function_exists('nivasityTransferWalletToStudent')) {
    function nivasityTransferWalletToStudent($conn, $senderUserId, $recipientIdentifier, $amount, $walletPin, $description = '', $requestToken = '', $sourceChannel = 'web') {
        $senderUserId = (int)$senderUserId;
        $recipientIdentifier = trim((string)$recipientIdentifier);
        $amount = (int)round((float)$amount);
        $walletPin = trim((string)$walletPin);
        $description = trim((string)$description);
        $requestToken = trim((string)$requestToken);
        $sourceChannel = strtolower(trim((string)$sourceChannel));
        $sourceChannel = $sourceChannel !== '' ? $sourceChannel : 'web';

        if ($senderUserId <= 0) {
            throw new Exception('Authentication required');
        }
        if ($amount <= 0) {
            throw new Exception('Transfer amount must be greater than zero');
        }
        if ($recipientIdentifier === '') {
            throw new Exception('Enter the recipient email or matric number');
        }
        if (!nivasityIsValidWalletTransferRequestToken($requestToken)) {
            throw new Exception('Refresh the wallet page and try the transfer again');
        }

        nivasityRequireWalletTransferInfrastructure($conn);
        nivasityVerifyWalletPin($conn, $senderUserId, $walletPin);

        $senderWallet = nivasityGetUserWallet($conn, $senderUserId);
        if (!$senderWallet || (int)($senderWallet['id'] ?? 0) <= 0) {
            throw new Exception('Create your wallet before sending funds');
        }
        if ((string)($senderWallet['status'] ?? 'active') !== 'active') {
            throw new Exception('Your Nivasity Wallet is not active');
        }

        $senderWalletId = (int)($senderWallet['id'] ?? 0);
        $senderSchoolId = (int)($senderWallet['school_id'] ?? 0);
        $recipient = nivasityResolveStudentWalletTransferRecipient($conn, $senderSchoolId, $recipientIdentifier, $senderUserId);
        $recipientUserId = (int)($recipient['user_id'] ?? 0);
        $recipientWalletId = (int)($recipient['wallet_id'] ?? 0);
        if ($recipientWalletId <= 0 || $recipientUserId <= 0) {
            throw new Exception('Recipient student does not have an active wallet yet');
        }
        if ($senderWalletId === $recipientWalletId || $senderUserId === $recipientUserId) {
            throw new Exception('You cannot transfer wallet funds to yourself');
        }

        $recipientDisplayName = trim((string)($recipient['display_name'] ?? 'Student'));
        $senderProfile = nivasityGetWalletUserProfile($conn, $senderUserId) ?: [];
        $senderDisplayName = trim((string)(($senderProfile['first_name'] ?? '') . ' ' . ($senderProfile['last_name'] ?? '')));
        if ($senderDisplayName === '') {
            $senderDisplayName = trim((string)($senderProfile['email'] ?? 'Nivasity user'));
        }

        $senderDescription = nivasitySanitizeWalletTransferDescription($description, 'Wallet transfer to ' . $recipientDisplayName);
        $recipientDescription = nivasitySanitizeWalletTransferDescription('', 'Wallet transfer from ' . $senderDisplayName);
        $lookupValue = nivasityNormalizeWalletTransferLookupValue($recipientIdentifier);
        $transferReference = nivasityGenerateWalletTransferReference();

        $requestTokenSafe = mysqli_real_escape_string($conn, $requestToken);
        $transferReferenceSafe = mysqli_real_escape_string($conn, $transferReference);
        $lookupValueSafe = mysqli_real_escape_string($conn, $lookupValue);
        $recipientNameSafe = mysqli_real_escape_string($conn, $recipientDisplayName);
        $recipientEmailSafe = mysqli_real_escape_string($conn, (string)($recipient['email'] ?? ''));
        $recipientMatricSafe = mysqli_real_escape_string($conn, (string)($recipient['matric_no'] ?? ''));
        $senderDescriptionSafe = mysqli_real_escape_string($conn, $senderDescription);
        $sourceChannelSafe = mysqli_real_escape_string($conn, $sourceChannel);

        mysqli_begin_transaction($conn);
        try {
            $initialMetadataSafe = mysqli_real_escape_string($conn, json_encode([
                'sender_user_id' => $senderUserId,
                'recipient_user_id' => $recipientUserId,
                'recipient_lookup_value' => $lookupValue,
                'recipient_lookup_type' => filter_var($lookupValue, FILTER_VALIDATE_EMAIL) ? 'email' : 'matric_no',
                'initiated_via' => $sourceChannel,
            ]));

            $insertTransferSql = "INSERT INTO wallet_transfers (
                    transfer_reference,
                    request_token,
                    sender_wallet_id,
                    recipient_wallet_id,
                    sender_user_id,
                    recipient_user_id,
                    recipient_lookup_value,
                    recipient_name,
                    recipient_email,
                    recipient_matric_no,
                    amount,
                    currency,
                    status,
                    initiated_via,
                    description,
                    metadata
                ) VALUES (
                    '$transferReferenceSafe',
                    '$requestTokenSafe',
                    $senderWalletId,
                    $recipientWalletId,
                    $senderUserId,
                    $recipientUserId,
                    '$lookupValueSafe',
                    '$recipientNameSafe',
                    '$recipientEmailSafe',
                    '$recipientMatricSafe',
                    $amount,
                    'NGN',
                    'pending',
                    '$sourceChannelSafe',
                    '$senderDescriptionSafe',
                    '$initialMetadataSafe'
                )";

            if (!mysqli_query($conn, $insertTransferSql)) {
                if ((int)mysqli_errno($conn) === 1062) {
                    $existingSql = "SELECT * FROM wallet_transfers WHERE request_token = '$requestTokenSafe' LIMIT 1 FOR UPDATE";
                    $existingRs = mysqli_query($conn, $existingSql);
                    if ($existingRs && mysqli_num_rows($existingRs) > 0) {
                        $existing = mysqli_fetch_assoc($existingRs);
                        if ((int)($existing['sender_user_id'] ?? 0) !== $senderUserId) {
                            throw new Exception('Transfer request token could not be reused for this account');
                        }
                        if ((string)($existing['status'] ?? '') === 'completed') {
                            mysqli_commit($conn);
                            return [
                                'status' => 'success',
                                'already_processed' => true,
                                'transfer_id' => (int)($existing['id'] ?? 0),
                                'transfer_reference' => (string)($existing['transfer_reference'] ?? ''),
                                'amount' => (int)($existing['amount'] ?? 0),
                                'description' => (string)($existing['description'] ?? ''),
                                'wallet_balance_after' => (int)($existing['sender_balance_after'] ?? 0),
                                'recipient' => [
                                    'user_id' => (int)($existing['recipient_user_id'] ?? 0),
                                    'name' => (string)($existing['recipient_name'] ?? ''),
                                    'email' => (string)($existing['recipient_email'] ?? ''),
                                    'matric_no' => (string)($existing['recipient_matric_no'] ?? ''),
                                ],
                            ];
                        }

                        throw new Exception('This wallet transfer is already being processed. Wait a moment and refresh the page.');
                    }
                }

                throw new Exception('Failed to create wallet transfer record: ' . mysqli_error($conn));
            }

            $transferId = (int)mysqli_insert_id($conn);
            $walletIds = [$senderWalletId, $recipientWalletId];
            sort($walletIds, SORT_NUMERIC);
            $walletIdsSql = implode(',', array_map('intval', $walletIds));
            $walletLockSql = "SELECT id, user_id, school_id, balance, status FROM user_wallets WHERE id IN ($walletIdsSql) ORDER BY id ASC FOR UPDATE";
            $walletLockRs = mysqli_query($conn, $walletLockSql);
            if (!$walletLockRs) {
                throw new Exception('Failed to lock wallets for transfer: ' . mysqli_error($conn));
            }

            $lockedWallets = [];
            while ($walletRow = mysqli_fetch_assoc($walletLockRs)) {
                $lockedWallets[(int)($walletRow['id'] ?? 0)] = $walletRow;
            }

            if (!isset($lockedWallets[$senderWalletId]) || !isset($lockedWallets[$recipientWalletId])) {
                throw new Exception('Unable to lock both wallets for transfer');
            }

            $senderWalletRow = $lockedWallets[$senderWalletId];
            $recipientWalletRow = $lockedWallets[$recipientWalletId];

            if ((string)($senderWalletRow['status'] ?? 'active') !== 'active') {
                throw new Exception('Your Nivasity Wallet is not active');
            }
            if ((string)($recipientWalletRow['status'] ?? 'active') !== 'active') {
                throw new Exception('Recipient student wallet is not active');
            }

            $senderBalanceBefore = (int)($senderWalletRow['balance'] ?? 0);
            $recipientBalanceBefore = (int)($recipientWalletRow['balance'] ?? 0);
            if ($senderBalanceBefore < $amount) {
                throw new Exception('Insufficient wallet balance for this transfer');
            }

            $senderBalanceAfter = $senderBalanceBefore - $amount;
            $recipientBalanceAfter = $recipientBalanceBefore + $amount;
            $senderLedgerReference = mysqli_real_escape_string($conn, 'wallet_transfer_out:' . $transferReference);
            $recipientLedgerReference = mysqli_real_escape_string($conn, 'wallet_transfer_in:' . $transferReference);
            $senderLedgerMetadataSafe = mysqli_real_escape_string($conn, json_encode([
                'wallet_transfer_id' => $transferId,
                'transfer_reference' => $transferReference,
                'direction' => 'outbound',
                'counterparty_user_id' => $recipientUserId,
                'counterparty_wallet_id' => $recipientWalletId,
                'counterparty_name' => $recipientDisplayName,
                'request_token' => $requestToken,
                'initiated_via' => $sourceChannel,
            ]));
            $recipientLedgerMetadataSafe = mysqli_real_escape_string($conn, json_encode([
                'wallet_transfer_id' => $transferId,
                'transfer_reference' => $transferReference,
                'direction' => 'inbound',
                'counterparty_user_id' => $senderUserId,
                'counterparty_wallet_id' => $senderWalletId,
                'counterparty_name' => $senderDisplayName,
                'request_token' => $requestToken,
                'initiated_via' => $sourceChannel,
            ]));
            $recipientDescriptionSafe = mysqli_real_escape_string($conn, $recipientDescription);

            $insertSenderLedgerSql = "INSERT INTO wallet_ledger_entries (
                    wallet_id, entry_type, amount, balance_before, balance_after, status,
                    reference, provider_reference, description, metadata
                ) VALUES (
                    $senderWalletId, 'debit', $amount, $senderBalanceBefore, $senderBalanceAfter, 'posted',
                    '$senderLedgerReference', '$transferReferenceSafe', '$senderDescriptionSafe', '$senderLedgerMetadataSafe'
                )";
            if (!mysqli_query($conn, $insertSenderLedgerSql)) {
                throw new Exception('Failed to record sender wallet transfer debit: ' . mysqli_error($conn));
            }

            $insertRecipientLedgerSql = "INSERT INTO wallet_ledger_entries (
                    wallet_id, entry_type, amount, balance_before, balance_after, status,
                    reference, provider_reference, description, metadata
                ) VALUES (
                    $recipientWalletId, 'credit', $amount, $recipientBalanceBefore, $recipientBalanceAfter, 'posted',
                    '$recipientLedgerReference', '$transferReferenceSafe', '$recipientDescriptionSafe', '$recipientLedgerMetadataSafe'
                )";
            if (!mysqli_query($conn, $insertRecipientLedgerSql)) {
                throw new Exception('Failed to record recipient wallet transfer credit: ' . mysqli_error($conn));
            }

            $updateSenderWalletSql = "UPDATE user_wallets SET balance = $senderBalanceAfter, updated_at = NOW() WHERE id = $senderWalletId";
            if (!mysqli_query($conn, $updateSenderWalletSql)) {
                throw new Exception('Failed to debit sender wallet balance: ' . mysqli_error($conn));
            }

            $updateRecipientWalletSql = "UPDATE user_wallets SET balance = $recipientBalanceAfter, updated_at = NOW() WHERE id = $recipientWalletId";
            if (!mysqli_query($conn, $updateRecipientWalletSql)) {
                throw new Exception('Failed to credit recipient wallet balance: ' . mysqli_error($conn));
            }

            $finalMetadataSafe = mysqli_real_escape_string($conn, json_encode([
                'sender_user_id' => $senderUserId,
                'recipient_user_id' => $recipientUserId,
                'sender_name' => $senderDisplayName,
                'recipient_name' => $recipientDisplayName,
                'recipient_lookup_value' => $lookupValue,
                'recipient_lookup_type' => filter_var($lookupValue, FILTER_VALIDATE_EMAIL) ? 'email' : 'matric_no',
                'initiated_via' => $sourceChannel,
                'sender_ledger_reference' => 'wallet_transfer_out:' . $transferReference,
                'recipient_ledger_reference' => 'wallet_transfer_in:' . $transferReference,
            ]));

            $updateTransferSql = "UPDATE wallet_transfers
                                  SET status = 'completed',
                                      sender_balance_before = $senderBalanceBefore,
                                      sender_balance_after = $senderBalanceAfter,
                                      recipient_balance_before = $recipientBalanceBefore,
                                      recipient_balance_after = $recipientBalanceAfter,
                                      description = '$senderDescriptionSafe',
                                      metadata = '$finalMetadataSafe',
                                      completed_at = NOW(),
                                      updated_at = NOW()
                                  WHERE id = $transferId";
            if (!mysqli_query($conn, $updateTransferSql)) {
                throw new Exception('Failed to finalize wallet transfer record: ' . mysqli_error($conn));
            }

            mysqli_commit($conn);

            nivasityWalletLog('Processed wallet transfer', [
                'transfer_id' => $transferId,
                'transfer_reference' => $transferReference,
                'sender_user_id' => $senderUserId,
                'recipient_user_id' => $recipientUserId,
                'amount' => $amount,
                'source_channel' => $sourceChannel,
            ]);

            nivasitySendWalletAlert($conn, $senderUserId, 'debit', [
                'amount' => $amount,
                'balance_after' => $senderBalanceAfter,
                'reference' => $transferReference,
                'description' => $senderDescription,
            ]);
            nivasitySendWalletAlert($conn, $recipientUserId, 'credit', [
                'amount' => $amount,
                'balance_after' => $recipientBalanceAfter,
                'reference' => $transferReference,
                'description' => $recipientDescription,
            ]);

            return [
                'status' => 'success',
                'already_processed' => false,
                'transfer_id' => $transferId,
                'transfer_reference' => $transferReference,
                'amount' => $amount,
                'description' => $senderDescription,
                'wallet_balance_after' => $senderBalanceAfter,
                'recipient' => [
                    'user_id' => $recipientUserId,
                    'name' => $recipientDisplayName,
                    'email' => (string)($recipient['email'] ?? ''),
                    'matric_no' => (string)($recipient['matric_no'] ?? ''),
                ],
            ];
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            throw $e;
        }
    }
}

if (!function_exists('nivasitySendWalletAlert')) {
    function nivasitySendWalletAlert($conn, $userId, $eventType, $payload = []) {
        $userId = (int)$userId;
        if ($userId <= 0) {
            return;
        }

        $user = nivasityGetWalletUserProfile($conn, $userId);
        if (!$user) {
            return;
        }

        $amountText = nivasityFormatWalletAmount($payload['amount'] ?? 0);
        $balanceText = nivasityFormatWalletAmount($payload['balance_after'] ?? 0);
        $reference = trim((string)($payload['reference'] ?? ''));
        $description = trim((string)($payload['description'] ?? ''));
        $displayName = trim((string)(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')));
        if ($displayName === '') {
            $displayName = 'there';
        }

        $title = 'Wallet Update';
        $body = 'Your wallet activity has been updated.';
        $emailSubject = 'Nivasity Wallet Update';
        $emailBody = '<p>Hello ' . htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8') . ',</p>';

        if ($eventType === 'credit') {
            $title = 'Wallet Credited';
            $body = 'Your Nivasity Wallet has been credited with ' . $amountText . '. New balance: ' . $balanceText . '.';
            $emailSubject = 'Nivasity Wallet Credited';
            $emailBody .= '<p>Your Nivasity Wallet has been credited with <b>' . htmlspecialchars($amountText, ENT_QUOTES, 'UTF-8') . '</b>.</p>'
                . '<p>New balance: <b>' . htmlspecialchars($balanceText, ENT_QUOTES, 'UTF-8') . '</b>.</p>';
        } elseif ($eventType === 'refund') {
            $title = 'Wallet Refund Credited';
            $body = 'A refund of ' . $amountText . ' has been credited to your Nivasity Wallet. New balance: ' . $balanceText . '.';
            $emailSubject = 'Nivasity Wallet Refund Credited';
            $emailBody .= '<p>A refund of <b>' . htmlspecialchars($amountText, ENT_QUOTES, 'UTF-8') . '</b> has been credited to your Nivasity Wallet.</p>'
                . '<p>New balance: <b>' . htmlspecialchars($balanceText, ENT_QUOTES, 'UTF-8') . '</b>.</p>';
        } elseif ($eventType === 'debit') {
            $title = 'Wallet Debited';
            $body = 'Your Nivasity Wallet was debited ' . $amountText . '. New balance: ' . $balanceText . '.';
            $emailSubject = 'Nivasity Wallet Debited';
            $emailBody .= '<p>Your Nivasity Wallet was debited <b>' . htmlspecialchars($amountText, ENT_QUOTES, 'UTF-8') . '</b>.</p>'
                . '<p>New balance: <b>' . htmlspecialchars($balanceText, ENT_QUOTES, 'UTF-8') . '</b>.</p>';
        }

        if ($description !== '') {
            $body .= ' ' . $description;
            $emailBody .= '<p>Description: ' . htmlspecialchars($description, ENT_QUOTES, 'UTF-8') . '</p>';
        }
        if ($reference !== '') {
            $emailBody .= '<p>Reference: <b>' . htmlspecialchars($reference, ENT_QUOTES, 'UTF-8') . '</b></p>';
        }
        $emailBody .= '<p>If you did not expect this wallet activity, contact support immediately.</p><p>Regards,<br><b>Nivasity Team</b></p>';

        try {
            notifyUser($conn, $userId, $title, $body, 'wallet', [
                'action' => 'wallet_activity',
                'wallet_event' => $eventType,
                'amount' => (int)($payload['amount'] ?? 0),
                'balance_after' => (int)($payload['balance_after'] ?? 0),
                'reference' => $reference,
                'payment_channel' => 'wallet',
            ]);
        } catch (Throwable $e) {
            nivasityWalletLog('Wallet push notification failed', [
                'user_id' => $userId,
                'event_type' => $eventType,
                'error' => $e->getMessage(),
            ]);
        }

        // Determine whether an email alert should be sent.
        // In-app push notifications (notifyUser) are always dispatched above.
        // For 'debit', we only send an email if it's a student transfer (P2P),
        // suppressing emails for material/order checkout purchases to eliminate duplicate emails.
        $shouldSendEmail = true;
        // Credit and refund emails are paused; the push notification above still goes out.
        if ($eventType === 'credit') {
            $shouldSendEmail = false;
        }
        if ($eventType === 'debit') {
            $isTransfer = !empty($payload['is_transfer']) ||
                          (isset($payload['action']) && $payload['action'] === 'transfer') ||
                          stripos($description, 'transfer') !== false;
            $shouldSendEmail = $isTransfer;
        }

        $email = trim((string)($user['email'] ?? ''));
        if ($shouldSendEmail && $email !== '') {
            try {
                $mailStatus = function_exists('sendBrevoMail') ? sendBrevoMail($emailSubject, $emailBody, $email) : sendMail($emailSubject, $emailBody, $email);
                if ($mailStatus !== 'success' && function_exists('sendMail')) {
                    sendMail($emailSubject, $emailBody, $email);
                }
            } catch (Throwable $e) {
                nivasityWalletLog('Wallet email alert failed', [
                    'user_id' => $userId,
                    'event_type' => $eventType,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}

if (!function_exists('nivasityEnsureSchoolInternalWallet')) {
    function nivasityEnsureSchoolInternalWallet($conn, $schoolId) {
        $schoolId = (int)$schoolId;
        if ($schoolId <= 0) {
            return null;
        }

        $selectSql = "SELECT * FROM school_internal_wallets WHERE school_id = $schoolId LIMIT 1";
        $selectRs = mysqli_query($conn, $selectSql);
        if ($selectRs && mysqli_num_rows($selectRs) > 0) {
            return mysqli_fetch_assoc($selectRs);
        }

        $insertSql = "INSERT INTO school_internal_wallets (school_id) VALUES ($schoolId)";
        if (!mysqli_query($conn, $insertSql)) {
            throw new Exception('Failed to create school internal wallet: ' . mysqli_error($conn));
        }

        $selectRs = mysqli_query($conn, $selectSql);
        if ($selectRs && mysqli_num_rows($selectRs) > 0) {
            return mysqli_fetch_assoc($selectRs);
        }

        throw new Exception('Unable to resolve school internal wallet after creation');
    }
}

if (!function_exists('nivasityManualsHaveSettlementAccount')) {
    /** True once the per-material settlement migration has added manuals.settlement_account_id. */
    function nivasityManualsHaveSettlementAccount($conn) {
        static $ready = null;
        if ($ready === null) {
            $rs = mysqli_query($conn, "SHOW COLUMNS FROM manuals LIKE 'settlement_account_id'");
            $ready = $rs && mysqli_num_rows($rs) > 0;
        }
        return $ready;
    }
}

if (!function_exists('nivasityResolveSettlementAccountForRef')) {
    /**
     * The payout account the materials bought under a payment reference settle to.
     * Returns ['account_id' => int|null, 'mixed' => bool]. null = the school's main account.
     * Checkout only allows one destination per payment, so 'mixed' should never be true;
     * if it is (old carts, manual repairs) the money stays on the main account and the
     * ledger metadata says so, rather than being split silently.
     */
    function nivasityResolveSettlementAccountForRef($conn, $sourceRefId) {
        $result = ['account_id' => null, 'mixed' => false];
        if (!nivasityManualsHaveSettlementAccount($conn)) {
            return $result;
        }
        $refSafe = mysqli_real_escape_string($conn, (string)$sourceRefId);
        $rs = mysqli_query(
            $conn,
            "SELECT DISTINCT COALESCE(m.settlement_account_id, 0) AS account_id
             FROM manuals_bought mb
             INNER JOIN manuals m ON m.id = mb.manual_id
             WHERE mb.ref_id = '$refSafe'"
        );
        $ids = [];
        while ($rs && ($row = mysqli_fetch_assoc($rs))) {
            $ids[] = (int)$row['account_id'];
        }
        if (count($ids) === 1 && $ids[0] > 0) {
            $result['account_id'] = $ids[0];
        } elseif (count($ids) > 1) {
            $result['mixed'] = true;
        }
        return $result;
    }
}

if (!function_exists('nivasityRecordSchoolPayable')) {
    function nivasityRecordSchoolPayable($conn, $payload) {
        $schoolId = (int)($payload['school_id'] ?? 0);
        $sourceRefId = trim((string)($payload['source_ref_id'] ?? ''));
        $payerUserId = (int)($payload['payer_user_id'] ?? 0);
        $sourceMedium = strtoupper(trim((string)($payload['source_medium'] ?? 'NIVASITY')));
        $sourceChannel = strtolower(trim((string)($payload['source_channel'] ?? 'web')));
        $itemSubtotal = (int)round((float)($payload['item_subtotal'] ?? 0));
        $collectedTotal = (int)round((float)($payload['collected_total'] ?? $itemSubtotal));
        $chargeAmount = (int)round((float)($payload['charge_amount'] ?? 0));
        $refundAmount = (int)round((float)($payload['refund_amount'] ?? 0));
        $refundConsumedAmount = (int)round((float)($payload['refund_consumed_amount'] ?? 0));
        $metadata = $payload['metadata'] ?? [];
        $payableAmount = max(0, $itemSubtotal - $refundAmount - $refundConsumedAmount);

        if ($schoolId <= 0 || $payerUserId <= 0 || $sourceRefId === '') {
            return [
                'status' => 'ignored',
                'payable_amount' => 0,
            ];
        }

        $sourceRefSafe = mysqli_real_escape_string($conn, $sourceRefId);
        $existingSql = "SELECT * FROM school_payable_ledger WHERE source_ref_id = '$sourceRefSafe' LIMIT 1";
        $existingRs = mysqli_query($conn, $existingSql);
        if ($existingRs && mysqli_num_rows($existingRs) > 0) {
            $existingRow = mysqli_fetch_assoc($existingRs);
            return [
                'status' => 'exists',
                'payable_amount' => (int)($existingRow['payable_amount'] ?? 0),
                'row' => $existingRow,
            ];
        }

        nivasityEnsureSchoolInternalWallet($conn, $schoolId);

        $mediumSafe = mysqli_real_escape_string($conn, $sourceMedium);
        $channelSafe = mysqli_real_escape_string($conn, $sourceChannel);
        $metadataJson = mysqli_real_escape_string($conn, json_encode($metadata));
        $extraColumns = [];
        $extraValues = [];

        if (nivasitySchoolPayableLedgerHasColumn($conn, 'refund_consumption_source_ref_id')) {
            $refundConsumptionSourceRefId = trim((string)($payload['refund_consumption_source_ref_id'] ?? ''));
            if ($refundConsumptionSourceRefId === '') {
                $extraColumns[] = 'refund_consumption_source_ref_id';
                $extraValues[] = 'NULL';
            } else {
                $refundConsumptionSourceRefSafe = mysqli_real_escape_string($conn, $refundConsumptionSourceRefId);
                $extraColumns[] = 'refund_consumption_source_ref_id';
                $extraValues[] = "'$refundConsumptionSourceRefSafe'";
            }
        }

        if (nivasitySchoolPayableLedgerHasColumn($conn, 'refund_consumed_amount')) {
            $extraColumns[] = 'refund_consumed_amount';
            $extraValues[] = (string)$refundConsumedAmount;
        }

        // Which payout account this payment settles to (NULL = the school's main account).
        if (nivasitySchoolPayableLedgerHasColumn($conn, 'settlement_account_id')) {
            if (array_key_exists('settlement_account_id', $payload)) {
                $settlementAccountId = (int)$payload['settlement_account_id'];
            } else {
                $resolvedAccount = nivasityResolveSettlementAccountForRef($conn, $sourceRefId);
                $settlementAccountId = (int)($resolvedAccount['account_id'] ?? 0);
                if (!empty($resolvedAccount['mixed'])) {
                    $metadata['mixed_settlement_accounts'] = true;
                    $metadataJson = mysqli_real_escape_string($conn, json_encode($metadata));
                }
            }
            $extraColumns[] = 'settlement_account_id';
            $extraValues[] = $settlementAccountId > 0 ? (string)$settlementAccountId : 'NULL';
        }

        $extraColumnsSql = $extraColumns !== [] ? ', ' . implode(', ', $extraColumns) : '';
        $extraValuesSql = $extraValues !== [] ? ', ' . implode(', ', $extraValues) : '';

        $insertSql = "INSERT INTO school_payable_ledger (
                school_id, source_ref_id, payer_user_id, source_medium, source_channel,
                item_subtotal, collected_total, charge_amount, refund_amount, payable_amount, metadata{$extraColumnsSql}
            ) VALUES (
                $schoolId, '$sourceRefSafe', $payerUserId, '$mediumSafe', '$channelSafe',
                $itemSubtotal, $collectedTotal, $chargeAmount, $refundAmount, $payableAmount, '$metadataJson'{$extraValuesSql}
            )";

        if (!mysqli_query($conn, $insertSql)) {
            throw new Exception('Failed to insert school payable ledger row: ' . mysqli_error($conn));
        }

        if ($payableAmount > 0) {
            $updateWalletSql = "UPDATE school_internal_wallets
                                SET current_balance = current_balance + $payableAmount,
                                    pending_payout_balance = pending_payout_balance + $payableAmount,
                                    updated_at = NOW()
                                WHERE school_id = $schoolId";
            if (!mysqli_query($conn, $updateWalletSql)) {
                throw new Exception('Failed to update school internal wallet balance: ' . mysqli_error($conn));
            }
        }

        nivasityWalletLog('Recorded school payable credit', [
            'school_id' => $schoolId,
            'source_ref_id' => $sourceRefId,
            'source_medium' => $sourceMedium,
            'payable_amount' => $payableAmount,
        ]);

        return [
            'status' => 'created',
            'payable_amount' => $payableAmount,
        ];
    }
}

if (!function_exists('nivasityEnsureSchoolPayableForPurchase')) {
    function nivasityEnsureSchoolPayableForPurchase($conn, $payload) {
        $sourceRefId = trim((string)($payload['source_ref_id'] ?? ($payload['ref_id'] ?? '')));
        if ($sourceRefId === '') {
            return [
                'status' => 'ignored',
                'payable_amount' => 0,
            ];
        }

        $sourceRefSafe = mysqli_real_escape_string($conn, $sourceRefId);
        $existingRs = mysqli_query($conn, "SELECT * FROM school_payable_ledger WHERE source_ref_id = '$sourceRefSafe' LIMIT 1");
        if (!$existingRs) {
            throw new Exception('Failed to inspect school payable ledger state: ' . mysqli_error($conn));
        }
        if (mysqli_num_rows($existingRs) > 0) {
            $existingRow = mysqli_fetch_assoc($existingRs);
            return [
                'status' => 'exists',
                'payable_amount' => (int)($existingRow['payable_amount'] ?? 0),
                'row' => $existingRow,
            ];
        }

        if (nivasityIsSuccessfulBulkStudentPurchaseRef($conn, $sourceRefId)) {
            return [
                'status' => 'ignored_bulk_student_ref',
                'payable_amount' => 0,
            ];
        }

        $transactionRs = mysqli_query($conn, "SELECT * FROM transactions WHERE ref_id = '$sourceRefSafe' ORDER BY id DESC LIMIT 1");
        if (!$transactionRs) {
            throw new Exception('Failed to inspect purchase transaction for ledger repair: ' . mysqli_error($conn));
        }
        if (mysqli_num_rows($transactionRs) < 1) {
            return [
                'status' => 'missing_transaction',
                'payable_amount' => 0,
            ];
        }

        $transactionRow = mysqli_fetch_assoc($transactionRs);
        $payerUserId = (int)($payload['payer_user_id'] ?? ($payload['user_id'] ?? 0));
        if ($payerUserId <= 0) {
            $buyerSources = [
                "SELECT buyer AS buyer_id FROM manuals_bought WHERE ref_id = '$sourceRefSafe' ORDER BY id DESC LIMIT 1",
                "SELECT buyer AS buyer_id FROM event_tickets WHERE ref_id = '$sourceRefSafe' ORDER BY id DESC LIMIT 1",
                "SELECT user_id AS buyer_id FROM cart WHERE ref_id = '$sourceRefSafe' ORDER BY id DESC LIMIT 1",
            ];
            foreach ($buyerSources as $sql) {
                $buyerRs = mysqli_query($conn, $sql);
                if ($buyerRs && mysqli_num_rows($buyerRs) > 0) {
                    $buyerRow = mysqli_fetch_assoc($buyerRs);
                    $payerUserId = (int)($buyerRow['buyer_id'] ?? 0);
                    if ($payerUserId > 0) {
                        break;
                    }
                }
            }
        }
        if ($payerUserId <= 0) {
            $payerUserId = (int)($transactionRow['user_id'] ?? 0);
        }

        $schoolId = (int)($payload['school_id'] ?? 0);
        if ($schoolId <= 0) {
            $manualSchoolRs = mysqli_query($conn, "SELECT school_id FROM manuals_bought WHERE ref_id = '$sourceRefSafe' AND school_id IS NOT NULL AND school_id > 0 ORDER BY id DESC LIMIT 1");
            if ($manualSchoolRs && mysqli_num_rows($manualSchoolRs) > 0) {
                $manualSchoolRow = mysqli_fetch_assoc($manualSchoolRs);
                $schoolId = (int)($manualSchoolRow['school_id'] ?? 0);
            }
        }
        if ($schoolId <= 0 && $payerUserId > 0) {
            $userSchoolRs = mysqli_query($conn, "SELECT school FROM users WHERE id = $payerUserId LIMIT 1");
            if ($userSchoolRs && mysqli_num_rows($userSchoolRs) > 0) {
                $userSchoolRow = mysqli_fetch_assoc($userSchoolRs);
                $schoolId = (int)($userSchoolRow['school'] ?? 0);
            }
        }
        if ($schoolId <= 0) {
            $cartSchoolRs = mysqli_query($conn, "SELECT u.school FROM cart c INNER JOIN users u ON u.id = c.user_id WHERE c.ref_id = '$sourceRefSafe' LIMIT 1");
            if ($cartSchoolRs && mysqli_num_rows($cartSchoolRs) > 0) {
                $cartSchoolRow = mysqli_fetch_assoc($cartSchoolRs);
                $schoolId = (int)($cartSchoolRow['school'] ?? 0);
            }
        }

        $sourceMedium = strtoupper(trim((string)($payload['source_medium'] ?? ($transactionRow['medium'] ?? 'NIVASITY'))));
        if ($sourceMedium === '') {
            $sourceMedium = 'NIVASITY';
        }

        $sourceChannel = strtolower(trim((string)($payload['source_channel'] ?? '')));
        if ($sourceChannel === '') {
            $paymentChannel = strtolower(trim((string)($transactionRow['payment_channel'] ?? '')));
            $sourceChannel = $paymentChannel !== '' ? $paymentChannel : 'web';
        }

        $collectedTotal = array_key_exists('collected_total', $payload)
            ? (int)round((float)$payload['collected_total'])
            : (int)round((float)($transactionRow['amount'] ?? 0));
        $chargeAmount = array_key_exists('charge_amount', $payload)
            ? (int)round((float)$payload['charge_amount'])
            : (int)round((float)($transactionRow['charge'] ?? 0));
        $refundAmount = array_key_exists('refund_amount', $payload)
            ? (int)round((float)$payload['refund_amount'])
            : (int)round((float)($transactionRow['refund'] ?? 0));
        $refundConsumedAmount = array_key_exists('refund_consumed_amount', $payload)
            ? (int)round((float)$payload['refund_consumed_amount'])
            : 0;
        $refundConsumptionSourceRefId = trim((string)($payload['refund_consumption_source_ref_id'] ?? ''));
        $refundConsumptionSourceCount = 0;
        $itemSubtotal = array_key_exists('item_subtotal', $payload)
            ? (int)round((float)$payload['item_subtotal'])
            : max(0, $collectedTotal - $chargeAmount);

        if ((!array_key_exists('refund_amount', $payload) || !array_key_exists('refund_consumed_amount', $payload) || $refundConsumptionSourceRefId === '')
            && nivasityRefundReservationsTableExists($conn)
            && nivasityRefundsTableExists($conn)) {
            $reservationRefundRs = mysqli_query(
                $conn,
                "SELECT
                    COALESCE(SUM(rr.amount), 0) AS refund_consumed_amount,
                    COUNT(DISTINCT r.ref_id) AS refund_source_count,
                    MAX(r.ref_id) AS refund_source_ref_id
                 FROM refund_reservations rr
                 INNER JOIN refunds r ON r.id = rr.refund_id
                 WHERE rr.ref_id = '$sourceRefSafe'
                   AND rr.status = 'consumed'"
            );

            if ($reservationRefundRs) {
                $reservationRefundRow = mysqli_fetch_assoc($reservationRefundRs) ?: [];
                $derivedRefundConsumedAmount = (int)round((float)($reservationRefundRow['refund_consumed_amount'] ?? 0));
                $refundConsumptionSourceCount = (int)($reservationRefundRow['refund_source_count'] ?? 0);
                $derivedRefundSourceRefId = trim((string)($reservationRefundRow['refund_source_ref_id'] ?? ''));

                if (!array_key_exists('refund_consumed_amount', $payload)) {
                    $refundConsumedAmount = $derivedRefundConsumedAmount;
                }
                if ($refundConsumptionSourceRefId === '' && $refundConsumptionSourceCount === 1 && $derivedRefundSourceRefId !== '') {
                    $refundConsumptionSourceRefId = $derivedRefundSourceRefId;
                }
            }
        }

        if ($schoolId <= 0 || $payerUserId <= 0) {
            return [
                'status' => 'unresolved',
                'payable_amount' => 0,
            ];
        }

        $metadata = $payload['metadata'] ?? [];
        if (!is_array($metadata)) {
            $metadata = [];
        }
        $metadata['repair_source'] = 'nivasityEnsureSchoolPayableForPurchase';
        $metadata['repaired_from_transaction_id'] = (int)($transactionRow['id'] ?? 0);
        $metadata['repaired_transaction_medium'] = (string)($transactionRow['medium'] ?? '');
        $metadata['repaired_transaction_channel'] = (string)($transactionRow['payment_channel'] ?? '');
        if ($refundConsumedAmount > 0) {
            $metadata['repaired_refund_consumed_amount'] = $refundConsumedAmount;
        }
        if ($refundConsumptionSourceRefId !== '') {
            $metadata['repaired_refund_consumption_source_ref_id'] = $refundConsumptionSourceRefId;
        }
        if ($refundConsumptionSourceCount > 1) {
            $metadata['repaired_refund_consumption_source_count'] = $refundConsumptionSourceCount;
        }

        return nivasityRecordSchoolPayable($conn, [
            'school_id' => $schoolId,
            'source_ref_id' => $sourceRefId,
            'payer_user_id' => $payerUserId,
            'source_medium' => $sourceMedium,
            'source_channel' => $sourceChannel,
            'item_subtotal' => $itemSubtotal,
            'collected_total' => $collectedTotal,
            'charge_amount' => $chargeAmount,
            'refund_amount' => $refundAmount,
            'refund_consumption_source_ref_id' => $refundConsumptionSourceRefId,
            'refund_consumed_amount' => $refundConsumedAmount,
            'metadata' => $metadata,
        ]);
    }
}

if (!function_exists('nivasityListMissingSchoolPayableRefs')) {
    function nivasityListMissingSchoolPayableRefs($conn, $options = []) {
        $olderThanMinutes = max(1, (int)($options['older_than_minutes'] ?? 10));
        $limit = (int)($options['limit'] ?? 0);
        $refId = trim((string)($options['ref_id'] ?? ''));
        $schoolId = (int)($options['school_id'] ?? 0);
        $trackedFrom = '2026-04-18 20:00:00';
        $trackedFromSafe = mysqli_real_escape_string($conn, $trackedFrom);

        $where = [
            "t.status = 'successful'",
            "COALESCE(t.ref_id, '') <> ''",
            "l.id IS NULL",
            "t.created_at >= '$trackedFromSafe'",
            "t.created_at <= DATE_SUB(NOW(), INTERVAL $olderThanMinutes MINUTE)",
            "COALESCE(t.transaction_context, '') <> 'wallet_funding'",
            "(
                COALESCE(t.transaction_context, '') = 'purchase'
                OR COALESCE(t.payment_channel, '') = 'gateway'
                OR EXISTS (SELECT 1 FROM manuals_bought mb WHERE mb.ref_id = t.ref_id LIMIT 1)
                OR EXISTS (SELECT 1 FROM event_tickets et WHERE et.ref_id = t.ref_id LIMIT 1)
                OR EXISTS (SELECT 1 FROM cart c WHERE c.ref_id = t.ref_id LIMIT 1)
            )",
        ];

        if (nivasityManualBulkPaymentStudentsTableExists($conn) && nivasityManualBulkPaymentBatchesTableExists($conn)) {
            $where[] = "NOT EXISTS (
                SELECT 1
                FROM manual_bulk_payment_students mbps
                INNER JOIN manual_bulk_payment_batches mbpb
                    ON mbpb.id = mbps.batch_id
                WHERE mbps.ref_id = t.ref_id
                  AND mbpb.payment_status = 'successful'
                LIMIT 1
            )";
        }

        if ($refId !== '') {
            $refIdSafe = mysqli_real_escape_string($conn, $refId);
            $where[] = "t.ref_id = '$refIdSafe'";
        }

        if ($schoolId > 0) {
            $where[] = "(
                EXISTS (
                    SELECT 1
                    FROM users u
                    WHERE u.id = t.user_id AND u.school = $schoolId
                    LIMIT 1
                )
                OR EXISTS (
                    SELECT 1
                    FROM manuals_bought mb2
                    WHERE mb2.ref_id = t.ref_id AND mb2.school_id = $schoolId
                    LIMIT 1
                )
            )";
        }

        $limitSql = $limit > 0 ? ' LIMIT ' . $limit : '';
        $sql = "SELECT
                    t.ref_id,
                    MAX(t.id) AS transaction_id,
                    MAX(t.user_id) AS user_id,
                    MAX(t.medium) AS medium,
                    MAX(t.payment_channel) AS payment_channel,
                    MAX(t.transaction_context) AS transaction_context,
                    MAX(t.created_at) AS transaction_created_at
                FROM transactions t
                LEFT JOIN school_payable_ledger l ON l.source_ref_id = t.ref_id
                WHERE " . implode(' AND ', $where) . "
                GROUP BY t.ref_id
                ORDER BY MAX(t.created_at) DESC" . $limitSql;
        $rs = mysqli_query($conn, $sql);
        if (!$rs) {
            throw new Exception('Failed to load missing school payable refs: ' . mysqli_error($conn));
        }

        $refs = [];
        while ($row = mysqli_fetch_assoc($rs)) {
            $refs[] = $row;
        }

        return $refs;
    }
}

if (!function_exists('nivasityRunSchoolPayableRepairSweep')) {
    function nivasityRunSchoolPayableRepairSweep($conn, $options = []) {
        $dryRun = !empty($options['dry_run']);
        $trackedFrom = '2026-04-18 20:00:00';
        $refs = nivasityListMissingSchoolPayableRefs($conn, $options);
        $summary = [
            'tracked_from' => $trackedFrom,
            'refs_checked' => count($refs),
            'repaired' => 0,
            'already_present' => 0,
            'unresolved' => 0,
            'missing_transaction' => 0,
            'failed' => 0,
            'dry_run' => $dryRun ? 1 : 0,
        ];
        $results = [];

        foreach ($refs as $row) {
            $refId = trim((string)($row['ref_id'] ?? ''));
            if ($refId === '') {
                continue;
            }

            $result = [
                'ref_id' => $refId,
                'transaction_id' => (int)($row['transaction_id'] ?? 0),
                'user_id' => (int)($row['user_id'] ?? 0),
                'status' => 'pending',
                'message' => '',
            ];

            if ($dryRun) {
                $result['status'] = 'candidate';
                $result['message'] = 'Missing school payable ledger candidate';
                $results[] = $result;
                continue;
            }

            try {
                $repair = nivasityEnsureSchoolPayableForPurchase($conn, [
                    'source_ref_id' => $refId,
                    'payer_user_id' => (int)($row['user_id'] ?? 0),
                    'source_medium' => (string)($row['medium'] ?? 'NIVASITY'),
                    'source_channel' => 'ledger_repair_sweep',
                    'metadata' => [
                        'handler' => 'nivasityRunSchoolPayableRepairSweep',
                        'repair_reason' => 'missing_school_payable_ledger',
                        'transaction_id' => (int)($row['transaction_id'] ?? 0),
                    ],
                ]);

                $repairStatus = (string)($repair['status'] ?? 'created');
                $result['status'] = $repairStatus;
                $result['payable_amount'] = (int)($repair['payable_amount'] ?? 0);
                $result['message'] = $repairStatus === 'created'
                    ? 'School payable ledger repaired'
                    : ($repairStatus === 'exists'
                        ? 'School payable ledger already present'
                        : 'School payable ledger repair completed with non-create status');

                if ($repairStatus === 'created') {
                    $summary['repaired']++;
                } elseif ($repairStatus === 'exists') {
                    $summary['already_present']++;
                } elseif ($repairStatus === 'ignored_bulk_student_ref') {
                    $summary['already_present']++;
                } elseif ($repairStatus === 'unresolved') {
                    $summary['unresolved']++;
                } elseif ($repairStatus === 'missing_transaction') {
                    $summary['missing_transaction']++;
                } else {
                    $summary['failed']++;
                }
            } catch (Throwable $e) {
                $result['status'] = 'error';
                $result['message'] = $e->getMessage();
                $summary['failed']++;
            }

            $results[] = $result;
        }

        return [
            'summary' => $summary,
            'results' => $results,
        ];
    }
}

if (!function_exists('nivasityGetUserWallet')) {
    function nivasityGetUserWallet($conn, $userId) {
        $userId = (int)$userId;
        if ($userId <= 0) {
            return null;
        }

        $sql = "SELECT w.*, va.provider, va.provider_account_id, va.account_name, va.account_number, va.bank_name, va.bank_slug, va.status AS account_status
                FROM user_wallets w
                LEFT JOIN wallet_virtual_accounts va ON va.wallet_id = w.id
                WHERE w.user_id = $userId
                LIMIT 1";
        $rs = mysqli_query($conn, $sql);
        if ($rs && mysqli_num_rows($rs) > 0) {
            return mysqli_fetch_assoc($rs);
        }

        return null;
    }
}

if (!function_exists('nivasityGetWalletDashboardPayload')) {
    function nivasityGetWalletDashboardPayload($conn, $userId, $limit = 25) {
        $userId = (int)$userId;
        $limit = (int)$limit;
        if ($limit <= 0) {
            $limit = 25;
        }

        $wallet = nivasityGetUserWallet($conn, $userId);
        $hasWalletPin = $wallet ? nivasityUserHasWalletPin($conn, $userId) : false;
        $entries = [];
        $creditsTotal = 0;
        $debitsTotal = 0;

        if ($wallet && (int)($wallet['id'] ?? 0) > 0) {
            $walletId = (int)$wallet['id'];
            $entriesQuery = mysqli_query($conn, "SELECT * FROM wallet_ledger_entries WHERE wallet_id = $walletId ORDER BY created_at DESC, id DESC LIMIT $limit");
            if ($entriesQuery) {
                while ($entry = mysqli_fetch_assoc($entriesQuery)) {
                    $entryType = strtolower((string)($entry['entry_type'] ?? 'adjustment'));
                    $amount = (int)($entry['amount'] ?? 0);
                    $isCreditLike = in_array($entryType, ['credit', 'refund'], true);
                    if ($isCreditLike) {
                        $creditsTotal += $amount;
                    } elseif (in_array($entryType, ['debit', 'fee'], true)) {
                        $debitsTotal += $amount;
                    }

                    $entry['display_reference'] = (string)($entry['provider_reference'] ?: $entry['reference']);
                    $entry['display_date'] = !empty($entry['created_at']) ? date('j M, Y h:i a', strtotime((string)$entry['created_at'])) : '';
                    $entry['badge_class'] = $isCreditLike ? 'bg-success' : (in_array($entryType, ['debit', 'fee'], true) ? 'bg-danger' : 'bg-secondary');
                    $entry['amount_class'] = $isCreditLike ? 'text-success' : 'text-danger';
                    $entry['amount_sign'] = $isCreditLike ? '+' : '-';
                    $entries[] = $entry;
                }
            }
        }

        return [
            'wallet' => $wallet,
            'has_pin' => $hasWalletPin,
            'credits_total' => $creditsTotal,
            'debits_total' => $debitsTotal,
            'entries_count' => count($entries),
            'entries' => $entries,
        ];
    }
}

if (!function_exists('nivasityGetWalletTransactionsPayload')) {
    // $filters (optional): type = 'in' | 'out', search = text in description or reference.
    function nivasityGetWalletTransactionsPayload($conn, $userId, $page = 1, $limit = 20, $filters = []) {
        $userId = (int)$userId;
        $page = max(1, (int)$page);
        $limit = (int)$limit;
        if ($limit <= 0) {
            $limit = 20;
        }
        if ($limit > 20) {
            $limit = 20;
        }

        $wallet = nivasityGetUserWallet($conn, $userId);
        $hasWalletPin = $wallet ? nivasityUserHasWalletPin($conn, $userId) : false;
        $transactions = [];
        $pagination = [
            'total' => 0,
            'page' => $page,
            'limit' => $limit,
            'total_pages' => 0,
        ];

        if (!$wallet || (int)($wallet['id'] ?? 0) <= 0) {
            return [
                'wallet' => null,
                'has_wallet' => false,
                'has_pin' => $hasWalletPin,
                'transactions' => $transactions,
                'pagination' => $pagination,
            ];
        }

        $walletId = (int)$wallet['id'];
        $offset = ($page - 1) * $limit;

        $filterSql = '';
        $type = strtolower(trim((string)($filters['type'] ?? '')));
        if ($type === 'in') {
            $filterSql .= " AND entry_type IN ('credit', 'refund')";
        } elseif ($type === 'out') {
            $filterSql .= " AND entry_type IN ('debit', 'fee')";
        }
        $search = trim((string)($filters['search'] ?? ''));
        if ($search !== '') {
            $like = mysqli_real_escape_string($conn, addcslashes($search, '%_\\'));
            $filterSql .= " AND (description LIKE '%$like%' OR reference LIKE '%$like%' OR provider_reference LIKE '%$like%')";
        }

        $countQuery = mysqli_query($conn, "SELECT COUNT(*) AS total FROM wallet_ledger_entries WHERE wallet_id = $walletId$filterSql");
        if ($countQuery) {
            $countRow = mysqli_fetch_assoc($countQuery);
            $pagination['total'] = (int)($countRow['total'] ?? 0);
            $pagination['total_pages'] = $pagination['total'] > 0 ? (int)ceil($pagination['total'] / $limit) : 0;
        }

        $entriesQuery = mysqli_query($conn, "SELECT * FROM wallet_ledger_entries WHERE wallet_id = $walletId$filterSql ORDER BY created_at DESC, id DESC LIMIT $limit OFFSET $offset");
        if ($entriesQuery) {
            while ($entry = mysqli_fetch_assoc($entriesQuery)) {
                $entryType = strtolower((string)($entry['entry_type'] ?? 'adjustment'));
                $amount = (int)($entry['amount'] ?? 0);
                $isCredit = in_array($entryType, ['credit', 'refund'], true);
                $isDebit = in_array($entryType, ['debit', 'fee'], true);
                $direction = $isCredit ? 'credit' : ($isDebit ? 'debit' : 'neutral');

                $items = [];
                $providerRef = trim((string)($entry['provider_reference'] ?? ''));
                if ($entryType === 'debit' && $providerRef !== '' && strpos((string)($entry['reference'] ?? ''), 'wallet_purchase:') === 0) {
                    $refSafe = mysqli_real_escape_string($conn, $providerRef);
                    $itemsRs = mysqli_query($conn, "SELECT mb.manual_id, mb.price, m.title, m.course_code
                        FROM manuals_bought mb
                        JOIN manuals m ON m.id = mb.manual_id
                        WHERE mb.ref_id = '$refSafe' AND mb.buyer = $userId");
                    if ($itemsRs) {
                        while ($itemRow = mysqli_fetch_assoc($itemsRs)) {
                            $items[] = [
                                'id' => (int)$itemRow['manual_id'],
                                'title' => (string)$itemRow['title'],
                                'course_code' => (string)($itemRow['course_code'] ?? ''),
                                'price' => (float)$itemRow['price'],
                                'ref_id' => $providerRef,
                            ];
                        }
                    }
                }

                $transactions[] = [
                    'items' => $items,
                    'id' => (int)($entry['id'] ?? 0),
                    'entry_type' => $entryType,
                    'direction' => $direction,
                    'amount' => $amount,
                    'signed_amount' => $isCredit ? $amount : ($isDebit ? ($amount * -1) : $amount),
                    'status' => (string)($entry['status'] ?? ''),
                    'reference' => (string)($entry['reference'] ?? ''),
                    'provider_reference' => !empty($entry['provider_reference']) ? (string)$entry['provider_reference'] : null,
                    'display_reference' => (string)($entry['provider_reference'] ?: $entry['reference']),
                    'description' => (string)($entry['description'] ?? ''),
                    'balance_before' => (int)($entry['balance_before'] ?? 0),
                    'balance_after' => (int)($entry['balance_after'] ?? 0),
                    'created_at' => (string)($entry['created_at'] ?? ''),
                    'display_date' => !empty($entry['created_at']) ? date('j M, Y h:i a', strtotime((string)$entry['created_at'])) : '',
                ];
            }
        }

        return [
            'wallet' => $wallet,
            'has_wallet' => true,
            'has_pin' => $hasWalletPin,
            'transactions' => $transactions,
            'pagination' => $pagination,
        ];
    }
}

if (!function_exists('nivasityWalletFeeThresholdsTableExists')) {
    function nivasityWalletFeeThresholdsTableExists($conn) {
        static $exists = null;

        if ($exists !== null) {
            return $exists;
        }

        $rs = mysqli_query($conn, "SHOW TABLES LIKE 'wallet_fee_thresholds'");
        $exists = $rs && mysqli_num_rows($rs) > 0;
        return $exists;
    }
}

if (!function_exists('nivasityWalletFeeThresholdsHaveSchoolColumn')) {
    /** True once wallet_fee_thresholds.school_id exists (per-school fee bands). */
    function nivasityWalletFeeThresholdsHaveSchoolColumn($conn) {
        static $ready = null;
        if ($ready === null) {
            $rs = mysqli_query($conn, "SHOW COLUMNS FROM wallet_fee_thresholds LIKE 'school_id'");
            $ready = $rs && mysqli_num_rows($rs) > 0;
        }
        return $ready;
    }
}

if (!function_exists('nivasityWalletFeeScopeSql')) {
    /**
     * Which fee-band set applies to a school: the school's own active bands when it has any
     * (they replace the general set entirely), otherwise the general bands (school_id IS NULL).
     */
    function nivasityWalletFeeScopeSql($conn, $schoolId) {
        $schoolId = (int)$schoolId;
        if (!nivasityWalletFeeThresholdsHaveSchoolColumn($conn)) {
            return '';
        }
        if ($schoolId > 0) {
            $rs = mysqli_query($conn, "SELECT 1 FROM wallet_fee_thresholds WHERE status = 'active' AND school_id = $schoolId LIMIT 1");
            if ($rs && mysqli_num_rows($rs) > 0) {
                return " AND school_id = $schoolId";
            }
        }
        return ' AND school_id IS NULL';
    }
}

if (!function_exists('nivasityGetWalletHandlingFeeBreakdown')) {
    function nivasityGetWalletHandlingFeeBreakdown($conn, $subtotal, $gatewayCharge = null, $schoolId = 0) {
        $subtotal = (int)round((float)$subtotal);
        $gatewayCharge = $gatewayCharge === null ? null : (int)round((float)$gatewayCharge);

        if ($subtotal <= 0) {
            return [
                'subtotal' => 0,
                'charge' => 0,
                'configured_charge' => 0,
                'gateway_charge' => max(0, (int)$gatewayCharge),
                'total_amount' => 0,
            ];
        }

        $configuredCharge = 0;
        if (nivasityWalletFeeThresholdsTableExists($conn)) {
            $subtotalValue = (float)$subtotal;
            $scopeSql = nivasityWalletFeeScopeSql($conn, $schoolId);
            $thresholdSql = "SELECT fee_amount
                             FROM wallet_fee_thresholds
                             WHERE status = 'active'$scopeSql
                               AND min_subtotal <= $subtotalValue
                               AND (max_subtotal IS NULL OR max_subtotal = 0 OR max_subtotal >= $subtotalValue)
                             ORDER BY min_subtotal DESC, id DESC
                             LIMIT 1";
            $thresholdRs = mysqli_query($conn, $thresholdSql);
            if ($thresholdRs && mysqli_num_rows($thresholdRs) > 0) {
                $thresholdRow = mysqli_fetch_assoc($thresholdRs);
                $configuredCharge = max(0, (int)round((float)($thresholdRow['fee_amount'] ?? 0)));
            }
        }

        $effectiveCharge = $configuredCharge;
        if ($gatewayCharge !== null) {
            $gatewayCharge = max(0, $gatewayCharge);
            if ($gatewayCharge <= 0) {
                $effectiveCharge = 0;
            } else {
                $effectiveCharge = $configuredCharge > 0 ? $configuredCharge : max(0, $gatewayCharge);
            }
        }

        return [
            'subtotal' => $subtotal,
            'charge' => $effectiveCharge,
            'configured_charge' => $configuredCharge,
            'gateway_charge' => $gatewayCharge,
            'total_amount' => $subtotal + $effectiveCharge,
        ];
    }
}

if (!function_exists('nivasityPaystackRequest')) {
    function nivasityPaystackRequest($method, $path, $payload = null) {
        if (!defined('PAYSTACK_SECRET_KEY') || PAYSTACK_SECRET_KEY === '') {
            throw new Exception('Paystack secret key is not configured');
        }

        $path = '/' . ltrim((string)$path, '/');
        $url = 'https://api.paystack.co' . $path;
        $encodedPayload = $payload === null ? null : json_encode($payload);

        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => strtoupper((string)$method),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . PAYSTACK_SECRET_KEY,
            ],
        ]);

        if ($encodedPayload !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $encodedPayload);
        }

        $rawBody = curl_exec($curl);
        $curlError = curl_error($curl);
        $statusCode = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        return [
            'ok' => $curlError === '' && $statusCode >= 200 && $statusCode < 300,
            'status_code' => $statusCode,
            'error' => $curlError,
            'raw_body' => $rawBody,
            'data' => is_string($rawBody) ? json_decode($rawBody, true) : null,
        ];
    }
}

if (!function_exists('nivasityIsPaystackTestMode')) {
    function nivasityIsPaystackTestMode() {
        if (!defined('PAYSTACK_SECRET_KEY')) {
            return false;
        }

        return stripos((string)PAYSTACK_SECRET_KEY, 'sk_test_') === 0;
    }
}

if (!function_exists('nivasityGetPaystackDedicatedAccountPreferredBank')) {
    function nivasityGetPaystackDedicatedAccountPreferredBank() {
        return nivasityIsPaystackTestMode() ? 'test-bank' : 'wema-bank';
    }
}

if (!function_exists('nivasityExtractPaystackErrorMessage')) {
    function nivasityExtractPaystackErrorMessage($response, $fallback = 'Paystack request failed') {
        $fallback = trim((string)$fallback);
        $decoded = isset($response['data']) && is_array($response['data']) ? $response['data'] : null;

        if ($decoded && !empty($decoded['message'])) {
            return (string)$decoded['message'];
        }

        if (!empty($response['error'])) {
            return (string)$response['error'];
        }

        if (!empty($response['raw_body'])) {
            return (string)$response['raw_body'];
        }

        return $fallback !== '' ? $fallback : 'Paystack request failed';
    }
}

if (!function_exists('nivasityUsersHasPaystackCustomerCodeColumn')) {
    function nivasityUsersHasPaystackCustomerCodeColumn($conn) {
        static $hasColumn = null;

        if ($hasColumn !== null) {
            return $hasColumn;
        }

        $rs = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'paystack_customer_code'");
        $hasColumn = $rs && mysqli_num_rows($rs) > 0;
        return $hasColumn;
    }
}

if (!function_exists('nivasityUsersHasPaystackCustomerIdColumn')) {
    function nivasityUsersHasPaystackCustomerIdColumn($conn) {
        static $hasColumn = null;

        if ($hasColumn !== null) {
            return $hasColumn;
        }

        $rs = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'paystack_customer_id'");
        $hasColumn = $rs && mysqli_num_rows($rs) > 0;
        return $hasColumn;
    }
}

if (!function_exists('nivasityPersistPaystackCustomerCode')) {
    function nivasityPersistPaystackCustomerCode($conn, $userId, $customerCode) {
        $userId = (int)$userId;
        $customerCode = trim((string)$customerCode);
        if ($userId <= 0 || $customerCode === '' || !nivasityUsersHasPaystackCustomerCodeColumn($conn)) {
            return false;
        }

        $customerCodeSafe = mysqli_real_escape_string($conn, $customerCode);
        $sql = "UPDATE users SET paystack_customer_code = '$customerCodeSafe' WHERE id = $userId LIMIT 1";
        return mysqli_query($conn, $sql) !== false;
    }
}

if (!function_exists('nivasityPersistPaystackCustomerDetails')) {
    function nivasityPersistPaystackCustomerDetails($conn, $userId, $customer) {
        $userId = (int)$userId;
        if ($userId <= 0 || !is_array($customer)) {
            return false;
        }

        $updates = [];

        $customerCode = trim((string)($customer['customer_code'] ?? ''));
        if ($customerCode !== '' && nivasityUsersHasPaystackCustomerCodeColumn($conn)) {
            $customerCodeSafe = mysqli_real_escape_string($conn, $customerCode);
            $updates[] = "paystack_customer_code = '$customerCodeSafe'";
        }

        $customerId = (int)($customer['id'] ?? 0);
        if ($customerId > 0 && nivasityUsersHasPaystackCustomerIdColumn($conn)) {
            $updates[] = "paystack_customer_id = $customerId";
        }

        if (empty($updates)) {
            return false;
        }

        $sql = 'UPDATE users SET ' . implode(', ', $updates) . " WHERE id = $userId LIMIT 1";
        return mysqli_query($conn, $sql) !== false;
    }
}

if (!function_exists('nivasityFetchPaystackCustomer')) {
    function nivasityFetchPaystackCustomer($emailOrCode) {
        $emailOrCode = trim((string)$emailOrCode);
        if ($emailOrCode === '') {
            return null;
        }

        $response = nivasityPaystackRequest('GET', '/customer/' . rawurlencode($emailOrCode));
        if ((int)($response['status_code'] ?? 0) === 404) {
            return null;
        }
        if (!$response['ok']) {
            $message = $response['error'] !== '' ? $response['error'] : (string)($response['raw_body'] ?? 'Unable to fetch Paystack customer');
            throw new Exception('Failed to fetch Paystack customer: ' . $message);
        }

        $decoded = $response['data'];
        if (!is_array($decoded) || !isset($decoded['status']) || $decoded['status'] !== true || empty($decoded['data'])) {
            return null;
        }

        return $decoded['data'];
    }
}

if (!function_exists('nivasityFetchPaystackCustomerByEmail')) {
    function nivasityFetchPaystackCustomerByEmail($email) {
        return nivasityFetchPaystackCustomer($email);
    }
}

if (!function_exists('nivasityNormalizePhoneNumber')) {
    function nivasityNormalizePhoneNumber($phone) {
        $clean = preg_replace('/[^\d+]/', '', (string)$phone);
        if ($clean === '') {
            return '';
        }
        if (strpos($clean, '+') === 0) {
            $clean = substr($clean, 1);
        }
        if (strpos($clean, '234') === 0 && strlen($clean) === 13) {
            return '0' . substr($clean, 3);
        }
        if (strlen($clean) === 10 && in_array($clean[0], ['7', '8', '9'], true)) {
            return '0' . $clean;
        }
        return $clean;
    }
}

if (!function_exists('nivasityCreatePaystackCustomer')) {
    function nivasityCreatePaystackCustomer($user) {
        $phone = nivasityNormalizePhoneNumber($user['phone'] ?? '');
        $payload = [
            'email' => (string)($user['email'] ?? ''),
            'first_name' => (string)($user['first_name'] ?? ''),
            'last_name' => (string)($user['last_name'] ?? ''),
            'phone' => $phone,
        ];

        $response = nivasityPaystackRequest('POST', '/customer', $payload);
        if (!$response['ok']) {
            $message = $response['error'] !== '' ? $response['error'] : (string)($response['raw_body'] ?? 'Unable to create Paystack customer');
            throw new Exception('Failed to create Paystack customer: ' . $message);
        }

        $decoded = $response['data'];
        if (!is_array($decoded) || !isset($decoded['status']) || $decoded['status'] !== true || empty($decoded['data'])) {
            throw new Exception('Unexpected Paystack customer creation response');
        }

        return $decoded['data'];
    }
}

if (!function_exists('nivasityUpdatePaystackCustomer')) {
    function nivasityUpdatePaystackCustomer($customerCode, $user) {
        $customerCode = trim((string)$customerCode);
        if ($customerCode === '') {
            throw new Exception('Unable to update Paystack customer without a customer code');
        }

        $phone = nivasityNormalizePhoneNumber($user['phone'] ?? '');
        $payload = [
            'first_name' => (string)($user['first_name'] ?? ''),
            'last_name' => (string)($user['last_name'] ?? ''),
            'phone' => $phone,
        ];

        $response = nivasityPaystackRequest('PUT', '/customer/' . rawurlencode($customerCode), $payload);
        if (!$response['ok']) {
            $message = nivasityExtractPaystackErrorMessage($response, 'Unable to update Paystack customer');
            throw new Exception('Failed to update Paystack customer: ' . $message);
        }

        $decoded = $response['data'];
        if (!is_array($decoded) || !isset($decoded['status']) || $decoded['status'] !== true || empty($decoded['data'])) {
            throw new Exception('Unexpected Paystack customer update response');
        }

        return $decoded['data'];
    }
}

if (!function_exists('nivasityEnsurePaystackCustomer')) {
    function nivasityEnsurePaystackCustomer($conn, $user) {
        $userId = (int)($user['id'] ?? 0);
        $storedCustomerCode = trim((string)($user['paystack_customer_code'] ?? ''));
        $customer = null;
        $status = 'updated';

        if ($storedCustomerCode !== '') {
            $customer = nivasityFetchPaystackCustomer($storedCustomerCode);
        }

        if (!$customer) {
            $customer = nivasityFetchPaystackCustomerByEmail((string)($user['email'] ?? ''));
        }

        if (!$customer) {
            $customer = nivasityCreatePaystackCustomer($user);
            $status = 'created';
        }

        $customerCode = trim((string)($customer['customer_code'] ?? ''));
        if ($customerCode === '') {
            throw new Exception('Unable to resolve Paystack customer code');
        }

        // Never take over another student's Paystack customer (found by a stored code or an email
        // that student used): renaming it and reusing its account number mixes two people's money
        $codeSafe = mysqli_real_escape_string($conn, $customerCode);
        $takenRs = mysqli_query($conn, "SELECT id FROM users WHERE paystack_customer_code = '$codeSafe' AND id <> $userId LIMIT 1");
        $taken = $takenRs ? mysqli_fetch_assoc($takenRs) : null;
        if (!$taken) {
            $takenRs = mysqli_query($conn, "SELECT w.user_id AS id FROM wallet_virtual_accounts va JOIN user_wallets w ON w.id = va.wallet_id
                                           WHERE va.provider_customer_code = '$codeSafe' AND w.user_id <> $userId LIMIT 1");
            $taken = $takenRs ? mysqli_fetch_assoc($takenRs) : null;
        }
        // A retired duplicate of this student (deactivated, wallet at 0 or none) held this customer,
        // e.g. after an email change retired it: hand the customer and its wallet over instead
        if ($taken) {
            $takenId = (int) $taken['id'];
            $dup = mysqli_fetch_assoc(mysqli_query($conn, "SELECT u.status, w.id AS wallet_id, w.balance FROM users u LEFT JOIN user_wallets w ON w.user_id = u.id WHERE u.id = $takenId LIMIT 1"));
            $ownWallet = mysqli_fetch_assoc(mysqli_query($conn, "SELECT id FROM user_wallets WHERE user_id = $userId LIMIT 1"));
            if ($dup && $dup['status'] === 'deactivated' && (int) ($dup['balance'] ?? 0) === 0 && !$ownWallet) {
                if (!empty($dup['wallet_id'])) {
                    mysqli_query($conn, "UPDATE user_wallets SET user_id = $userId WHERE id = " . (int) $dup['wallet_id'] . " AND user_id = $takenId LIMIT 1");
                }
                mysqli_query($conn, "UPDATE users SET paystack_customer_code = NULL WHERE id = $takenId LIMIT 1");
                error_log("Paystack customer $customerCode (wallet " . ($dup['wallet_id'] ?? 'none') . ") moved from retired user $takenId to user $userId");
                $taken = null;
            }
        }
        if ($taken) {
            error_log("Paystack customer $customerCode belongs to user {$taken['id']}; user $userId was refused it");
            if ($storedCustomerCode === $customerCode) {
                mysqli_query($conn, "UPDATE users SET paystack_customer_code = NULL WHERE id = $userId LIMIT 1");
            }
            throw new Exception('This email is already linked to another Nivasity wallet, so a new account number cannot be created. Ask Bella and the Nivasity team will sort it out.');
        }

        $customer = nivasityUpdatePaystackCustomer($customerCode, $user);
        nivasityPersistPaystackCustomerDetails($conn, $userId, $customer);

        return [
            'status' => $status,
            'customer' => $customer,
        ];
    }
}

if (!function_exists('nivasityFetchDedicatedAccountForCustomer')) {
    function nivasityFetchDedicatedAccountForCustomer($customer, $preferredBank = 'wema-bank') {
        $customerId = (int)($customer['id'] ?? 0);
        $customerCode = trim((string)($customer['customer_code'] ?? ''));
        if ($customerId <= 0 && $customerCode === '') {
            return null;
        }

        if ($customerCode !== '') {
            $freshCustomer = nivasityFetchPaystackCustomer($customerCode);
            $dedicatedAccount = $freshCustomer['dedicated_account'] ?? null;
            $bankSlug = strtolower(trim((string)($dedicatedAccount['bank']['slug'] ?? '')));

            if (is_array($dedicatedAccount) && !empty($dedicatedAccount['account_number']) && ($preferredBank === '' || $bankSlug === strtolower($preferredBank))) {
                return $dedicatedAccount;
            }
        }

        if ($customerId <= 0) {
            return null;
        }

        $queryParams = [
            'customer' => $customerId,
            'active' => 'true',
            'provider_slug' => $preferredBank,
            'perPage' => 100,
        ];

        $query = http_build_query($queryParams);
        $response = nivasityPaystackRequest('GET', '/dedicated_account?' . $query);
        if (!$response['ok']) {
            $message = nivasityExtractPaystackErrorMessage($response, 'Unable to list Paystack dedicated accounts');
            nivasityWalletLog('Paystack dedicated account lookup failed', [
                'customer_id' => $customerId,
                'query' => $queryParams,
                'message' => $message,
            ]);
            return null;
        }

        $decoded = $response['data'];
        if (!is_array($decoded) || !isset($decoded['status']) || $decoded['status'] !== true || !isset($decoded['data']) || !is_array($decoded['data'])) {
            nivasityWalletLog('Paystack dedicated account lookup returned unexpected response', [
                'customer_id' => $customerId,
                'query' => $queryParams,
                'response' => $decoded,
            ]);
            return null;
        }

        foreach ($decoded['data'] as $account) {
            $accountBankSlug = strtolower(trim((string)($account['bank']['slug'] ?? '')));
            $accountCustomerId = (int)($account['customer']['id'] ?? 0);

            if ($accountCustomerId === $customerId && ($preferredBank === '' || $accountBankSlug === strtolower($preferredBank))) {
                return $account;
            }
        }

        return null;
    }
}

if (!function_exists('nivasityCreateDedicatedAccountForCustomer')) {
    function nivasityCreateDedicatedAccountForCustomer($customer, $user, $preferredBank = 'wema-bank') {
        $customerRef = (string)($customer['customer_code'] ?? $customer['id'] ?? '');
        if ($customerRef === '') {
            throw new Exception('Unable to resolve Paystack customer reference for wallet creation');
        }

        $phone = nivasityNormalizePhoneNumber($user['phone'] ?? '');
        $payload = [
            'customer' => $customerRef,
            'preferred_bank' => $preferredBank,
            'first_name' => (string)($user['first_name'] ?? ''),
            'last_name' => (string)($user['last_name'] ?? ''),
            'phone' => $phone,
        ];

        $response = nivasityPaystackRequest('POST', '/dedicated_account', $payload);
        if (!$response['ok']) {
            $message = nivasityExtractPaystackErrorMessage($response, 'Unable to create Paystack dedicated account');
            throw new Exception('Failed to create Paystack dedicated account: ' . $message);
        }

        $decoded = $response['data'];
        if (!is_array($decoded) || !isset($decoded['status']) || $decoded['status'] !== true || empty($decoded['data']['account_number'])) {
            throw new Exception('Unexpected Paystack dedicated account creation response');
        }

        return [
            'account' => $decoded['data'],
            'raw_response' => $decoded,
        ];
    }
}

if (!function_exists('nivasityPersistWalletFromPaystackData')) {
    function nivasityPersistWalletFromPaystackData($conn, $userId, $requestedVia, $user, $walletData, $rawResponse, $accountSource = 'created') {
        $existingWallet = nivasityGetUserWallet($conn, $userId);
        if ($existingWallet) {
            return [
                'status' => 'exists',
                'wallet' => $existingWallet,
                'account_source' => $accountSource,
            ];
        }

        $userId = (int)$userId;
        $schoolId = (int)($user['school'] ?? 0);
        $requestedViaSafe = mysqli_real_escape_string($conn, strtolower(trim((string)$requestedVia)) ?: 'web');
        $providerAccountId = mysqli_real_escape_string($conn, (string)($walletData['id'] ?? ''));
        $providerCustomerCode = mysqli_real_escape_string($conn, (string)($walletData['customer']['customer_code'] ?? ''));
        $accountName = mysqli_real_escape_string($conn, (string)($walletData['account_name'] ?? (($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''))));
        $accountNumber = mysqli_real_escape_string($conn, (string)($walletData['account_number'] ?? ''));
        $bankName = mysqli_real_escape_string($conn, (string)($walletData['bank']['name'] ?? 'Wema Bank'));
        $bankSlug = mysqli_real_escape_string($conn, (string)($walletData['bank']['slug'] ?? 'wema-bank'));
        $accountStatus = !empty($walletData['active']) || !array_key_exists('active', $walletData) ? 'active' : 'inactive';
        $accountStatusSafe = mysqli_real_escape_string($conn, $accountStatus);
        $rawResponseSafe = mysqli_real_escape_string($conn, json_encode($rawResponse));

        mysqli_begin_transaction($conn);
        try {
            $walletLockSql = "SELECT id FROM user_wallets WHERE user_id = $userId LIMIT 1 FOR UPDATE";
            $walletLockRs = mysqli_query($conn, $walletLockSql);
            if ($walletLockRs && mysqli_num_rows($walletLockRs) > 0) {
                mysqli_commit($conn);
                $existingWallet = nivasityGetUserWallet($conn, $userId);
                return [
                    'status' => 'exists',
                    'wallet' => $existingWallet,
                    'account_source' => $accountSource,
                ];
            }

            // Paystack gives one account number per customer. If this student's Paystack customer
            // (found by email or stored code) already belongs to another Nivasity wallet, stop with a
            // clear message instead of a duplicate-key error; support decides which account keeps it.
            if ($accountNumber !== '') {
                $ownerRs = mysqli_query($conn, "SELECT w.user_id FROM wallet_virtual_accounts va JOIN user_wallets w ON w.id = va.wallet_id WHERE va.account_number = '$accountNumber' LIMIT 1");
                $owner = $ownerRs ? mysqli_fetch_assoc($ownerRs) : null;
                if ($owner && (int) $owner['user_id'] !== $userId) {
                    // A retired duplicate of this student (deactivated, wallet at 0) held this email:
                    // its wallet is theirs, so move it over instead of failing
                    $ownerId = (int) $owner['user_id'];
                    $ownerRow = mysqli_fetch_assoc(mysqli_query($conn, "SELECT u.status, w.id AS wallet_id, w.balance FROM users u JOIN user_wallets w ON w.user_id = u.id WHERE u.id = $ownerId LIMIT 1"));
                    if ($ownerRow && $ownerRow['status'] === 'deactivated' && (int) $ownerRow['balance'] === 0) {
                        mysqli_query($conn, "UPDATE user_wallets SET user_id = $userId WHERE id = " . (int) $ownerRow['wallet_id'] . " AND user_id = $ownerId LIMIT 1");
                        mysqli_commit($conn);
                        error_log("Wallet create: moved wallet {$ownerRow['wallet_id']} (account $accountNumber) from retired user $ownerId to user $userId");
                        return [
                            'status' => 'exists',
                            'wallet' => nivasityGetUserWallet($conn, $userId),
                            'account_source' => $accountSource,
                        ];
                    }
                    error_log("Wallet create: account $accountNumber (customer $providerCustomerCode) already belongs to user {$owner['user_id']}; requested by user $userId");
                    throw new Exception('This email is already linked to another Nivasity wallet, so a new account number cannot be created. Ask Bella and the Nivasity team will sort it out.');
                }
            }

            $insertWalletSql = "INSERT INTO user_wallets (user_id, school_id, requested_via) VALUES ($userId, $schoolId, '$requestedViaSafe')";
            if (!mysqli_query($conn, $insertWalletSql)) {
                throw new Exception('Failed to create wallet row: ' . mysqli_error($conn));
            }
            $walletId = (int)mysqli_insert_id($conn);

            $insertVaSql = "INSERT INTO wallet_virtual_accounts (
                    wallet_id, provider, provider_account_id, provider_customer_code,
                    account_name, account_number, bank_name, bank_slug, status, raw_response
                ) VALUES (
                    $walletId, 'paystack', '$providerAccountId', '$providerCustomerCode',
                    '$accountName', '$accountNumber', '$bankName', '$bankSlug', '$accountStatusSafe', '$rawResponseSafe'
                )";
            if (!mysqli_query($conn, $insertVaSql)) {
                throw new Exception('Failed to create wallet virtual account row: ' . mysqli_error($conn));
            }

            mysqli_commit($conn);
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            throw $e;
        }

        $wallet = nivasityGetUserWallet($conn, $userId);
        return [
            'status' => 'created',
            'wallet' => $wallet,
            'account_source' => $accountSource,
        ];
    }
}

if (!function_exists('nivasityCreateWalletOnRequest')) {
    function nivasityCreateWalletOnRequest($conn, $userId, $requestedVia = 'web') {
        $wallet = nivasityGetUserWallet($conn, $userId);
        if ($wallet) {
            return [
                'status' => 'exists',
                'wallet' => $wallet,
            ];
        }

        $userId = (int)$userId;
        $requestedVia = strtolower(trim((string)$requestedVia));
        $requestedVia = $requestedVia !== '' ? $requestedVia : 'web';

        $userSelectFields = 'id, first_name, last_name, email, phone, school, role, status';
        if (nivasityUsersHasPaystackCustomerCodeColumn($conn)) {
            $userSelectFields .= ', paystack_customer_code';
        }
        if (nivasityUsersHasPaystackCustomerIdColumn($conn)) {
            $userSelectFields .= ', paystack_customer_id';
        }

        $userSql = "SELECT $userSelectFields FROM users WHERE id = $userId LIMIT 1";
        $userRs = mysqli_query($conn, $userSql);
        if (!$userRs || mysqli_num_rows($userRs) < 1) {
            throw new Exception('User not found for wallet creation');
        }

        $user = mysqli_fetch_assoc($userRs);
        if (!in_array($user['role'], ['student', 'hoc'], true)) {
            throw new Exception('Wallets are only available for student and hoc users');
        }
        if ((string)$user['status'] !== 'verified') {
            throw new Exception('Wallet creation requires a verified user account');
        }

        $normalizedPhone = nivasityNormalizePhoneNumber($user['phone'] ?? '');
        if ($normalizedPhone === '' || strlen($normalizedPhone) < 10) {
            throw new Exception('Please update your phone number in Profile before activating your wallet.');
        }
        $user['phone'] = $normalizedPhone;

        if (!defined('PAYSTACK_SECRET_KEY') || PAYSTACK_SECRET_KEY === '') {
            throw new Exception('Paystack secret key is not configured');
        }

        $preferredBank = nivasityGetPaystackDedicatedAccountPreferredBank();

        $customerResult = nivasityEnsurePaystackCustomer($conn, $user);
        $customer = $customerResult['customer'] ?? null;
        if (!$customer) {
            throw new Exception('Unable to resolve Paystack customer for wallet creation');
        }

        $walletData = nivasityFetchDedicatedAccountForCustomer($customer, $preferredBank);
        $walletSource = 'existing_dva';
        $rawPayload = [
            'status' => true,
            'message' => 'Existing dedicated account reused',
            'data' => $walletData,
            'customer' => $customer,
        ];

        if (!$walletData || empty($walletData['account_number'])) {
            $createdAccount = nivasityCreateDedicatedAccountForCustomer($customer, $user, $preferredBank);
            $walletData = $createdAccount['account'] ?? null;
            $rawPayload = $createdAccount['raw_response'] ?? $rawPayload;
            $walletSource = 'new_dva';
        }

        if (!$walletData || empty($walletData['account_number'])) {
            throw new Exception('Paystack dedicated account could not be resolved for wallet creation');
        }

        $persistResult = nivasityPersistWalletFromPaystackData($conn, $userId, $requestedVia, $user, $walletData, $rawPayload, $walletSource);
        $wallet = $persistResult['wallet'] ?? nivasityGetUserWallet($conn, $userId);

        nivasityWalletLog('Created wallet on explicit request', [
            'user_id' => $userId,
            'requested_via' => $requestedVia,
            'customer_status' => $customerResult['status'] ?? null,
            'wallet_source' => $persistResult['account_source'] ?? $walletSource,
            'account_number' => $wallet['account_number'] ?? null,
        ]);

        return [
            'status' => $persistResult['status'] ?? 'created',
            'wallet' => $wallet,
            'customer_status' => $customerResult['status'] ?? null,
            'wallet_source' => $persistResult['account_source'] ?? $walletSource,
        ];
    }
}

if (!function_exists('nivasityNormalizePaystackAmount')) {
    function nivasityNormalizePaystackAmount($amount) {
        $amount = (float)$amount;
        if ($amount <= 0) {
            return 0;
        }

        return (int)round($amount / 100);
    }
}

if (!function_exists('nivasityCalculateWalletFundingProviderCharge')) {
    function nivasityCalculateWalletFundingProviderCharge($amount, $provider = 'paystack') {
        $amount = (int)round((float)$amount);
        if ($amount <= 0) {
            return 0;
        }

        $provider = strtolower(trim((string)$provider));
        if ($provider === 'paystack') {
            return min(300, (int)round($amount * 0.01));
        }

        return 0;
    }
}

if (!function_exists('nivasityIsPaystackDedicatedNubanPayload')) {
    function nivasityIsPaystackDedicatedNubanPayload($data) {
        if (!is_array($data)) {
            return false;
        }

        $topLevelChannel = strtolower(trim((string)($data['channel'] ?? '')));
        $authChannel = strtolower(trim((string)($data['authorization']['channel'] ?? '')));

        return $topLevelChannel === 'dedicated_nuban' || $authChannel === 'dedicated_nuban';
    }
}

if (!function_exists('nivasityIsLikelyCheckoutReference')) {
    function nivasityIsLikelyCheckoutReference($reference) {
        $reference = trim((string)$reference);
        if ($reference === '') {
            return false;
        }

        return (bool)preg_match('/^nivas_[0-9]+_[0-9]+$/i', $reference);
    }
}

if (!function_exists('nivasityReferenceBelongsToPurchaseFlow')) {
    function nivasityReferenceBelongsToPurchaseFlow($conn, $reference) {
        $reference = trim((string)$reference);
        if ($reference === '') {
            return false;
        }

        if (nivasityIsLikelyCheckoutReference($reference)) {
            return true;
        }

        $referenceSafe = mysqli_real_escape_string($conn, $reference);
        $checks = [
            "SELECT 1 FROM cart WHERE ref_id = '$referenceSafe' LIMIT 1",
            "SELECT 1 FROM manuals_bought WHERE ref_id = '$referenceSafe' LIMIT 1",
            "SELECT 1 FROM event_tickets WHERE ref_id = '$referenceSafe' LIMIT 1",
            "SELECT 1 FROM transactions WHERE ref_id = '$referenceSafe' AND (transaction_context = 'purchase' OR payment_channel = 'gateway') LIMIT 1",
        ];

        foreach ($checks as $sql) {
            $rs = mysqli_query($conn, $sql);
            if ($rs && mysqli_num_rows($rs) > 0) {
                return true;
            }
        }

        return false;
    }
}

if (!function_exists('nivasityResolveWalletFromPaystackPayload')) {
    function nivasityResolveWalletFromPaystackPayload($conn, $data, $allowCustomerFallback = true) {
        $strongCandidates = [];

        $accountNumberCandidates = [
            $data['dedicated_account']['account_number'] ?? null,
            $data['authorization']['receiver_bank_account_number'] ?? null,
            $data['metadata']['receiver_account_number'] ?? null,
            $data['customer']['dedicated_account']['account_number'] ?? null,
        ];

        foreach ($accountNumberCandidates as $accountNumber) {
            $accountNumber = trim((string)$accountNumber);
            if ($accountNumber !== '') {
                $safe = mysqli_real_escape_string($conn, $accountNumber);
                $strongCandidates[] = "va.account_number = '$safe'";
            }
        }

        $providerAccountCandidates = [
            $data['dedicated_account']['id'] ?? null,
            $data['customer']['dedicated_account']['id'] ?? null,
        ];

        foreach ($providerAccountCandidates as $providerAccountId) {
            $providerAccountId = trim((string)$providerAccountId);
            if ($providerAccountId !== '') {
                $safe = mysqli_real_escape_string($conn, $providerAccountId);
                $strongCandidates[] = "va.provider_account_id = '$safe'";
            }
        }

        if (!empty($strongCandidates)) {
            $where = implode(' OR ', array_unique($strongCandidates));
            $sql = "SELECT w.*, va.provider, va.provider_account_id, va.provider_customer_code, va.account_name, va.account_number, va.bank_name, va.bank_slug, u.email
                    FROM user_wallets w
                    LEFT JOIN wallet_virtual_accounts va ON va.wallet_id = w.id
                    LEFT JOIN users u ON u.id = w.user_id
                    WHERE $where
                    LIMIT 1";
            $rs = mysqli_query($conn, $sql);
            if ($rs && mysqli_num_rows($rs) > 0) {
                return mysqli_fetch_assoc($rs);
            }
        }

        if (!$allowCustomerFallback) {
            return null;
        }

        $fallbackCandidates = [];

        $customerCode = trim((string)($data['customer']['customer_code'] ?? ''));
        if ($customerCode !== '') {
            $safe = mysqli_real_escape_string($conn, $customerCode);
            $fallbackCandidates[] = "va.provider_customer_code = '$safe'";
        }

        $email = trim((string)($data['customer']['email'] ?? ''));
        if ($email !== '') {
            $safeEmail = mysqli_real_escape_string($conn, $email);
            $fallbackCandidates[] = "u.email = '$safeEmail'";
        }

        if (empty($fallbackCandidates)) {
            return null;
        }

        $where = implode(' OR ', array_unique($fallbackCandidates));
        $sql = "SELECT w.*, va.provider, va.provider_account_id, va.provider_customer_code, va.account_name, va.account_number, va.bank_name, va.bank_slug, u.email
                FROM user_wallets w
                LEFT JOIN wallet_virtual_accounts va ON va.wallet_id = w.id
                LEFT JOIN users u ON u.id = w.user_id
                WHERE $where
                LIMIT 1";
        $rs = mysqli_query($conn, $sql);
        if ($rs && mysqli_num_rows($rs) > 0) {
            return mysqli_fetch_assoc($rs);
        }

        return null;
    }
}

if (!function_exists('nivasityApplyWalletFundingTransaction')) {
    function nivasityApplyWalletFundingTransaction($conn, $wallet, $data, $source = 'webhook', $providerEvent = null) {
        $walletId = (int)($wallet['id'] ?? 0);
        $userId = (int)($wallet['user_id'] ?? 0);
        if ($walletId <= 0 || $userId <= 0) {
            throw new Exception('Invalid wallet supplied for funding application');
        }

        $providerReference = trim((string)($data['reference'] ?? $data['transaction_reference'] ?? $data['id'] ?? ''));
        if ($providerReference === '') {
            throw new Exception('Unable to resolve provider reference for wallet funding');
        }

        $providerTransactionId = trim((string)($data['id'] ?? ''));
        $providerAccountId = trim((string)($data['dedicated_account']['id'] ?? $wallet['provider_account_id'] ?? ''));
        $accountNumber = trim((string)($data['dedicated_account']['account_number'] ?? $data['authorization']['receiver_bank_account_number'] ?? $data['metadata']['receiver_account_number'] ?? $wallet['account_number'] ?? ''));
        $amount = nivasityNormalizePaystackAmount($data['amount'] ?? 0);
        $providerChargeAmount = nivasityCalculateWalletFundingProviderCharge($amount, 'paystack');
        $description = trim((string)($data['narration'] ?? $data['gateway_response'] ?? 'Wallet funding via Paystack DVA'));
        $source = strtolower(trim((string)$source));
        $source = $source !== '' ? $source : 'webhook';
        $providerEvent = trim((string)$providerEvent);
        $rawPayload = json_encode($data);

        if ($amount <= 0) {
            throw new Exception('Wallet funding amount must be greater than zero');
        }

        $preCreditReconciliation = nivasityReconcileWalletPreCredit($conn, $providerReference, $amount, $data, $source);
        if (!empty($preCreditReconciliation['matched'])) {
            return [
                'status' => !empty($preCreditReconciliation['amount_matches']) ? 'pre_credit_confirmed' : 'pre_credit_disputed',
                'amount' => $amount,
                'reconciled' => true,
                'pre_credit' => $preCreditReconciliation['pre_credit'] ?? null,
                'amount_matches' => !empty($preCreditReconciliation['amount_matches']),
            ];
        }

        $providerReferenceSafe = mysqli_real_escape_string($conn, $providerReference);
        $existingSql = "SELECT * FROM wallet_funding_transactions WHERE provider_reference = '$providerReferenceSafe' LIMIT 1";
        $existingRs = mysqli_query($conn, $existingSql);
        if ($existingRs && mysqli_num_rows($existingRs) > 0) {
            $existingRow = mysqli_fetch_assoc($existingRs);
            return [
                'status' => 'exists',
                'amount' => (int)($existingRow['amount'] ?? 0),
                'funding' => $existingRow,
            ];
        }

        $providerEventSafe = mysqli_real_escape_string($conn, $providerEvent);
        $providerTransactionIdSafe = mysqli_real_escape_string($conn, $providerTransactionId);
        $providerAccountIdSafe = mysqli_real_escape_string($conn, $providerAccountId);
        $accountNumberSafe = mysqli_real_escape_string($conn, $accountNumber);
        $descriptionSafe = mysqli_real_escape_string($conn, $description);
        $sourceSafe = mysqli_real_escape_string($conn, $source);
        $rawPayloadSafe = mysqli_real_escape_string($conn, (string)$rawPayload);

        mysqli_begin_transaction($conn);
        try {
            $walletLockSql = "SELECT balance FROM user_wallets WHERE id = $walletId LIMIT 1 FOR UPDATE";
            $walletLockRs = mysqli_query($conn, $walletLockSql);
            if (!$walletLockRs || mysqli_num_rows($walletLockRs) < 1) {
                throw new Exception('Unable to lock wallet balance for funding');
            }
            $walletRow = mysqli_fetch_assoc($walletLockRs);
            $balanceBefore = (int)($walletRow['balance'] ?? 0);
            $balanceAfter = $balanceBefore + $amount;

            if (
                nivasityWalletFundingTransactionsHasColumn($conn, 'provider_charge_amount')
                && nivasityWalletFundingTransactionsHasColumn($conn, 'consumed_charge_amount')
                && nivasityWalletFundingTransactionsHasColumn($conn, 'remaining_charge_amount')
            ) {
                $insertFundingSql = "INSERT INTO wallet_funding_transactions (
                        wallet_id, user_id, provider, provider_reference, provider_event,
                        provider_transaction_id, provider_account_id, account_number, amount, provider_charge_amount,
                        consumed_charge_amount, remaining_charge_amount,
                        status, source, description, raw_payload, posted_at
                    ) VALUES (
                        $walletId, $userId, 'paystack', '$providerReferenceSafe', '$providerEventSafe',
                        '$providerTransactionIdSafe', '$providerAccountIdSafe', '$accountNumberSafe', $amount, $providerChargeAmount,
                        0, $providerChargeAmount,
                        'posted', '$sourceSafe', '$descriptionSafe', '$rawPayloadSafe', NOW()
                    )";
            } elseif (nivasityWalletFundingTransactionsHasColumn($conn, 'provider_charge_amount')) {
                $insertFundingSql = "INSERT INTO wallet_funding_transactions (
                        wallet_id, user_id, provider, provider_reference, provider_event,
                        provider_transaction_id, provider_account_id, account_number, amount, provider_charge_amount,
                        status, source, description, raw_payload, posted_at
                    ) VALUES (
                        $walletId, $userId, 'paystack', '$providerReferenceSafe', '$providerEventSafe',
                        '$providerTransactionIdSafe', '$providerAccountIdSafe', '$accountNumberSafe', $amount, $providerChargeAmount,
                        'posted', '$sourceSafe', '$descriptionSafe', '$rawPayloadSafe', NOW()
                    )";
            } else {
                $insertFundingSql = "INSERT INTO wallet_funding_transactions (
                        wallet_id, user_id, provider, provider_reference, provider_event,
                        provider_transaction_id, provider_account_id, account_number, amount,
                        status, source, description, raw_payload, posted_at
                    ) VALUES (
                        $walletId, $userId, 'paystack', '$providerReferenceSafe', '$providerEventSafe',
                        '$providerTransactionIdSafe', '$providerAccountIdSafe', '$accountNumberSafe', $amount,
                        'posted', '$sourceSafe', '$descriptionSafe', '$rawPayloadSafe', NOW()
                    )";
            }
            if (!mysqli_query($conn, $insertFundingSql)) {
                throw new Exception('Failed to insert wallet funding transaction: ' . mysqli_error($conn));
            }

            $ledgerReference = mysqli_real_escape_string($conn, 'wallet_funding:' . $providerReference);
            $insertLedgerSql = "INSERT INTO wallet_ledger_entries (
                    wallet_id, entry_type, amount, balance_before, balance_after, status,
                    reference, provider_reference, description, metadata
                ) VALUES (
                    $walletId, 'credit', $amount, $balanceBefore, $balanceAfter, 'posted',
                    '$ledgerReference', '$providerReferenceSafe', '$descriptionSafe', '$rawPayloadSafe'
                )";
            if (!mysqli_query($conn, $insertLedgerSql)) {
                throw new Exception('Failed to insert wallet ledger entry: ' . mysqli_error($conn));
            }

            $updateWalletSql = "UPDATE user_wallets SET balance = $balanceAfter, updated_at = NOW() WHERE id = $walletId";
            if (!mysqli_query($conn, $updateWalletSql)) {
                throw new Exception('Failed to update wallet balance: ' . mysqli_error($conn));
            }

            $existingTxSql = "SELECT id FROM transactions WHERE ref_id = '$providerReferenceSafe' LIMIT 1 FOR UPDATE";
            $existingTxRs = mysqli_query($conn, $existingTxSql);
            if (!$existingTxRs) {
                throw new Exception('Failed to inspect existing transaction row: ' . mysqli_error($conn));
            }
            if (mysqli_num_rows($existingTxRs) > 0) {
                $updateTxSql = "UPDATE transactions
                                SET user_id = $userId,
                                    amount = $amount,
                                    charge = $providerChargeAmount,
                                    profit = 0,
                                    refund = 0,
                                    status = 'successful',
                                    medium = 'PAYSTACK',
                                    payment_channel = 'wallet',
                                    transaction_context = 'wallet_funding'
                                WHERE ref_id = '$providerReferenceSafe'";
                if (!mysqli_query($conn, $updateTxSql)) {
                    throw new Exception('Failed to update funding transaction record: ' . mysqli_error($conn));
                }
            } else {
                $insertTxSql = "INSERT INTO transactions (
                        ref_id, user_id, amount, charge, profit, refund, status, medium, payment_channel, transaction_context
                    ) VALUES (
                        '$providerReferenceSafe', $userId, $amount, $providerChargeAmount, 0, 0, 'successful', 'PAYSTACK', 'wallet', 'wallet_funding'
                    )";
                if (!mysqli_query($conn, $insertTxSql)) {
                    throw new Exception('Failed to create funding transaction record: ' . mysqli_error($conn));
                }
            }

            mysqli_commit($conn);
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            throw $e;
        }

        nivasityWalletLog('Applied wallet funding transaction', [
            'wallet_id' => $walletId,
            'user_id' => $userId,
            'provider_reference' => $providerReference,
            'amount' => $amount,
            'provider_charge_amount' => $providerChargeAmount,
            'source' => $source,
        ]);

        nivasitySendWalletAlert($conn, $userId, 'credit', [
            'amount' => $amount,
            'balance_after' => $balanceAfter,
            'reference' => $providerReference,
            'description' => $description,
        ]);

        return [
            'status' => 'posted',
            'amount' => $amount,
        ];
    }
}

if (!function_exists('nivasityWalletFundingChargeTrackingColumnsExist')) {
    function nivasityWalletFundingChargeTrackingColumnsExist($conn) {
        return nivasityWalletFundingTransactionsHasColumn($conn, 'provider_charge_amount')
            && nivasityWalletFundingTransactionsHasColumn($conn, 'consumed_charge_amount')
            && nivasityWalletFundingTransactionsHasColumn($conn, 'remaining_charge_amount');
    }
}

if (!function_exists('nivasityExtractRecoveredFundingChargeFromMetadata')) {
    function nivasityExtractRecoveredFundingChargeFromMetadata($metadata) {
        if (is_string($metadata) && trim($metadata) !== '') {
            $decoded = json_decode($metadata, true);
            if (is_array($decoded)) {
                $metadata = $decoded;
            }
        }

        if (!is_array($metadata)) {
            return 0;
        }

        if (isset($metadata['funding_charge_recovered'])) {
            return max(0, (int)round((float)$metadata['funding_charge_recovered']));
        }

        if (isset($metadata['funding_charge_recovery']) && is_array($metadata['funding_charge_recovery'])) {
            return max(0, (int)round((float)($metadata['funding_charge_recovery']['recovered_amount'] ?? 0)));
        }

        return 0;
    }
}

if (!function_exists('nivasityGetWalletFundingChargeRecoveryState')) {
    function nivasityGetWalletFundingChargeRecoveryState($conn, $walletId, $forUpdate = false) {
        $walletId = (int)$walletId;
        if ($walletId <= 0) {
            return [
                'total_provider_charge' => 0,
                'recovered_provider_charge' => 0,
                'outstanding_provider_charge' => 0,
            ];
        }

        if (nivasityWalletFundingChargeTrackingColumnsExist($conn)) {
            nivasitySyncWalletFundingChargeTracking($conn, $walletId, $forUpdate);

            $suffix = $forUpdate ? ' FOR UPDATE' : '';
            $trackingSql = "SELECT
                                COALESCE(SUM(provider_charge_amount), 0) AS total_provider_charge,
                                COALESCE(SUM(consumed_charge_amount), 0) AS recovered_provider_charge,
                                COALESCE(SUM(remaining_charge_amount), 0) AS outstanding_provider_charge
                            FROM wallet_funding_transactions
                            WHERE wallet_id = $walletId AND status = 'posted'$suffix";
            $trackingRs = mysqli_query($conn, $trackingSql);
            if (!$trackingRs) {
                throw new Exception('Failed to inspect wallet funding charge tracking: ' . mysqli_error($conn));
            }

            $trackingRow = mysqli_fetch_assoc($trackingRs) ?: [];
            return [
                'total_provider_charge' => max(0, (int)($trackingRow['total_provider_charge'] ?? 0)),
                'recovered_provider_charge' => max(0, (int)($trackingRow['recovered_provider_charge'] ?? 0)),
                'outstanding_provider_charge' => max(0, (int)($trackingRow['outstanding_provider_charge'] ?? 0)),
            ];
        }

        $hasProviderChargeColumn = nivasityWalletFundingTransactionsHasColumn($conn, 'provider_charge_amount');
        $fundingFields = $hasProviderChargeColumn
            ? 'amount, provider, provider_charge_amount'
            : 'amount, provider';
        $fundingSql = "SELECT $fundingFields FROM wallet_funding_transactions WHERE wallet_id = $walletId AND status = 'posted'";
        $fundingRs = mysqli_query($conn, $fundingSql);
        if (!$fundingRs) {
            throw new Exception('Failed to inspect wallet funding charges: ' . mysqli_error($conn));
        }

        $totalProviderCharge = 0;
        while ($fundingRow = mysqli_fetch_assoc($fundingRs)) {
            $provider = trim((string)($fundingRow['provider'] ?? 'paystack'));
            $amount = (int)round((float)($fundingRow['amount'] ?? 0));
            $providerChargeAmount = $hasProviderChargeColumn
                ? (int)round((float)($fundingRow['provider_charge_amount'] ?? 0))
                : 0;

            if ($providerChargeAmount <= 0 && $amount > 0) {
                $providerChargeAmount = nivasityCalculateWalletFundingProviderCharge($amount, $provider);
            }

            $totalProviderCharge += max(0, $providerChargeAmount);
        }

                $ledgerSql = "SELECT metadata
                                            FROM wallet_ledger_entries
                                            WHERE wallet_id = $walletId
                                                AND entry_type = 'debit'
                                                AND (
                                                    reference LIKE 'wallet_purchase:%'
                                                    OR reference LIKE 'wallet_bulk_purchase:%'
                                                )";
        $ledgerRs = mysqli_query($conn, $ledgerSql);
        if (!$ledgerRs) {
            throw new Exception('Failed to inspect wallet charge recovery history: ' . mysqli_error($conn));
        }

        $recoveredProviderCharge = 0;
        while ($ledgerRow = mysqli_fetch_assoc($ledgerRs)) {
            $recoveredProviderCharge += nivasityExtractRecoveredFundingChargeFromMetadata($ledgerRow['metadata'] ?? '');
        }

        $recoveredProviderCharge = min($recoveredProviderCharge, $totalProviderCharge);

        return [
            'total_provider_charge' => $totalProviderCharge,
            'recovered_provider_charge' => $recoveredProviderCharge,
            'outstanding_provider_charge' => max(0, $totalProviderCharge - $recoveredProviderCharge),
        ];
    }
}

if (!function_exists('nivasitySyncWalletFundingChargeTracking')) {
    function nivasitySyncWalletFundingChargeTracking($conn, $walletId, $forUpdate = false) {
        $walletId = (int)$walletId;
        if ($walletId <= 0 || !nivasityWalletFundingChargeTrackingColumnsExist($conn)) {
            return [
                'total_provider_charge' => 0,
                'recovered_provider_charge' => 0,
                'outstanding_provider_charge' => 0,
            ];
        }

        $suffix = $forUpdate ? ' FOR UPDATE' : '';
        $fundingSql = "SELECT id, amount, provider, provider_charge_amount, consumed_charge_amount, remaining_charge_amount
                       FROM wallet_funding_transactions
                       WHERE wallet_id = $walletId AND status = 'posted'
                       ORDER BY posted_at ASC, id ASC$suffix";
        $fundingRs = mysqli_query($conn, $fundingSql);
        if (!$fundingRs) {
            throw new Exception('Failed to read wallet funding rows for charge tracking sync: ' . mysqli_error($conn));
        }

        $fundingRows = [];
        $totalProviderCharge = 0;
        while ($fundingRow = mysqli_fetch_assoc($fundingRs)) {
            $provider = trim((string)($fundingRow['provider'] ?? 'paystack'));
            $amount = (int)round((float)($fundingRow['amount'] ?? 0));
            $providerChargeAmount = (int)round((float)($fundingRow['provider_charge_amount'] ?? 0));
            if ($providerChargeAmount <= 0 && $amount > 0) {
                $providerChargeAmount = nivasityCalculateWalletFundingProviderCharge($amount, $provider);
            }

            $fundingRow['provider_charge_amount'] = max(0, $providerChargeAmount);
            $fundingRows[] = $fundingRow;
            $totalProviderCharge += (int)$fundingRow['provider_charge_amount'];
        }

                $ledgerSql = "SELECT metadata
                                            FROM wallet_ledger_entries
                                            WHERE wallet_id = $walletId
                                                AND entry_type = 'debit'
                                                AND (
                                                    reference LIKE 'wallet_purchase:%'
                                                    OR reference LIKE 'wallet_bulk_purchase:%'
                                                )";
        $ledgerRs = mysqli_query($conn, $ledgerSql);
        if (!$ledgerRs) {
            throw new Exception('Failed to inspect wallet charge recovery history: ' . mysqli_error($conn));
        }

        $recoveredProviderCharge = 0;
        while ($ledgerRow = mysqli_fetch_assoc($ledgerRs)) {
            $recoveredProviderCharge += nivasityExtractRecoveredFundingChargeFromMetadata($ledgerRow['metadata'] ?? '');
        }
        $recoveredProviderCharge = min($recoveredProviderCharge, $totalProviderCharge);

        $remainingToAllocate = $recoveredProviderCharge;
        foreach ($fundingRows as $fundingRow) {
            $fundingId = (int)($fundingRow['id'] ?? 0);
            $providerChargeAmount = (int)($fundingRow['provider_charge_amount'] ?? 0);
            $expectedConsumed = min($providerChargeAmount, $remainingToAllocate);
            $expectedRemaining = max(0, $providerChargeAmount - $expectedConsumed);
            $remainingToAllocate = max(0, $remainingToAllocate - $expectedConsumed);

            $currentConsumed = max(0, (int)($fundingRow['consumed_charge_amount'] ?? 0));
            $currentRemaining = max(0, (int)($fundingRow['remaining_charge_amount'] ?? 0));

            if (
                $currentConsumed !== $expectedConsumed
                || $currentRemaining !== $expectedRemaining
                || (int)($fundingRow['provider_charge_amount'] ?? 0) !== $providerChargeAmount
            ) {
                $updateSql = "UPDATE wallet_funding_transactions
                              SET provider_charge_amount = $providerChargeAmount,
                                  consumed_charge_amount = $expectedConsumed,
                                  remaining_charge_amount = $expectedRemaining,
                                  updated_at = NOW()
                              WHERE id = $fundingId LIMIT 1";
                if (!mysqli_query($conn, $updateSql)) {
                    throw new Exception('Failed to sync wallet funding charge tracking: ' . mysqli_error($conn));
                }
            }
        }

        return [
            'total_provider_charge' => $totalProviderCharge,
            'recovered_provider_charge' => $recoveredProviderCharge,
            'outstanding_provider_charge' => max(0, $totalProviderCharge - $recoveredProviderCharge),
        ];
    }
}

if (!function_exists('nivasityConsumeWalletFundingChargeTracking')) {
    function nivasityConsumeWalletFundingChargeTracking($conn, $walletId, $amountToRecover) {
        $walletId = (int)$walletId;
        $amountToRecover = max(0, (int)$amountToRecover);
        if ($walletId <= 0 || $amountToRecover <= 0 || !nivasityWalletFundingChargeTrackingColumnsExist($conn)) {
            return 0;
        }

        nivasitySyncWalletFundingChargeTracking($conn, $walletId, true);

        $fundingSql = "SELECT id, provider_charge_amount, consumed_charge_amount, remaining_charge_amount
                       FROM wallet_funding_transactions
                       WHERE wallet_id = $walletId AND status = 'posted' AND remaining_charge_amount > 0
                       ORDER BY posted_at ASC, id ASC FOR UPDATE";
        $fundingRs = mysqli_query($conn, $fundingSql);
        if (!$fundingRs) {
            throw new Exception('Failed to load wallet funding rows for charge consumption: ' . mysqli_error($conn));
        }

        $recovered = 0;
        while ($amountToRecover > 0 && ($fundingRow = mysqli_fetch_assoc($fundingRs))) {
            $fundingId = (int)($fundingRow['id'] ?? 0);
            $providerChargeAmount = max(0, (int)($fundingRow['provider_charge_amount'] ?? 0));
            $currentConsumed = max(0, (int)($fundingRow['consumed_charge_amount'] ?? 0));
            $currentRemaining = max(0, (int)($fundingRow['remaining_charge_amount'] ?? 0));
            if ($currentRemaining <= 0) {
                continue;
            }

            $consumeNow = min($currentRemaining, $amountToRecover);
            $newConsumed = min($providerChargeAmount, $currentConsumed + $consumeNow);
            $newRemaining = max(0, $providerChargeAmount - $newConsumed);
            $updateSql = "UPDATE wallet_funding_transactions
                          SET consumed_charge_amount = $newConsumed,
                              remaining_charge_amount = $newRemaining,
                              updated_at = NOW()
                          WHERE id = $fundingId LIMIT 1";
            if (!mysqli_query($conn, $updateSql)) {
                throw new Exception('Failed to consume wallet funding charge tracking: ' . mysqli_error($conn));
            }

            $amountToRecover -= $consumeNow;
            $recovered += $consumeNow;
        }

        return $recovered;
    }
}

if (!function_exists('nivasityResolveUserPaystackCustomer')) {
    function nivasityResolveUserPaystackCustomer($conn, $userId) {
        $userId = (int)$userId;
        if ($userId <= 0) {
            return null;
        }

        $fields = 'id, email';
        if (nivasityUsersHasPaystackCustomerCodeColumn($conn)) {
            $fields .= ', paystack_customer_code';
        }
        if (nivasityUsersHasPaystackCustomerIdColumn($conn)) {
            $fields .= ', paystack_customer_id';
        }

        $sql = "SELECT $fields FROM users WHERE id = $userId LIMIT 1";
        $rs = mysqli_query($conn, $sql);
        if (!$rs || mysqli_num_rows($rs) < 1) {
            return null;
        }

        $user = mysqli_fetch_assoc($rs);
        $customerId = (int)($user['paystack_customer_id'] ?? 0);
        $customerCode = trim((string)($user['paystack_customer_code'] ?? ''));
        if ($customerId > 0 && $customerCode !== '') {
            return [
                'id' => $customerId,
                'customer_code' => $customerCode,
                'email' => (string)($user['email'] ?? ''),
            ];
        }

        $customer = null;
        if ($customerCode !== '') {
            $customer = nivasityFetchPaystackCustomer($customerCode);
        }
        if (!$customer && !empty($user['email'])) {
            $customer = nivasityFetchPaystackCustomerByEmail((string)$user['email']);
        }
        if ($customer) {
            nivasityPersistPaystackCustomerDetails($conn, $userId, $customer);
        }

        return $customer;
    }
}

if (!function_exists('nivasityListPaystackTransactionsForCustomer')) {
    function nivasityListPaystackTransactionsForCustomer($customerId, $fromDate = null, $status = 'success', $perPage = 100) {
        $customerId = (int)$customerId;
        if ($customerId <= 0) {
            return [];
        }
        $queryParams = [
            'customer' => $customerId,
            'perPage' => max(1, (int)$perPage),
        ];
        if (trim((string)$status) !== '') {
            $queryParams['status'] = trim((string)$status);
        }
        if ($fromDate !== null && trim((string)$fromDate) !== '') {
            $queryParams['from'] = trim((string)$fromDate);
        }

        $response = nivasityPaystackRequest('GET', '/transaction?' . http_build_query($queryParams));
        if (!$response['ok']) {
            $message = nivasityExtractPaystackErrorMessage($response, 'Unable to fetch Paystack transactions');
            throw new Exception('Failed to fetch Paystack transactions: ' . $message);
        }

        $decoded = $response['data'];
        if (!is_array($decoded) || !isset($decoded['status']) || $decoded['status'] !== true || !isset($decoded['data']) || !is_array($decoded['data'])) {
            throw new Exception('Unexpected Paystack transaction list response');
        }

        return $decoded['data'];
    }
}

if (!function_exists('nivasityIsPaystackDvaTransaction')) {
    function nivasityIsPaystackDvaTransaction($conn, $wallet, $transaction, $customerId, $customerCode = '') {
        if (!is_array($transaction) || strtolower((string)($transaction['status'] ?? '')) !== 'success') {
            return false;
        }

        $reference = trim((string)($transaction['reference'] ?? ''));
        if ($reference !== '' && nivasityReferenceBelongsToPurchaseFlow($conn, $reference)) {
            return false;
        }

        $txCustomerId = (int)($transaction['customer']['id'] ?? 0);
        if ($customerId > 0 && $txCustomerId > 0 && $txCustomerId !== (int)$customerId) {
            return false;
        }

        $txCustomerCode = trim((string)($transaction['customer']['customer_code'] ?? ''));
        if ($customerCode !== '' && $txCustomerCode !== '' && $txCustomerCode !== $customerCode) {
            return false;
        }

        $walletAccountNumber = trim((string)($wallet['account_number'] ?? ''));
        $walletProviderAccountId = trim((string)($wallet['provider_account_id'] ?? ''));
        $topLevelChannel = strtolower(trim((string)($transaction['channel'] ?? '')));
        $authCardType = strtolower(trim((string)($transaction['authorization']['card_type'] ?? '')));
        $authBrand = strtolower(trim((string)($transaction['authorization']['brand'] ?? '')));
        $receiverAccountNumber = trim((string)($transaction['authorization']['receiver_bank_account_number'] ?? ''));
        if ($receiverAccountNumber === '') {
            $receiverAccountNumber = trim((string)($transaction['metadata']['receiver_account_number'] ?? ''));
        }
        $dedicatedAccountNumber = trim((string)($transaction['dedicated_account']['account_number'] ?? $transaction['customer']['dedicated_account']['account_number'] ?? $transaction['metadata']['receiver_account_number'] ?? ''));
        $dedicatedAccountId = trim((string)($transaction['dedicated_account']['id'] ?? $transaction['customer']['dedicated_account']['id'] ?? ''));

        if ($walletProviderAccountId !== '' && $dedicatedAccountId !== '' && $walletProviderAccountId === $dedicatedAccountId) {
            return true;
        }

        if ($walletAccountNumber !== '' && $dedicatedAccountNumber !== '' && $walletAccountNumber === $dedicatedAccountNumber) {
            return true;
        }

        if (nivasityIsPaystackDedicatedNubanPayload($transaction) && $walletAccountNumber !== '' && $receiverAccountNumber !== '' && $walletAccountNumber === $receiverAccountNumber) {
            return true;
        }

        if ($topLevelChannel === 'bank_transfer' && $walletAccountNumber !== '' && $receiverAccountNumber !== '' && $walletAccountNumber === $receiverAccountNumber) {
            return true;
        }

        if ($authBrand === 'managed account' && $authCardType === 'transfer') {
            return true;
        }

        return false;
    }
}

if (!function_exists('nivasitySyncWalletFundingFromPaystack')) {
    function nivasitySyncWalletFundingFromPaystack($conn, $userId, $source = 'refresh') {
        $wallet = nivasityGetUserWallet($conn, $userId);
        if (!$wallet || empty($wallet['provider_account_id'])) {
            return [
                'status' => 'no_wallet',
                'processed' => 0,
                'posted' => 0,
                'reconciled' => 0,
                'disputed' => 0,
            ];
        }

        if (!defined('PAYSTACK_SECRET_KEY') || PAYSTACK_SECRET_KEY === '') {
            throw new Exception('Paystack secret key is not configured');
        }

        $customer = nivasityResolveUserPaystackCustomer($conn, $userId);
        $customerId = (int)($customer['id'] ?? 0);
        if ($customerId <= 0) {
            throw new Exception('Unable to resolve Paystack customer id for wallet funding sync');
        }

        $customerCode = trim((string)($customer['customer_code'] ?? ''));
        $fromDate = !empty($wallet['created_at'])
            ? date('Y-m-d', strtotime((string)$wallet['created_at'] . ' -1 day'))
            : null;
        $transactions = nivasityListPaystackTransactionsForCustomer($customerId, $fromDate, 'success', 100);

        $processed = 0;
        $posted = 0;
        $reconciled = 0;
        $disputed = 0;
        foreach ($transactions as $row) {
            if (!nivasityIsPaystackDvaTransaction($conn, $wallet, $row, $customerId, $customerCode)) {
                continue;
            }

            $processed++;
            try {
                $applyResult = nivasityApplyWalletFundingTransaction($conn, $wallet, $row, $source, 'dedicated_account.credit');
                if (($applyResult['status'] ?? '') === 'posted') {
                    $posted++;
                } elseif (($applyResult['status'] ?? '') === 'pre_credit_confirmed') {
                    $reconciled++;
                } elseif (($applyResult['status'] ?? '') === 'pre_credit_disputed') {
                    $reconciled++;
                    $disputed++;
                }
            } catch (Throwable $e) {
                nivasityWalletLog('Wallet funding sync row failed', [
                    'user_id' => (int)$userId,
                    'error' => $e->getMessage(),
                    'reference' => $row['reference'] ?? null,
                ]);
            }
        }

        return [
            'status' => 'ok',
            'processed' => $processed,
            'posted' => $posted,
            'reconciled' => $reconciled,
            'disputed' => $disputed,
            'message' => $posted > 0
                ? 'Wallet funding sync completed successfully.'
                : ($reconciled > 0
                    ? ($disputed > 0
                        ? 'Wallet funding sync completed and flagged one or more pre-credit amount disputes.'
                        : 'Wallet funding sync completed and confirmed pending wallet pre-credits without double crediting the wallet.')
                    : 'No new DVA funding transactions were found for this customer.'),
        ];
    }
}

if (!function_exists('nivasityListWalletFundingSyncTargets')) {
    function nivasityListWalletFundingSyncTargets($conn, $options = []) {
        $userId = (int)($options['user_id'] ?? 0);
        $limit = (int)($options['limit'] ?? 0);

        $where = [
            "LOWER(COALESCE(va.provider, '')) = 'paystack'",
            "(COALESCE(va.provider_account_id, '') <> '' OR COALESCE(va.account_number, '') <> '')",
        ];

        if ($userId > 0) {
            $where[] = "w.user_id = $userId";
        }

        $limitSql = $limit > 0 ? ' LIMIT ' . $limit : '';
        $sql = "SELECT
                    w.id AS wallet_id,
                    w.user_id,
                    MAX(NULLIF(va.provider_account_id, '')) AS provider_account_id,
                    MAX(NULLIF(va.account_number, '')) AS account_number,
                    MAX(NULLIF(va.provider_customer_code, '')) AS provider_customer_code,
                    MAX(w.created_at) AS wallet_created_at
                FROM user_wallets w
                INNER JOIN wallet_virtual_accounts va ON va.wallet_id = w.id
                WHERE " . implode(' AND ', $where) . "
                GROUP BY w.id, w.user_id
                ORDER BY w.id ASC" . $limitSql;
        $rs = mysqli_query($conn, $sql);
        if (!$rs) {
            throw new Exception('Failed to load wallet funding sync targets: ' . mysqli_error($conn));
        }

        $targets = [];
        while ($row = mysqli_fetch_assoc($rs)) {
            $targets[] = $row;
        }

        return $targets;
    }
}

if (!function_exists('nivasityRunWalletFundingSweep')) {
    function nivasityRunWalletFundingSweep($conn, $options = []) {
        $source = trim((string)($options['source'] ?? 'bulk_refresh'));
        if ($source === '') {
            $source = 'bulk_refresh';
        }

        $targets = nivasityListWalletFundingSyncTargets($conn, $options);
        $summary = [
            'wallets_checked' => 0,
            'wallets_with_new_credits' => 0,
            'processed_rows' => 0,
            'posted_rows' => 0,
            'reconciled_rows' => 0,
            'disputed_rows' => 0,
            'failed_wallets' => 0,
        ];
        $results = [];

        foreach ($targets as $target) {
            $walletId = (int)($target['wallet_id'] ?? 0);
            $userId = (int)($target['user_id'] ?? 0);
            if ($walletId <= 0 || $userId <= 0) {
                continue;
            }

            $summary['wallets_checked']++;
            $result = [
                'wallet_id' => $walletId,
                'user_id' => $userId,
                'status' => 'pending',
                'processed' => 0,
                'posted' => 0,
                'reconciled' => 0,
                'disputed' => 0,
                'message' => '',
            ];

            try {
                $syncResult = nivasitySyncWalletFundingFromPaystack($conn, $userId, $source);
                $result['status'] = (string)($syncResult['status'] ?? 'ok');
                $result['processed'] = (int)($syncResult['processed'] ?? 0);
                $result['posted'] = (int)($syncResult['posted'] ?? 0);
                $result['reconciled'] = (int)($syncResult['reconciled'] ?? 0);
                $result['disputed'] = (int)($syncResult['disputed'] ?? 0);
                $result['message'] = trim((string)($syncResult['message'] ?? ''));

                $summary['processed_rows'] += $result['processed'];
                $summary['posted_rows'] += $result['posted'];
                $summary['reconciled_rows'] += $result['reconciled'];
                $summary['disputed_rows'] += $result['disputed'];
                if ($result['posted'] > 0) {
                    $summary['wallets_with_new_credits']++;
                }
            } catch (Throwable $e) {
                $result['status'] = 'error';
                $result['message'] = $e->getMessage();
                $summary['failed_wallets']++;
                nivasityWalletLog('Wallet funding bulk sweep failed', [
                    'wallet_id' => $walletId,
                    'user_id' => $userId,
                    'error' => $e->getMessage(),
                ]);
            }

            $results[] = $result;
        }

        return [
            'summary' => $summary,
            'results' => $results,
        ];
    }
}

if (!function_exists('nivasityDeterminePaystackWebhookIntent')) {
    function nivasityDeterminePaystackWebhookIntent($conn, $payload) {
        $data = $payload['data'] ?? [];
        $reference = trim((string)($data['reference'] ?? ''));

        if ($reference !== '' && nivasityReferenceBelongsToPurchaseFlow($conn, $reference)) {
            return 'purchase';
        }

        if (nivasityIsPaystackDedicatedNubanPayload($data)) {
            return 'wallet_funding';
        }

        $wallet = nivasityResolveWalletFromPaystackPayload($conn, $data, false);
        if ($wallet) {
            return 'wallet_funding';
        }

        return 'unknown';
    }
}

if (!function_exists('nivasityCreditWalletRefund')) {
    function nivasityCreditWalletRefund($conn, $payload) {
        $userId = (int)($payload['user_id'] ?? 0);
        $refundId = (int)($payload['refund_id'] ?? 0);
        $sourceRefId = trim((string)($payload['source_ref_id'] ?? ''));
        $amount = (int)round((float)($payload['amount'] ?? 0));
        $description = trim((string)($payload['description'] ?? 'Wallet refund'));
        $metadata = $payload['metadata'] ?? [];

        if ($userId <= 0 || $refundId <= 0 || $sourceRefId === '' || $amount <= 0) {
            throw new Exception('Invalid wallet refund payload');
        }

        $wallet = nivasityGetUserWallet($conn, $userId);
        if (!$wallet || (int)($wallet['id'] ?? 0) <= 0) {
            throw new Exception('User wallet not found for refund');
        }

        $walletId = (int)$wallet['id'];
        $reference = 'wallet_refund:' . $refundId;
        $referenceSafe = mysqli_real_escape_string($conn, $reference);
        $existingSql = "SELECT id FROM wallet_ledger_entries WHERE wallet_id = $walletId AND reference = '$referenceSafe' LIMIT 1";
        $existingRs = mysqli_query($conn, $existingSql);
        if ($existingRs && mysqli_num_rows($existingRs) > 0) {
            return [
                'status' => 'exists',
                'wallet_id' => $walletId,
                'amount' => $amount,
            ];
        }

        $walletLockSql = "SELECT balance FROM user_wallets WHERE id = $walletId LIMIT 1 FOR UPDATE";
        $walletLockRs = mysqli_query($conn, $walletLockSql);
        if (!$walletLockRs || mysqli_num_rows($walletLockRs) < 1) {
            throw new Exception('Unable to lock wallet for refund');
        }

        $walletRow = mysqli_fetch_assoc($walletLockRs);
        $balanceBefore = (int)($walletRow['balance'] ?? 0);
        $balanceAfter = $balanceBefore + $amount;
        $sourceRefSafe = mysqli_real_escape_string($conn, $sourceRefId);
        $descriptionSafe = mysqli_real_escape_string($conn, $description);
        $metadataSafe = mysqli_real_escape_string($conn, json_encode($metadata));

        $insertLedgerSql = "INSERT INTO wallet_ledger_entries (
                wallet_id, entry_type, amount, balance_before, balance_after, status,
                reference, provider_reference, description, metadata
            ) VALUES (
                $walletId, 'refund', $amount, $balanceBefore, $balanceAfter, 'posted',
                '$referenceSafe', '$sourceRefSafe', '$descriptionSafe', '$metadataSafe'
            )";
        if (!mysqli_query($conn, $insertLedgerSql)) {
            throw new Exception('Failed to insert wallet refund ledger entry: ' . mysqli_error($conn));
        }

        $updateWalletSql = "UPDATE user_wallets SET balance = $balanceAfter, updated_at = NOW() WHERE id = $walletId";
        if (!mysqli_query($conn, $updateWalletSql)) {
            throw new Exception('Failed to apply wallet refund balance: ' . mysqli_error($conn));
        }

        nivasityWalletLog('Credited wallet refund', [
            'wallet_id' => $walletId,
            'user_id' => $userId,
            'refund_id' => $refundId,
            'source_ref_id' => $sourceRefId,
            'amount' => $amount,
        ]);

        nivasitySendWalletAlert($conn, $userId, 'refund', [
            'amount' => $amount,
            'balance_after' => $balanceAfter,
            'reference' => $sourceRefId,
            'description' => $description,
        ]);

        return [
            'status' => 'credited',
            'wallet_id' => $walletId,
            'amount' => $amount,
            'balance_after' => $balanceAfter,
        ];
    }
}

if (!function_exists('nivasityAdjustSchoolPayableForRefund')) {
    function nivasityAdjustSchoolPayableForRefund($conn, $sourceRefId, $refundAmount, $metadata = []) {
        $sourceRefId = trim((string)$sourceRefId);
        $refundAmount = (int)round((float)$refundAmount);
        if ($sourceRefId === '' || $refundAmount <= 0) {
            return [
                'status' => 'ignored',
                'refunded' => 0,
            ];
        }

        $sourceRefSafe = mysqli_real_escape_string($conn, $sourceRefId);
        $ledgerSql = "SELECT * FROM school_payable_ledger WHERE source_ref_id = '$sourceRefSafe' LIMIT 1 FOR UPDATE";
        $ledgerRs = mysqli_query($conn, $ledgerSql);
        if (!$ledgerRs || mysqli_num_rows($ledgerRs) < 1) {
            return [
                'status' => 'missing',
                'refunded' => 0,
            ];
        }

        $ledgerRow = mysqli_fetch_assoc($ledgerRs);
        $ledgerId = (int)($ledgerRow['id'] ?? 0);
        $schoolId = (int)($ledgerRow['school_id'] ?? 0);
        $itemSubtotal = (int)($ledgerRow['item_subtotal'] ?? 0);
        $existingRefundAmount = (int)($ledgerRow['refund_amount'] ?? 0);
        $existingConsumedAmount = (int)($ledgerRow['refund_consumed_amount'] ?? 0);
        $existingPayableAmount = (int)($ledgerRow['payable_amount'] ?? 0);
        $settledAmount = (int)($ledgerRow['settled_amount'] ?? 0);
        $existingCarryForward = (int)($ledgerRow['carry_forward_amount'] ?? 0);

        $maxNativeRefundAmount = max(0, $itemSubtotal - $existingConsumedAmount);
        $newRefundAmount = min($maxNativeRefundAmount, $existingRefundAmount + $refundAmount);
        $effectiveDelta = max(0, $newRefundAmount - $existingRefundAmount);
        if ($effectiveDelta <= 0) {
            return [
                'status' => 'exists',
                'refunded' => 0,
            ];
        }

        $newPayableAmount = max(0, $itemSubtotal - $newRefundAmount - $existingConsumedAmount);
        $payableReduction = max(0, $existingPayableAmount - $newPayableAmount);
        $carryForwardDelta = max(0, $settledAmount - $newPayableAmount);
        $pendingReduction = max(0, $payableReduction - $carryForwardDelta);

        if ($schoolId > 0 && ($pendingReduction > 0 || $carryForwardDelta > 0)) {
            $walletSql = "SELECT * FROM school_internal_wallets WHERE school_id = $schoolId LIMIT 1 FOR UPDATE";
            $walletRs = mysqli_query($conn, $walletSql);
            if ($walletRs && mysqli_num_rows($walletRs) > 0) {
                $walletRow = mysqli_fetch_assoc($walletRs);
                $currentBalance = (int)($walletRow['current_balance'] ?? 0);
                $pendingBalance = (int)($walletRow['pending_payout_balance'] ?? 0);
                $carryForwardBalance = (int)($walletRow['carry_forward_balance'] ?? 0);
                $newCurrentBalance = max(0, $currentBalance - $pendingReduction);
                $newPendingBalance = max(0, $pendingBalance - $pendingReduction);
                $newCarryForwardBalance = $carryForwardBalance + $carryForwardDelta;

                $updateSchoolWalletSql = "UPDATE school_internal_wallets
                                          SET current_balance = $newCurrentBalance,
                                              pending_payout_balance = $newPendingBalance,
                                              carry_forward_balance = $newCarryForwardBalance,
                                              updated_at = NOW()
                                          WHERE school_id = $schoolId";
                if (!mysqli_query($conn, $updateSchoolWalletSql)) {
                    throw new Exception('Failed to adjust school wallet for refund: ' . mysqli_error($conn));
                }
            }
        }

        $mergedMetadata = [];
        $existingMetadata = json_decode((string)($ledgerRow['metadata'] ?? ''), true);
        if (is_array($existingMetadata)) {
            $mergedMetadata = $existingMetadata;
        }
        $metadataPayload = is_array($metadata) ? $metadata : [];
        $adjustmentSource = trim((string)($metadataPayload['source'] ?? 'wallet_refund'));
        if ($adjustmentSource === '') {
            $adjustmentSource = 'wallet_refund';
        }
        unset($metadataPayload['source']);
        $mergedMetadata['refund_adjustment'] = array_merge([
            'source' => $adjustmentSource,
            'refund_amount_delta' => $effectiveDelta,
        ], $metadataPayload);
        $metadataSafe = mysqli_real_escape_string($conn, json_encode($mergedMetadata));
        $newCarryForwardAmount = $existingCarryForward + $carryForwardDelta;

        if ($newPayableAmount <= 0 && $newCarryForwardAmount > 0) {
            $newStatus = 'carry_forward';
        } elseif ($settledAmount > 0 && $settledAmount < $newPayableAmount) {
            $newStatus = 'partially_settled';
        } elseif ($settledAmount >= $newPayableAmount && $newPayableAmount > 0) {
            $newStatus = 'settled';
        } else {
            $newStatus = 'pending';
        }

        $updateLedgerSql = "UPDATE school_payable_ledger
                            SET refund_amount = $newRefundAmount,
                                payable_amount = $newPayableAmount,
                                carry_forward_amount = $newCarryForwardAmount,
                                status = '$newStatus',
                                metadata = '$metadataSafe',
                                updated_at = NOW()
                            WHERE id = $ledgerId";
        if (!mysqli_query($conn, $updateLedgerSql)) {
            throw new Exception('Failed to adjust school payable ledger for refund: ' . mysqli_error($conn));
        }

        nivasityWalletLog('Adjusted school payable for refund', [
            'source_ref_id' => $sourceRefId,
            'school_id' => $schoolId,
            'refund_delta' => $effectiveDelta,
            'new_payable_amount' => $newPayableAmount,
            'carry_forward_delta' => $carryForwardDelta,
        ]);

        return [
            'status' => 'adjusted',
            'refunded' => $effectiveDelta,
            'new_payable_amount' => $newPayableAmount,
            'carry_forward_delta' => $carryForwardDelta,
        ];
    }
}

if (!function_exists('nivasityProcessWalletCheckout')) {
    function nivasityProcessWalletCheckout($conn, $refId, $userId, $sourceChannel = 'web', $walletPin = null) {
        $refId = trim((string)$refId);
        $refIdSafe = mysqli_real_escape_string($conn, $refId);
        $userId = (int)$userId;
        $sourceChannel = strtolower(trim((string)$sourceChannel));
        $sourceChannel = $sourceChannel !== '' ? $sourceChannel : 'web';

        if ($refId === '' || $userId <= 0) {
            throw new Exception('Invalid wallet checkout request');
        }

        nivasityVerifyWalletPin($conn, $userId, $walletPin);

        return withTxProcessingLock($conn, $refId, function() use ($conn, $refId, $refIdSafe, $userId, $sourceChannel) {
            $wallet = nivasityGetUserWallet($conn, $userId);
            if (!$wallet || (int)($wallet['id'] ?? 0) <= 0) {
                throw new Exception('Create your Nivasity Wallet before paying with wallet');
            }
            if ((string)($wallet['status'] ?? 'active') !== 'active') {
                throw new Exception('Your Nivasity Wallet is not active');
            }

            $processedQuery = mysqli_query($conn, "SELECT id, amount FROM transactions WHERE ref_id = '$refIdSafe' ORDER BY id DESC LIMIT 1");
            $txExists = $processedQuery && mysqli_num_rows($processedQuery) > 0;
            $txRow = $txExists ? mysqli_fetch_assoc($processedQuery) : null;
            $manualCountRow = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS c FROM manuals_bought WHERE ref_id = '$refIdSafe' AND buyer = $userId"));
            $eventCountRow = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS c FROM event_tickets WHERE ref_id = '$refIdSafe' AND buyer = $userId"));
            $deliveryCount = (int)($manualCountRow['c'] ?? 0) + (int)($eventCountRow['c'] ?? 0);
            $cartCountRow = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS c FROM cart WHERE ref_id = '$refIdSafe' AND user_id = $userId"));
            $cartCount = (int)($cartCountRow['c'] ?? 0);

            if (($deliveryCount > 0) && ($cartCount <= 0 || $deliveryCount >= $cartCount)) {
                $refundApplied = consumeReservationsForSettledTx($conn, $refId);
                mysqli_query($conn, "UPDATE cart SET status = 'confirmed' WHERE ref_id = '$refIdSafe'");
                return [
                    'status' => 'success',
                    'already_processed' => true,
                    'total_amount' => $txRow && isset($txRow['amount']) ? (float)$txRow['amount'] : 0,
                    'refund_applied' => (int)$refundApplied,
                    'manual_ids' => [],
                    'event_ids' => [],
                    'wallet_balance_after' => (int)($wallet['balance'] ?? 0),
                ];
            }

            mysqli_begin_transaction($conn);
            try {
                $walletLockSql = "SELECT w.id, w.school_id, w.balance, w.status, u.school AS user_school
                                  FROM user_wallets w
                                  INNER JOIN users u ON u.id = w.user_id
                                  WHERE w.user_id = $userId LIMIT 1 FOR UPDATE";
                $walletLockRs = mysqli_query($conn, $walletLockSql);
                if (!$walletLockRs || mysqli_num_rows($walletLockRs) < 1) {
                    throw new Exception('Wallet not found for checkout');
                }

                $walletRow = mysqli_fetch_assoc($walletLockRs);

                // The wallet copies the school once at creation; follow the student if they moved school.
                $userSchool = (int)($walletRow['user_school'] ?? 0);
                if ($userSchool > 0 && $userSchool !== (int)$walletRow['school_id']) {
                    error_log("Wallet checkout: wallet {$walletRow['id']} school {$walletRow['school_id']} -> $userSchool for user $userId");
                    if (!mysqli_query($conn, "UPDATE user_wallets SET school_id = $userSchool WHERE id = " . (int)$walletRow['id'])) {
                        throw new Exception('Failed to update wallet school: ' . mysqli_error($conn));
                    }
                    $walletRow['school_id'] = $userSchool;
                }
                if ((string)($walletRow['status'] ?? 'active') !== 'active') {
                    throw new Exception('Your Nivasity Wallet is not active');
                }

                $walletId = (int)($walletRow['id'] ?? 0);
                $schoolId = (int)($walletRow['school_id'] ?? 0);
                $balanceBefore = (int)($walletRow['balance'] ?? 0);

                $cartQuery = mysqli_query($conn, "SELECT * FROM cart WHERE ref_id = '$refIdSafe' AND user_id = $userId FOR UPDATE");
                if (!$cartQuery || mysqli_num_rows($cartQuery) < 1) {
                    throw new Exception('Cart data not found for wallet checkout');
                }

                $manualIds = [];
                $eventIds = [];
                $sumAmount = 0;
                $itemsProcessed = 0;
                $status = 'successful';

                while ($row = mysqli_fetch_assoc($cartQuery)) {
                    $itemId = (int)$row['item_id'];
                    $type = (string)$row['type'];

                    if ($type === 'manual') {
                        $manualRs = mysqli_query($conn, "SELECT price, user_id FROM manuals WHERE id = $itemId AND school_id = $schoolId LIMIT 1");
                        if (!$manualRs || mysqli_num_rows($manualRs) < 1) {
                            throw new Exception('Unable to resolve a material in wallet checkout');
                        }

                        $manualRow = mysqli_fetch_assoc($manualRs);
                        $price = (int)round((float)$manualRow['price']);
                        $sellerId = (int)$manualRow['user_id'];
                        $sumAmount += $price;
                        $manualIds[] = $itemId;

                        $existsRs = mysqli_query($conn, "SELECT 1 FROM manuals_bought WHERE ref_id = '$refIdSafe' AND manual_id = $itemId AND buyer = $userId LIMIT 1");
                        if (!$existsRs) {
                            throw new Exception('Failed to validate material purchase state');
                        }
                        if (mysqli_num_rows($existsRs) < 1) {
                            $insertManualSql = "INSERT INTO manuals_bought (manual_id, price, seller, buyer, ref_id, status, school_id) VALUES ($itemId, $price, $sellerId, $userId, '$refIdSafe', '$status', $schoolId)";
                            if (!mysqli_query($conn, $insertManualSql)) {
                                throw new Exception('Failed to deliver material with wallet checkout: ' . mysqli_error($conn));
                            }
                        }
                        $itemsProcessed++;
                    } elseif ($type === 'event') {
                        $eventRs = mysqli_query($conn, "SELECT price, user_id FROM events WHERE id = $itemId LIMIT 1");
                        if (!$eventRs || mysqli_num_rows($eventRs) < 1) {
                            throw new Exception('Unable to resolve an event in wallet checkout');
                        }

                        $eventRow = mysqli_fetch_assoc($eventRs);
                        $price = (int)round((float)$eventRow['price']);
                        $sellerId = (int)$eventRow['user_id'];
                        $sumAmount += $price;
                        $eventIds[] = $itemId;

                        $existsRs = mysqli_query($conn, "SELECT 1 FROM event_tickets WHERE ref_id = '$refIdSafe' AND event_id = $itemId AND buyer = $userId LIMIT 1");
                        if (!$existsRs) {
                            throw new Exception('Failed to validate event ticket state');
                        }
                        if (mysqli_num_rows($existsRs) < 1) {
                            $insertEventSql = "INSERT INTO event_tickets (event_id, price, seller, buyer, ref_id, status) VALUES ($itemId, $price, $sellerId, $userId, '$refIdSafe', '$status')";
                            if (!mysqli_query($conn, $insertEventSql)) {
                                throw new Exception('Failed to deliver event ticket with wallet checkout: ' . mysqli_error($conn));
                            }
                        }
                        $itemsProcessed++;
                    }
                }

                if ($itemsProcessed < 1 || $sumAmount <= 0) {
                    throw new Exception('No cart items were fulfilled for wallet checkout');
                }

                $gatewayCharges = function_exists('calculateGatewayCharges') ? calculateGatewayCharges($sumAmount) : ['charge' => 0];
                $walletFee = nivasityGetWalletHandlingFeeBreakdown($conn, $sumAmount, (int)($gatewayCharges['charge'] ?? 0), (int)$schoolId);
                $charge = (int)($walletFee['charge'] ?? 0);
                $chargeRecoveryState = nivasityGetWalletFundingChargeRecoveryState($conn, $walletId, true);
                $fundingChargeOutstandingBefore = (int)($chargeRecoveryState['outstanding_provider_charge'] ?? 0);
                $fundingChargeRecovered = min($charge, $fundingChargeOutstandingBefore);
                if ($fundingChargeRecovered > 0 && nivasityWalletFundingChargeTrackingColumnsExist($conn)) {
                    $fundingChargeRecovered = nivasityConsumeWalletFundingChargeTracking($conn, $walletId, $fundingChargeRecovered);
                }
                $profit = max(0, $charge - $fundingChargeRecovered);
                $totalAmount = (int)($walletFee['total_amount'] ?? $sumAmount);
                if ($balanceBefore < $totalAmount) {
                    throw new Exception('Insufficient wallet balance for this purchase');
                }

                $refundApplied = consumeReservationsCore($conn, $refId);
                $balanceAfter = $balanceBefore - $totalAmount;
                $ledgerReference = mysqli_real_escape_string($conn, 'wallet_purchase:' . $refId);
                $descriptionSafe = mysqli_real_escape_string($conn, 'Wallet purchase');
                $metadataSafe = mysqli_real_escape_string($conn, json_encode([
                    'source_ref_id' => $refId,
                    'source_channel' => $sourceChannel,
                    'manual_ids' => $manualIds,
                    'event_ids' => $eventIds,
                    'funding_charge_recovered' => $fundingChargeRecovered,
                    'funding_charge_recovery' => [
                        'outstanding_before' => $fundingChargeOutstandingBefore,
                        'recovered_amount' => $fundingChargeRecovered,
                        'outstanding_after' => max(0, $fundingChargeOutstandingBefore - $fundingChargeRecovered),
                        'charge_amount' => $charge,
                        'profit_amount' => $profit,
                        'total_provider_charge' => (int)($chargeRecoveryState['total_provider_charge'] ?? 0),
                        'recovered_before' => (int)($chargeRecoveryState['recovered_provider_charge'] ?? 0),
                        'recovered_after' => (int)($chargeRecoveryState['recovered_provider_charge'] ?? 0) + $fundingChargeRecovered,
                    ],
                ]));

                $insertLedgerSql = "INSERT INTO wallet_ledger_entries (
                        wallet_id, entry_type, amount, balance_before, balance_after, status,
                        reference, provider_reference, description, metadata
                    ) VALUES (
                        $walletId, 'debit', $totalAmount, $balanceBefore, $balanceAfter, 'posted',
                        '$ledgerReference', '$refIdSafe', '$descriptionSafe', '$metadataSafe'
                    )";
                if (!mysqli_query($conn, $insertLedgerSql)) {
                    throw new Exception('Failed to record wallet debit: ' . mysqli_error($conn));
                }

                $updateWalletSql = "UPDATE user_wallets SET balance = $balanceAfter, updated_at = NOW() WHERE id = $walletId";
                if (!mysqli_query($conn, $updateWalletSql)) {
                    throw new Exception('Failed to debit wallet balance: ' . mysqli_error($conn));
                }

                $existingTxRs = mysqli_query($conn, "SELECT id FROM transactions WHERE ref_id = '$refIdSafe' ORDER BY id DESC LIMIT 1 FOR UPDATE");
                if (!$existingTxRs) {
                    throw new Exception('Failed to inspect wallet purchase transaction: ' . mysqli_error($conn));
                }
                if (mysqli_num_rows($existingTxRs) > 0) {
                    $updateTxSql = "UPDATE transactions
                                    SET user_id = $userId, amount = $totalAmount, charge = $charge, profit = $profit, refund = 0, status = 'successful', medium = 'NIVASITY', payment_channel = 'wallet', transaction_context = 'purchase'
                                    WHERE ref_id = '$refIdSafe'";
                    if (!mysqli_query($conn, $updateTxSql)) {
                        throw new Exception('Failed to update wallet purchase transaction: ' . mysqli_error($conn));
                    }
                } else {
                    $insertTxSql = "INSERT INTO transactions (ref_id, user_id, amount, charge, profit, refund, status, medium, payment_channel, transaction_context)
                                    VALUES ('$refIdSafe', $userId, $totalAmount, $charge, $profit, 0, 'successful', 'NIVASITY', 'wallet', 'purchase')";
                    if (!mysqli_query($conn, $insertTxSql)) {
                        throw new Exception('Failed to record wallet purchase transaction: ' . mysqli_error($conn));
                    }
                }

                $payableResult = nivasityRecordSchoolPayable($conn, [
                    'school_id' => $schoolId,
                    'source_ref_id' => $refId,
                    'payer_user_id' => $userId,
                    'source_medium' => 'NIVASITY',
                    'source_channel' => $sourceChannel,
                    'item_subtotal' => $sumAmount,
                    'collected_total' => $totalAmount,
                    'charge_amount' => $charge,
                    'refund_amount' => $refundApplied,
                    'metadata' => [
                        'handler' => 'wallet_checkout',
                        'payment_channel' => 'wallet',
                    ],
                ]);

                mysqli_query($conn, "UPDATE cart SET status = 'confirmed' WHERE ref_id = '$refIdSafe'");
                mysqli_commit($conn);

                nivasityWalletLog('Processed wallet checkout', [
                    'user_id' => $userId,
                    'ref_id' => $refId,
                    'amount' => $totalAmount,
                    'charge' => $charge,
                    'profit' => $profit,
                    'funding_charge_recovered' => $fundingChargeRecovered,
                    'refund_applied' => $refundApplied,
                    'payable_status' => $payableResult['status'] ?? null,
                ]);

                nivasitySendWalletAlert($conn, $userId, 'debit', [
                    'amount' => $totalAmount,
                    'balance_after' => $balanceAfter,
                    'reference' => $refId,
                    'description' => 'Wallet payment for order ' . $refId,
                ]);

                return [
                    'status' => 'success',
                    'already_processed' => false,
                    'total_amount' => $totalAmount,
                    'charge' => $charge,
                    'profit' => $profit,
                    'funding_charge_recovered' => $fundingChargeRecovered,
                    'refund_applied' => (int)$refundApplied,
                    'manual_ids' => $manualIds,
                    'event_ids' => $eventIds,
                    'wallet_balance_after' => $balanceAfter,
                ];
            } catch (Throwable $e) {
                mysqli_rollback($conn);
                throw $e;
            }
        });
    }
}

if (!function_exists('nivasitySettlementCapPerSchool')) {
    function nivasitySettlementCapPerSchool() {
        return 6000000;
    }
}

if (!function_exists('nivasityGetSchoolSettlementAccount')) {
    function nivasityGetSchoolSettlementAccount($conn, $schoolId) {
        $schoolId = (int)$schoolId;
        if ($schoolId <= 0) {
            return null;
        }

        $sql = "SELECT sa.*, s.name AS school_name
                FROM settlement_accounts sa
                LEFT JOIN schools s ON s.id = sa.school_id
                WHERE sa.school_id = $schoolId
                  AND sa.type = 'school'
                  AND (sa.status = 'active' OR sa.status IS NULL OR sa.status = '')
                ORDER BY sa.id DESC
                LIMIT 1";
        $rs = mysqli_query($conn, $sql);
        if ($rs && mysqli_num_rows($rs) > 0) {
            return mysqli_fetch_assoc($rs);
        }

        return null;
    }
}

if (!function_exists('nivasityGetSettlementProvider')) {
    function nivasityGetSettlementProvider($settlementAccount) {
        $gateway = strtolower(trim((string)($settlementAccount['gateway'] ?? '')));
        if (in_array($gateway, ['paystack', 'flutterwave'], true)) {
            return $gateway;
        }

        if (!empty($settlementAccount['flw_id'])) {
            return 'flutterwave';
        }

        return 'paystack';
    }
}

if (!function_exists('nivasitySettlementRequest')) {
    function nivasitySettlementRequest($url, $method, $payload, $headers = []) {
        $curl = curl_init();
        $encodedPayload = $payload === null ? null : json_encode($payload);
        $mergedHeaders = array_merge(['Content-Type: application/json'], $headers);

        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_HTTPHEADER => $mergedHeaders,
        ]);

        if ($encodedPayload !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $encodedPayload);
        }

        $rawBody = curl_exec($curl);
        $curlError = curl_error($curl);
        $statusCode = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        $decoded = is_string($rawBody) ? json_decode($rawBody, true) : null;

        return [
            'ok' => $curlError === '' && $statusCode >= 200 && $statusCode < 300,
            'status_code' => $statusCode,
            'error' => $curlError,
            'raw_body' => $rawBody,
            'data' => is_array($decoded) ? $decoded : null,
        ];
    }
}

if (!function_exists('nivasityBuildSettlementBatchReference')) {
    function nivasityBuildSettlementBatchReference($schoolId, $scheduledFor) {
        $schoolId = (int)$schoolId;
        $scheduledFor = preg_replace('/[^0-9]/', '', (string)$scheduledFor);
        if ($scheduledFor === '') {
            $scheduledFor = date('Ymd');
        }

        return sprintf('settle_%d_%s_%s', $schoolId, $scheduledFor, substr(str_replace('.', '', (string)microtime(true)), -8));
    }
}

if (!function_exists('nivasityCreatePaystackTransferRecipient')) {
    function nivasityCreatePaystackTransferRecipient($settlementAccount) {
        require_once __DIR__ . '/../config/fw.php';

        if (!defined('PAYSTACK_SECRET_KEY') || PAYSTACK_SECRET_KEY === '') {
            throw new Exception('Paystack secret key is not configured for settlement transfers');
        }

        $payload = [
            'type' => 'nuban',
            'name' => (string)($settlementAccount['acct_name'] ?? ''),
            'account_number' => (string)($settlementAccount['acct_number'] ?? ''),
            'bank_code' => (string)($settlementAccount['bank'] ?? ''),
            'currency' => 'NGN',
        ];

        $response = nivasitySettlementRequest(
            'https://api.paystack.co/transferrecipient',
            'POST',
            $payload,
            ['Authorization: Bearer ' . PAYSTACK_SECRET_KEY]
        );

        if (!$response['ok'] || empty($response['data']['status']) || empty($response['data']['data']['recipient_code'])) {
            $message = $response['error'] !== '' ? $response['error'] : (string)($response['raw_body'] ?? 'Unable to create Paystack transfer recipient');
            throw new Exception('Paystack transfer recipient creation failed: ' . $message);
        }

        return [
            'recipient_code' => (string)$response['data']['data']['recipient_code'],
            'raw_response' => $response['data'],
        ];
    }
}

if (!function_exists('nivasityInitiatePaystackSettlementTransfer')) {
    function nivasityInitiatePaystackSettlementTransfer($settlementAccount, $amount, $batchReference, $narration) {
        require_once __DIR__ . '/../config/fw.php';

        if (!defined('PAYSTACK_SECRET_KEY') || PAYSTACK_SECRET_KEY === '') {
            throw new Exception('Paystack secret key is not configured for settlement transfers');
        }

        $recipient = nivasityCreatePaystackTransferRecipient($settlementAccount);
        $payload = [
            'source' => 'balance',
            'amount' => (int)$amount * 100,
            'recipient' => $recipient['recipient_code'],
            'reason' => (string)$narration,
            'reference' => (string)$batchReference,
        ];

        $response = nivasitySettlementRequest(
            'https://api.paystack.co/transfer',
            'POST',
            $payload,
            ['Authorization: Bearer ' . PAYSTACK_SECRET_KEY]
        );

        if (!$response['ok'] || empty($response['data']['status'])) {
            $message = $response['error'] !== '' ? $response['error'] : (string)($response['raw_body'] ?? 'Unable to create Paystack transfer');
            throw new Exception('Paystack settlement transfer failed: ' . $message);
        }

        $transferData = $response['data']['data'] ?? [];

        return [
            'provider' => 'paystack',
            'provider_reference' => (string)($transferData['reference'] ?? $batchReference),
            'provider_status' => (string)($transferData['status'] ?? 'pending'),
            'raw_response' => $response['data'],
        ];
    }
}

if (!function_exists('nivasityInitiateFlutterwaveSettlementTransfer')) {
    function nivasityInitiateFlutterwaveSettlementTransfer($settlementAccount, $amount, $batchReference, $narration) {
        require_once __DIR__ . '/../config/fw.php';

        if (!defined('FLW_SECRET_KEY') || FLW_SECRET_KEY === '') {
            throw new Exception('Flutterwave secret key is not configured for settlement transfers');
        }

        $payload = [
            'account_bank' => (string)($settlementAccount['bank'] ?? ''),
            'account_number' => (string)($settlementAccount['acct_number'] ?? ''),
            'amount' => (int)$amount,
            'currency' => 'NGN',
            'narration' => (string)$narration,
            'reference' => (string)$batchReference,
            'debit_currency' => 'NGN',
        ];

        $response = nivasitySettlementRequest(
            'https://api.flutterwave.com/v3/transfers',
            'POST',
            $payload,
            ['Authorization: Bearer ' . FLW_SECRET_KEY]
        );

        if (!$response['ok'] || strtolower((string)($response['data']['status'] ?? '')) !== 'success') {
            $message = $response['error'] !== '' ? $response['error'] : (string)($response['raw_body'] ?? 'Unable to create Flutterwave transfer');
            throw new Exception('Flutterwave settlement transfer failed: ' . $message);
        }

        $transferData = $response['data']['data'] ?? [];

        return [
            'provider' => 'flutterwave',
            'provider_reference' => (string)($transferData['reference'] ?? $batchReference),
            'provider_status' => (string)($transferData['status'] ?? 'pending'),
            'raw_response' => $response['data'],
        ];
    }
}

if (!function_exists('nivasityInitiateSchoolSettlementTransfer')) {
    function nivasityInitiateSchoolSettlementTransfer($settlementAccount, $amount, $batchReference, $dryRun = false) {
        $amount = (int)$amount;
        if ($amount <= 0) {
            throw new Exception('Settlement transfer amount must be greater than zero');
        }

        $provider = nivasityGetSettlementProvider($settlementAccount);
        $schoolName = trim((string)($settlementAccount['school_name'] ?? 'school'));
        $narration = sprintf('Nivasity school settlement for %s', $schoolName);

        if ($dryRun) {
            return [
                'provider' => $provider,
                'provider_reference' => $batchReference,
                'provider_status' => 'dry_run',
                'raw_response' => [
                    'status' => true,
                    'message' => 'Dry run only',
                ],
            ];
        }

        if ($provider === 'flutterwave') {
            return nivasityInitiateFlutterwaveSettlementTransfer($settlementAccount, $amount, $batchReference, $narration);
        }

        return nivasityInitiatePaystackSettlementTransfer($settlementAccount, $amount, $batchReference, $narration);
    }
}

if (!function_exists('nivasityStageSchoolSettlementBatch')) {
    function nivasityStageSchoolSettlementBatch($conn, $schoolId, $scheduledFor, $dryRun = false) {
        $schoolId = (int)$schoolId;
        $scheduledFor = trim((string)$scheduledFor);
        if ($schoolId <= 0) {
            return ['status' => 'ignored', 'message' => 'Invalid school'];
        }
        if ($scheduledFor === '') {
            $scheduledFor = date('Y-m-d');
        }

        mysqli_begin_transaction($conn);
        try {
            $walletSql = "SELECT siw.*, s.name AS school_name
                          FROM school_internal_wallets siw
                          LEFT JOIN schools s ON s.id = siw.school_id
                          WHERE siw.school_id = $schoolId
                          LIMIT 1 FOR UPDATE";
            $walletRs = mysqli_query($conn, $walletSql);
            if (!$walletRs || mysqli_num_rows($walletRs) < 1) {
                mysqli_commit($conn);
                return ['status' => 'no_wallet', 'message' => 'School internal wallet not found'];
            }

            $walletRow = mysqli_fetch_assoc($walletRs);
            $pendingBalance = (int)($walletRow['pending_payout_balance'] ?? 0);
            $schoolName = (string)($walletRow['school_name'] ?? ('School #' . $schoolId));
            if ((string)($walletRow['status'] ?? 'active') !== 'active' || $pendingBalance <= 0) {
                mysqli_commit($conn);
                return [
                    'status' => 'no_funds',
                    'school_id' => $schoolId,
                    'school_name' => $schoolName,
                    'message' => 'No pending settlement balance',
                ];
            }

            $processingSql = "SELECT id, batch_reference FROM settlement_batches WHERE school_id = $schoolId AND status = 'processing' ORDER BY id DESC LIMIT 1";
            $processingRs = mysqli_query($conn, $processingSql);
            if ($processingRs && mysqli_num_rows($processingRs) > 0) {
                $processingRow = mysqli_fetch_assoc($processingRs);
                mysqli_commit($conn);
                return [
                    'status' => 'processing',
                    'school_id' => $schoolId,
                    'school_name' => $schoolName,
                    'batch_id' => (int)($processingRow['id'] ?? 0),
                    'batch_reference' => $processingRow['batch_reference'] ?? null,
                    'message' => 'School already has a processing settlement batch',
                ];
            }

            $settlementAccount = nivasityGetSchoolSettlementAccount($conn, $schoolId);
            if (!$settlementAccount) {
                mysqli_commit($conn);
                return [
                    'status' => 'missing_account',
                    'school_id' => $schoolId,
                    'school_name' => $schoolName,
                    'message' => 'School settlement account not found',
                ];
            }

            $capAmount = nivasitySettlementCapPerSchool();
            $targetAmount = min($pendingBalance, $capAmount);
            // Payments that settle to a secondary payout account are paid out by the command
            // center per account; this legacy sweep only ever pays the school's main account.
            $mainBucketOnly = nivasitySchoolPayableLedgerHasColumn($conn, 'settlement_account_id')
                ? ' AND settlement_account_id IS NULL'
                : '';
            $ledgerSql = "SELECT id, source_ref_id, payable_amount, settled_amount, created_at
                          FROM school_payable_ledger
                          WHERE school_id = $schoolId
                            AND payable_amount > settled_amount$mainBucketOnly
                          ORDER BY created_at ASC, id ASC
                          FOR UPDATE";
            $ledgerRs = mysqli_query($conn, $ledgerSql);
            if (!$ledgerRs) {
                throw new Exception('Failed to load school payable ledger for settlement staging: ' . mysqli_error($conn));
            }

            $allocatedItems = [];
            $allocatedAmount = 0;
            while ($ledgerRow = mysqli_fetch_assoc($ledgerRs)) {
                $outstanding = max(0, (int)$ledgerRow['payable_amount'] - (int)$ledgerRow['settled_amount']);
                if ($outstanding <= 0) {
                    continue;
                }
                $remaining = $targetAmount - $allocatedAmount;
                if ($remaining <= 0) {
                    break;
                }
                $allocation = min($outstanding, $remaining);
                $allocatedItems[] = [
                    'ledger_id' => (int)$ledgerRow['id'],
                    'source_ref_id' => (string)$ledgerRow['source_ref_id'],
                    'allocated_amount' => (int)$allocation,
                ];
                $allocatedAmount += $allocation;
            }

            if ($allocatedAmount <= 0 || empty($allocatedItems)) {
                mysqli_commit($conn);
                return [
                    'status' => 'no_eligible_records',
                    'school_id' => $schoolId,
                    'school_name' => $schoolName,
                    'message' => 'No payable records eligible for settlement',
                ];
            }

            $provider = nivasityGetSettlementProvider($settlementAccount);
            if ($dryRun) {
                mysqli_commit($conn);
                return [
                    'status' => 'dry_run',
                    'school_id' => $schoolId,
                    'school_name' => $schoolName,
                    'provider' => $provider,
                    'total_amount' => $allocatedAmount,
                    'total_records' => count($allocatedItems),
                    'batch_reference' => nivasityBuildSettlementBatchReference($schoolId, $scheduledFor),
                    'allocations' => $allocatedItems,
                ];
            }

            $batchReference = nivasityBuildSettlementBatchReference($schoolId, $scheduledFor);
            $batchReferenceSafe = mysqli_real_escape_string($conn, $batchReference);
            $providerSafe = mysqli_real_escape_string($conn, $provider);
            $notesSafe = mysqli_real_escape_string($conn, 'Cron-triggered school settlement');
            $insertBatchSql = "INSERT INTO settlement_batches (
                    school_id, scheduled_for, batch_reference, status, total_amount, total_records,
                    transfer_provider, started_at, notes
                ) VALUES (
                    $schoolId, '$scheduledFor', '$batchReferenceSafe', 'processing', $allocatedAmount, " . count($allocatedItems) . ",
                    '$providerSafe', NOW(), '$notesSafe'
                )";
            if (!mysqli_query($conn, $insertBatchSql)) {
                throw new Exception('Failed to create settlement batch: ' . mysqli_error($conn));
            }
            $batchId = (int)mysqli_insert_id($conn);

            foreach ($allocatedItems as $allocation) {
                $sourceRefSafe = mysqli_real_escape_string($conn, $allocation['source_ref_id']);
                $ledgerId = (int)$allocation['ledger_id'];
                $allocationAmount = (int)$allocation['allocated_amount'];
                $insertItemSql = "INSERT INTO settlement_batch_items (
                        settlement_batch_id, school_payable_ledger_id, source_ref_id, allocated_amount, status
                    ) VALUES (
                        $batchId, $ledgerId, '$sourceRefSafe', $allocationAmount, 'pending'
                    )";
                if (!mysqli_query($conn, $insertItemSql)) {
                    throw new Exception('Failed to create settlement batch item: ' . mysqli_error($conn));
                }
            }

            mysqli_commit($conn);

            return [
                'status' => 'staged',
                'batch_id' => $batchId,
                'batch_reference' => $batchReference,
                'school_id' => $schoolId,
                'school_name' => $schoolName,
                'provider' => $provider,
                'total_amount' => $allocatedAmount,
                'total_records' => count($allocatedItems),
                'allocations' => $allocatedItems,
                'settlement_account' => $settlementAccount,
            ];
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            throw $e;
        }
    }
}

if (!function_exists('nivasityCompleteSchoolSettlementBatch')) {
    function nivasityCompleteSchoolSettlementBatch($conn, $batchId, $providerReference, $providerResponse = []) {
        $batchId = (int)$batchId;
        if ($batchId <= 0) {
            throw new Exception('Invalid settlement batch id');
        }

        mysqli_begin_transaction($conn);
        try {
            $batchSql = "SELECT * FROM settlement_batches WHERE id = $batchId LIMIT 1 FOR UPDATE";
            $batchRs = mysqli_query($conn, $batchSql);
            if (!$batchRs || mysqli_num_rows($batchRs) < 1) {
                throw new Exception('Settlement batch not found for completion');
            }
            $batchRow = mysqli_fetch_assoc($batchRs);
            $schoolId = (int)($batchRow['school_id'] ?? 0);

            $itemsSql = "SELECT bi.id AS item_id, bi.allocated_amount, l.id AS ledger_id, l.payable_amount, l.settled_amount
                         FROM settlement_batch_items bi
                         INNER JOIN school_payable_ledger l ON l.id = bi.school_payable_ledger_id
                         WHERE bi.settlement_batch_id = $batchId
                         ORDER BY bi.id ASC
                         FOR UPDATE";
            $itemsRs = mysqli_query($conn, $itemsSql);
            if (!$itemsRs) {
                throw new Exception('Failed to load settlement batch items: ' . mysqli_error($conn));
            }

            $appliedTotal = 0;
            while ($itemRow = mysqli_fetch_assoc($itemsRs)) {
                $ledgerId = (int)$itemRow['ledger_id'];
                $allocatedAmount = (int)$itemRow['allocated_amount'];
                $payableAmount = (int)$itemRow['payable_amount'];
                $existingSettled = (int)$itemRow['settled_amount'];
                $newSettled = $existingSettled + $allocatedAmount;
                $newStatus = $newSettled >= $payableAmount ? 'settled' : 'partially_settled';

                $updateLedgerSql = "UPDATE school_payable_ledger
                                    SET settled_amount = $newSettled,
                                        status = '$newStatus',
                                        updated_at = NOW()
                                    WHERE id = $ledgerId";
                if (!mysqli_query($conn, $updateLedgerSql)) {
                    throw new Exception('Failed to update school payable ledger settlement state: ' . mysqli_error($conn));
                }

                $itemId = (int)$itemRow['item_id'];
                $updateItemSql = "UPDATE settlement_batch_items SET status = 'settled', updated_at = NOW() WHERE id = $itemId";
                if (!mysqli_query($conn, $updateItemSql)) {
                    throw new Exception('Failed to update settlement batch item state: ' . mysqli_error($conn));
                }

                $appliedTotal += $allocatedAmount;
            }

            $walletSql = "SELECT current_balance, pending_payout_balance FROM school_internal_wallets WHERE school_id = $schoolId LIMIT 1 FOR UPDATE";
            $walletRs = mysqli_query($conn, $walletSql);
            if (!$walletRs || mysqli_num_rows($walletRs) < 1) {
                throw new Exception('School internal wallet missing while completing settlement');
            }
            $walletRow = mysqli_fetch_assoc($walletRs);
            $newCurrentBalance = max(0, (int)$walletRow['current_balance'] - $appliedTotal);
            $newPendingBalance = max(0, (int)$walletRow['pending_payout_balance'] - $appliedTotal);
            $updateWalletSql = "UPDATE school_internal_wallets
                                SET current_balance = $newCurrentBalance,
                                    pending_payout_balance = $newPendingBalance,
                                    updated_at = NOW()
                                WHERE school_id = $schoolId";
            if (!mysqli_query($conn, $updateWalletSql)) {
                throw new Exception('Failed to update school internal wallet after settlement: ' . mysqli_error($conn));
            }

            $providerReferenceSafe = mysqli_real_escape_string($conn, (string)$providerReference);
            $providerResponseSafe = mysqli_real_escape_string($conn, json_encode($providerResponse));
            $updateBatchSql = "UPDATE settlement_batches
                               SET status = 'completed',
                                   total_amount = $appliedTotal,
                                   provider_reference = '$providerReferenceSafe',
                                   provider_response = '$providerResponseSafe',
                                   completed_at = NOW(),
                                   updated_at = NOW()
                               WHERE id = $batchId";
            if (!mysqli_query($conn, $updateBatchSql)) {
                throw new Exception('Failed to complete settlement batch: ' . mysqli_error($conn));
            }

            mysqli_commit($conn);

            nivasityWalletLog('Completed school settlement batch', [
                'batch_id' => $batchId,
                'school_id' => $schoolId,
                'amount' => $appliedTotal,
                'provider_reference' => $providerReference,
            ]);

            return [
                'status' => 'completed',
                'batch_id' => $batchId,
                'school_id' => $schoolId,
                'amount' => $appliedTotal,
            ];
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            throw $e;
        }
    }
}

if (!function_exists('nivasityFailSchoolSettlementBatch')) {
    function nivasityFailSchoolSettlementBatch($conn, $batchId, $errorMessage, $providerResponse = []) {
        $batchId = (int)$batchId;
        if ($batchId <= 0) {
            return;
        }

        mysqli_begin_transaction($conn);
        try {
            $errorSafe = mysqli_real_escape_string($conn, trim((string)$errorMessage));
            $providerResponseSafe = mysqli_real_escape_string($conn, json_encode($providerResponse));
            $updateBatchSql = "UPDATE settlement_batches
                               SET status = 'failed',
                                   provider_response = '$providerResponseSafe',
                                   last_error = '$errorSafe',
                                   failed_at = NOW(),
                                   updated_at = NOW()
                               WHERE id = $batchId";
            if (!mysqli_query($conn, $updateBatchSql)) {
                throw new Exception('Failed to mark settlement batch as failed: ' . mysqli_error($conn));
            }

            $updateItemsSql = "UPDATE settlement_batch_items SET status = 'failed', notes = '$errorSafe', updated_at = NOW() WHERE settlement_batch_id = $batchId";
            if (!mysqli_query($conn, $updateItemsSql)) {
                throw new Exception('Failed to mark settlement batch items as failed: ' . mysqli_error($conn));
            }

            mysqli_commit($conn);
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            throw $e;
        }
    }
}

if (!function_exists('nivasityRunSettlementSweep')) {
    function nivasityRunSettlementSweep($conn, $options = []) {
        $schoolId = (int)($options['school_id'] ?? 0);
        $limit = (int)($options['limit'] ?? 0);
        $dryRun = !empty($options['dry_run']);
        $force = !empty($options['force']);
        $scheduledFor = trim((string)($options['scheduled_for'] ?? date('Y-m-d')));

        if ($scheduledFor === '') {
            $scheduledFor = date('Y-m-d');
        }

        $dayOfWeek = (int)date('N', strtotime($scheduledFor));
        if (!$force && $dayOfWeek !== 5) {
            return [
                'status' => 'skipped',
                'message' => 'Settlement sweep only runs on Friday unless force=1 is supplied.',
                'scheduled_for' => $scheduledFor,
                'day_of_week' => $dayOfWeek,
                'cap_per_school' => nivasitySettlementCapPerSchool(),
                'dry_run' => $dryRun ? 1 : 0,
                'results' => [],
            ];
        }

        $where = ["siw.status = 'active'", 'siw.pending_payout_balance > 0'];
        if ($schoolId > 0) {
            $where[] = 'siw.school_id = ' . $schoolId;
        }
        $whereSql = implode(' AND ', $where);
        $limitSql = $limit > 0 ? ' LIMIT ' . $limit : '';
        $schoolsSql = "SELECT siw.school_id, siw.pending_payout_balance, s.name AS school_name
                       FROM school_internal_wallets siw
                       LEFT JOIN schools s ON s.id = siw.school_id
                       WHERE $whereSql
                       ORDER BY siw.pending_payout_balance DESC, siw.school_id ASC" . $limitSql;
        $schoolsRs = mysqli_query($conn, $schoolsSql);
        if (!$schoolsRs) {
            throw new Exception('Failed to load schools for settlement sweep: ' . mysqli_error($conn));
        }

        $summary = [
            'status' => 'success',
            'scheduled_for' => $scheduledFor,
            'cap_per_school' => nivasitySettlementCapPerSchool(),
            'dry_run' => $dryRun ? 1 : 0,
            'schools_scanned' => 0,
            'batches_completed' => 0,
            'batches_failed' => 0,
            'total_settled' => 0,
            'results' => [],
        ];

        while ($schoolRow = mysqli_fetch_assoc($schoolsRs)) {
            $summary['schools_scanned']++;
            $currentSchoolId = (int)($schoolRow['school_id'] ?? 0);
            $schoolName = (string)($schoolRow['school_name'] ?? ('School #' . $currentSchoolId));
            $stageResult = [];

            try {
                $stageResult = nivasityStageSchoolSettlementBatch($conn, $currentSchoolId, $scheduledFor, $dryRun);
                $stageResult['school_name'] = $stageResult['school_name'] ?? $schoolName;

                if (($stageResult['status'] ?? '') === 'staged') {
                    $transferResult = nivasityInitiateSchoolSettlementTransfer(
                        $stageResult['settlement_account'],
                        (int)$stageResult['total_amount'],
                        (string)$stageResult['batch_reference'],
                        false
                    );
                    $completion = nivasityCompleteSchoolSettlementBatch(
                        $conn,
                        (int)$stageResult['batch_id'],
                        (string)$transferResult['provider_reference'],
                        $transferResult['raw_response'] ?? []
                    );

                    $summary['batches_completed']++;
                    $summary['total_settled'] += (int)($completion['amount'] ?? 0);
                    $summary['results'][] = array_merge($stageResult, [
                        'status' => 'completed',
                        'provider_reference' => $transferResult['provider_reference'] ?? null,
                        'provider_status' => $transferResult['provider_status'] ?? null,
                    ]);
                    continue;
                }

                $summary['results'][] = $stageResult;
            } catch (Throwable $e) {
                if (!empty($stageResult['batch_id'])) {
                    try {
                        nivasityFailSchoolSettlementBatch($conn, (int)$stageResult['batch_id'], $e->getMessage());
                    } catch (Throwable $inner) {
                        nivasityWalletLog('Failed to mark settlement batch as failed', [
                            'batch_id' => (int)$stageResult['batch_id'],
                            'error' => $inner->getMessage(),
                        ]);
                    }
                }

                $summary['batches_failed']++;
                $summary['results'][] = [
                    'status' => 'failed',
                    'school_id' => $currentSchoolId,
                    'school_name' => $schoolName,
                    'batch_id' => $stageResult['batch_id'] ?? null,
                    'batch_reference' => $stageResult['batch_reference'] ?? null,
                    'message' => $e->getMessage(),
                ];
            }
        }

        return $summary;
    }
}
