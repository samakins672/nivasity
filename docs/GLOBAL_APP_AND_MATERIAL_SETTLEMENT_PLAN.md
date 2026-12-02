# Global App, Per-Material Settlement and Scoped Grant Access

Status: built and committed on branches (not pushed, migration not run, nothing deployed). See section 7 for what to do.

## 1. Why

A school department wants to use Nivasity for departmental fees, but Nivasity has no direct agreement with that school. So:

1. Schools like this go on **`app.nivasity.com`**, one global web app like the mobile app, not `{school}.nivasity.com`.
2. A material (fee, manual) can **settle to its own payout account**, not only the school's main balance. The new school has no main balance, only a secondary account.
3. **Anyone** can be given the right to grant materials, scoped from school down to a single material, not just role 6 grant managers.

Decisions (from the owner):
- **No Paystack subaccount.** Payouts are bank transfers (Paystack transfer recipient) to the account number and bank, exactly how the nightly settlement already works. We do not create or store subaccounts. `settlement_accounts.subaccount_code` stays `''` for new rows.
- **Grant access is per person**, scoped to **school > faculty > department > material**, with "All" at every level below the school.
- Onboarding is unchanged: schools and material managers are set up in the command center (cc.nivasity.com).

## 2. Design

### 2.1 Payout accounts (`settlement_accounts`)
- `type = 'school'` is the school's **main** account (at most one active per school, as before).
- `type = 'material'` is a **secondary** account (new), with a `label` column (e.g. "Dept. fees"). It always carries a `school_id`.
- The account holder's name is resolved by Paystack from number + bank when the account is saved, so it cannot be mistyped.

### 2.2 Which account a payment settles to
- `manuals.settlement_account_id` (nullable). `NULL` = the school's main account, so FUNAAB is unchanged.
- `school_payable_ledger.settlement_account_id` and `settlement_batches.settlement_account_id` carry the same value. A ledger row is stamped when it is written, from the materials bought under that payment reference.
- **One checkout, one destination.** A payment is a single ledger row, so a cart can only hold materials that settle to the same account. `cart-add`, `saveCart` and `payment/init` refuse a mix with a clear message (pay separately). This avoids splitting a payment's charge and refund across accounts.
- Settlement is run per **bucket** (school main, or one secondary account): own outstanding balance, own active-batch lock, own batch and transfer, own nightly run entry.
- `school_internal_wallets` stays one row per school (its balance is the sum across buckets). Per-bucket amounts come from the ledger. The legacy `nivasityRunSettlementSweep` only pays the main bucket.

### 2.3 Grant access (`admin_grant_scopes`)
- One row = school (required) plus optional faculty, department, material. `NULL` = all at that level. An admin can have many rows.
- The permission to grant at all is unchanged (`grants.read` / `grants.write` from the role). The rows only say **which materials**. Any role can now hold it.
- An admin with no rows keeps the old behaviour (role 6: `admins.school` + `admins.faculty`), so nothing breaks before anyone edits scopes.
- Applies to the material list, lookup, grant (export and single), grant history, and CSV exports.

### 2.4 Global app (`app.nivasity.com`)
- Host `app` is global (`isGlobalApp()` in `white_label/src/lib/subdomain.tsx`). The school is not read from the URL: the student **picks it at sign-up**, and after sign-in the school on their account is active. The wrong-school dialog is off.
- Same build and same Worker as the school domains. `app.nivasity.com` is added to the production routes. API CORS already allows it.
- Onboarding a school needs no new hostname or deploy.

