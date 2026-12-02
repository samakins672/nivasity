<?php
/**
 * One checkout, one payout account.
 *
 * A material can settle to a secondary payout account instead of its school's main
 * account (manuals.settlement_account_id). A payment is recorded as a single ledger
 * row, so every material in one checkout has to settle to the same place. These
 * helpers refuse a cart that mixes destinations, with a message the student can act on
 * (pay for the other items separately).
 */

if (!function_exists('nivasityMaterialsHaveSettlementAccount')) {
    function nivasityMaterialsHaveSettlementAccount($conn) {
        static $ready = null;
        if ($ready === null) {
            $rs = mysqli_query($conn, "SHOW COLUMNS FROM manuals LIKE 'settlement_account_id'");
            $ready = $rs && mysqli_num_rows($rs) > 0;
        }
        return $ready;
    }
}

if (!function_exists('nivasitySettlementDestinations')) {
    /**
     * Distinct payout destinations of some materials: 0 = the school's main account,
     * otherwise a settlement_accounts id.
     *
     * @param int[] $manualIds
     * @return int[]
     */
    function nivasitySettlementDestinations($conn, array $manualIds) {
        $ids = array_values(array_unique(array_filter(array_map('intval', $manualIds), function ($id) {
            return $id > 0;
        })));
        if (!$ids || !nivasityMaterialsHaveSettlementAccount($conn)) {
            return [];
        }
        $rs = mysqli_query(
            $conn,
            'SELECT DISTINCT COALESCE(settlement_account_id, 0) AS account_id FROM manuals WHERE id IN (' . implode(',', $ids) . ')'
        );
        $out = [];
        while ($rs && ($row = mysqli_fetch_assoc($rs))) {
            $out[] = (int)$row['account_id'];
        }
        return $out;
    }
}

if (!function_exists('nivasitySettlementConflictMessage')) {
    /** A student-facing message when the materials settle to more than one account, else null. */
    function nivasitySettlementConflictMessage($conn, array $manualIds) {
        if (count(nivasitySettlementDestinations($conn, $manualIds)) <= 1) {
            return null;
        }
        return 'These items are paid to different accounts, so they have to be paid for separately. '
            . 'Check out the items already in your cart first, then add this one.';
    }
}
