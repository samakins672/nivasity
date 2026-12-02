<?php
// API: View Cart
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../../model/functions.php';
require_once __DIR__ . '/../../model/PaymentGatewayFactory.php';
require_once __DIR__ . '/../../model/internal_wallet_service.php';
require_once __DIR__ . '/../../model/material_copy_status.php';

// Only accept GET requests
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendApiError('Method not allowed', 405);
}

// Authenticate user
$user = authenticateApiRequest($conn);
requireStudentRole($user);

$user_id = $user['id'];
$school_id = $user['school'];

// Get cart from session
startApiCartSession($user_id);
$cart_key = "nivas_cart$user_id";

if (!isset($_SESSION[$cart_key]) || empty($_SESSION[$cart_key])) {
    sendApiSuccess('Cart retrieved successfully', [
        'items' => [],
        'subtotal' => 0,
        'charge' => 0,
        'total_amount' => 0,
        'total_items' => 0
    ]);
}

$cart_ids = array_values(array_unique(array_map('intval', $_SESSION[$cart_key])));
$cart_ids = array_values(array_filter($cart_ids, function ($id) {
    return $id > 0;
}));

if (empty($cart_ids)) {
    $_SESSION[$cart_key] = [];
    sendApiSuccess('Cart retrieved successfully', [
        'items' => [],
        'subtotal' => 0,
        'charge' => 0,
        'total_amount' => 0,
        'total_items' => 0
    ]);
}

$ids_string = implode(',', $cart_ids);

// Auto-prune items already paid for (delivered to manuals_bought). A cart row can be marked
// 'confirmed' by payment verification without the material ever reaching manuals_bought (a
// failed/partial delivery, or a stale row from an abandoned checkout attempt); pruning on that
// status alone silently and permanently hid such an item from the student's cart and session,
// with add_to_cart reporting "added" every time while view_cart showed it as never there. Only
// manuals_bought - the actual record of what the student received - is the source of truth here.
$resolved_ids = [];

// Copies the student marked as lost don't count: they're allowed to buy the material again.
$non_lost_condition = material_copy_non_lost_condition($conn, 'mb');
$purchased_query = mysqli_query($conn, "SELECT DISTINCT mb.manual_id FROM manuals_bought AS mb WHERE mb.buyer = $user_id AND mb.manual_id IN ($ids_string) AND {$non_lost_condition}");
if ($purchased_query) {
    while ($purchased_row = mysqli_fetch_assoc($purchased_query)) {
        $resolved_ids[] = (int)$purchased_row['manual_id'];
    }
}

if (!empty($resolved_ids)) {
    $resolved_ids = array_values(array_unique(array_map('intval', $resolved_ids)));
    $cart_ids = array_values(array_diff($cart_ids, $resolved_ids));
    $_SESSION[$cart_key] = $cart_ids;

    if (empty($cart_ids)) {
        sendApiSuccess('Cart retrieved successfully', [
            'items' => [],
            'subtotal' => 0,
            'charge' => 0,
            'total_amount' => 0,
            'total_items' => 0
        ]);
    }

    $ids_string = implode(',', $cart_ids);
}

// Fetch cart items
$query = "SELECT m.*, u.first_name, u.last_name, d.name as dept_name, hf.name as host_faculty_name
          FROM manuals m
          LEFT JOIN users u ON m.user_id = u.id
          LEFT JOIN depts d ON m.dept = d.id
          LEFT JOIN faculties hf ON m.host_faculty = hf.id
          WHERE m.id IN ($ids_string) AND m.school_id = $school_id";

$result = mysqli_query($conn, $query);
$cart_items = [];
$subtotal = 0;
$found_ids = [];

while ($row = mysqli_fetch_assoc($result)) {
    $found_ids[] = (int)$row['id'];

    $item = [
        'id' => $row['id'],
        'title' => $row['title'],
        'course_code' => $row['course_code'],
        'price' => (float)$row['price'],
        'status' => $row['status'],
        'dept' => (int)$row['dept'],
        'dept_name' => ((int)$row['dept'] === 0) ? 'All Departments' : $row['dept_name'],
        'host_faculty' => $row['host_faculty'],
        'host_faculty_name' => $row['host_faculty_name'],
        'level' => $row['level'] ? (string)$row['level'] : null,
        'seller_name' => $row['first_name'] . ' ' . $row['last_name']
    ];
    
    $cart_items[] = $item;
    
    // Only add to subtotal if status is 'open'
    if ($row['status'] === 'open') {
        $subtotal += (float)$row['price'];
    }
}

// Remove stale IDs (deleted/invalid/wrong-school) from session cart.
if (!empty($cart_ids)) {
    $stale_ids = array_values(array_diff($cart_ids, $found_ids));
    if (!empty($stale_ids)) {
        $_SESSION[$cart_key] = array_values(array_diff($cart_ids, $stale_ids));
    }
}

// Calculate charges using active gateway
$charges_result = calculateGatewayCharges($subtotal);
$charge = $charges_result['charge'] ?? 0;
$total_amount = $charges_result['total_amount'] ?? ($subtotal + $charge);
$wallet = nivasityGetUserWallet($conn, (int)$user_id);
$wallet_balance = (int)($wallet['balance'] ?? 0);
$wallet_fee = nivasityGetWalletHandlingFeeBreakdown($conn, $subtotal, $charge, (int)$school_id);
$wallet_charge = (int)($wallet_fee['charge'] ?? 0);
$wallet_total_amount = (int)($wallet_fee['total_amount'] ?? $subtotal);

sendApiSuccess('Cart retrieved successfully', [
    'items' => $cart_items,
    'subtotal' => $subtotal,
    'charge' => $charge,
    'total_amount' => $total_amount,
    'total_items' => count($cart_items),
    'wallet' => [
        'has_wallet' => $wallet !== null,
        'balance' => $wallet_balance,
        'wallet_charge' => $wallet_charge,
        'wallet_total_amount' => $wallet_total_amount,
        'can_pay_with_wallet' => $wallet !== null && $wallet_balance >= $wallet_total_amount,
    ]
]);
?>