### 2.5 Per-school wallet fee bands
- `wallet_fee_thresholds.school_id` (nullable). `NULL` = the general bands. A school with at least one **active** band of its own uses **only** its own bands (they replace the general set); a school with none falls back to the general bands, so existing schools are unchanged.
- The lookup `nivasityGetWalletHandlingFeeBreakdown(..., $schoolId)` is passed the student's school from cart view, payment init, the web cart and wallet checkout.
- CC: Wallets > fee bands has a "Fee bands for" school selector. Overlap checks are per set. A band cannot be moved between sets.
- A custom set should cover every amount range the school needs: amounts outside its bands get no fee. A band of 0 gives that school a free wallet handling fee (Paystack's ~1% on DVA funding is a separate cost).

## 3. What was built

### nivasity (PHP, branch `global-app-settlement`)
- `sql/add_material_settlement_and_grant_scopes.sql` (the migration, idempotent) and `sql/niverpay_db.sql` updated.
- `model/internal_wallet_service.php`: ledger rows record the settlement account; legacy sweep limited to the main bucket.
- `model/settlement_destination.php` (new) and the guards in `API/materials/cart-add.php`, `model/saveCart.php`, `API/payment/init.php`.

### cc_dashboard (branch `global-app-settlement`)
- Migration copy, `niverpay_db.sql`.
- Grants: `model/grants_service.php` (scope rows + `grants_scope_sql`), `model/grant_scopes_service.php`, `GET/PUT /admin/admins/{id}/grant-scopes`, `GET /admin/reference/materials`, grant history and exports narrowed. UI: "Grant access" editor on the admin form.
- Settlement: `model/school_settlement_service.php` (buckets; stage, dispatch, snapshot, nightly run per account), `model/settlements_service.php`, `API/v1/admin/settlements.php` (`account_id`). UI: account switcher on the settlement page.
- Payout accounts: `model/settlement_accounts_service.php`, `POST/PATCH /admin/settlement-accounts`, `GET /admin/banks`. UI: Add/Edit payout account on Schools > Payout accounts. Needs `settlements.config`.
- Materials: "Settles to" picker on the material form, `GET /admin/reference/settlement-accounts`, `settlement_account` in the material list.

### white_label (branch `global-app-mode`)
- Global mode, school picker at sign-up, mismatch dialog off, `wrangler.jsonc` route, `docs/CLOUDFLARE_DEPLOYMENT.md` section 5b.

## 4. Rollout order

| Step | What | Status |
|---|---|---|
| 1 | Schema + scoped grant access (CC) | built, committed |
| 2 | Per-account settlement engine (CC + student side ledger tag) | built, committed |
| 3 | Payout account management + material "Settles to" (CC) | built, committed |
| 4 | Global app mode + `app.nivasity.com` route (white_label) | built, committed |
| 5 | Run migration, deploy, onboard the new school | **needs you** (section 7) |

## 5. Test checklist
- Fee bands: a school with no own bands pays the general fee; add one active band for a school and it uses only its own set; a ₦0 band gives no handling fee; the general bands are unchanged for everyone else.
- Migration runs twice without error. FUNAAB: a purchase still creates a ledger row with `settlement_account_id` NULL and settles to the main account as before.
- Material pointing at a secondary account: purchase stamps the ledger row with that account; staging for the main account does not pick it up; staging for the secondary account does, and the transfer goes to the secondary account's bank details.
- Cart with one main-account material and one secondary-account material is refused with the "pay separately" message.
- A school with only a secondary account: the settlement page opens on it; nightly run stages it.
- Grant access: an admin with a school-wide row sees all materials in the school; a dept row only that dept; a material row only that material. A role-6 admin with no rows behaves as before. An admin with no rows and not role 6 is told no access has been assigned.
- Global app: sign up picking a school, sign in, store shows that school's materials; a FUNAAB student can sign in on `app.nivasity.com` with no mismatch dialog.
- Not covered by automated tests: there is no test database in this environment, so only syntax checks, a type-check and build, and a check of the scope SQL were run.

## 6. Known limits
- A cart cannot mix settlement destinations (by design, section 2.2).
- Existing wallet-based bulk payment code paths are unchanged; bulk payments are discontinued.
- The school wallet's `pending_payout_balance` is a school total; the settlement page shows per-account amounts from the ledger.
- Deactivating a secondary account is refused while open materials still point at it.

## 7. What you need to do
1. Merge the three branches (nivasity `global-app-settlement` into `funaab`; cc_dashboard `global-app-settlement`; white_label `global-app-mode`) when you are happy, and push.
2. Run `sql/add_material_settlement_and_grant_scopes.sql` on the database (the shared one). Safe to run before the code deploys.
3. Deploy: PHP to both servers, rebuild cc frontend (cc.nivasity.com), then `npm run deploy:cloudflare:production` for white_label. `app.nivasity.com` has no DNS record yet, so Wrangler will create it. Delete any existing `app` DNS record first if there is one.
4. In CC: add the new school, add its payout account (Schools > Payout accounts, kind Secondary), add materials with "Settles to" set, and add grant access for whoever grants.
