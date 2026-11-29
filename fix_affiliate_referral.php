<?php
/**
 * Affiliate Referral Diagnostic & Fixer
 *
 * Investigates a specific "referral didn't work" report: the referred
 * person paid the enrollment fee but is still shown "Join Affiliate", and/or
 * the referrer never got a commission. Shows you exactly what's missing
 * before changing anything.
 *
 * Common causes this checks for:
 *   - The referred person signed up via Google/Facebook, which (before this
 *     fix shipped) never captured the referral code at all, so referred_by
 *     was never set.
 *   - The Paystack enrollment payment succeeded, but activation (is_affiliate
 *     flip + referral_code + commission) failed partway through.
 *   - The commission row simply wasn't created even though everything else
 *     looks right.
 *
 * INSTRUCTIONS:
 *   1. Upload this file to your public_html directory on the server.
 *   2. (Recommended) Change $secretToken below to your own value first.
 *   3. DRY RUN (shows findings, changes nothing):
 *        https://eunixma.com.ng/fix_affiliate_referral.php?token=YOUR_TOKEN&referred_email=person@example.com&referrer_email=referrer@example.com
 *      (referrer_email is optional if referred_by is already set correctly -
 *      only needed to backfill a lost referral attribution.)
 *   4. Review the findings carefully.
 *   5. APPLY THE FIX once you're sure, by adding &confirm=yes:
 *        https://eunixma.com.ng/fix_affiliate_referral.php?token=YOUR_TOKEN&referred_email=person@example.com&referrer_email=referrer@example.com&confirm=yes
 *   6. DELETE THIS FILE immediately after running it.
 */

// ── Security token ─────────────────────────────────────────────────────────
$secretToken = 'eunixma_affiliate_fix_2026';
if (!isset($_GET['token']) || $_GET['token'] !== $secretToken) {
    http_response_code(403);
    die('<h2>403 Forbidden</h2><p>Provide the correct token to run this script.</p>');
}

if (empty($_GET['referred_email'])) {
    die('<h2>Missing parameter</h2><p>Provide &referred_email=the-person-who-paid@example.com</p>');
}

// ── Laravel root on the production server ──────────────────────────────────
$laravelRoot = '/home/eunixmac/eunixmac_api';

echo "<h2>Affiliate Referral Diagnostic</h2>";
echo "<pre>";

// ── Read .env ──────────────────────────────────────────────────────────────
$envFile = $laravelRoot . '/.env';
if (!file_exists($envFile)) {
    die("❌ .env file not found at: {$envFile}\n");
}

$env = [];
foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    if (str_starts_with(trim($line), '#') || !str_contains($line, '=')) continue;
    [$key, $value] = explode('=', $line, 2);
    $env[trim($key)] = trim($value, " \t\n\r\0\x0B\"'");
}

$dbHost = $env['DB_HOST']     ?? '127.0.0.1';
$dbPort = $env['DB_PORT']     ?? '3306';
$dbName = $env['DB_DATABASE'] ?? '';
$dbUser = $env['DB_USERNAME'] ?? '';
$dbPass = $env['DB_PASSWORD'] ?? '';

echo "Database : {$dbName}\n";
echo "==========================================\n\n";

try {
    $pdo = new PDO(
        "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4",
        $dbUser,
        $dbPass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    echo "✅ Database connection successful\n\n";
} catch (PDOException $e) {
    die("❌ Connection failed: " . $e->getMessage() . "\n");
}

const ENROLLMENT_FEE = 3000;      // Must match AffiliateController::AFFILIATE_ENROLLMENT_FEE
const COMMISSION_RATE = 65;       // Must match AffiliateController::COMMISSION_RATE

$confirm = isset($_GET['confirm']) && $_GET['confirm'] === 'yes';
$referredEmail = trim($_GET['referred_email']);
$referrerEmail = isset($_GET['referrer_email']) ? trim($_GET['referrer_email']) : null;

function fetchUserByEmail(PDO $pdo, string $email): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM users WHERE email = ?');
    $stmt->execute([$email]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

$referred = fetchUserByEmail($pdo, $referredEmail);
if (!$referred) {
    die("❌ No user found with email: {$referredEmail}\n</pre>");
}

echo "--- Referred user ---\n";
echo "ID: {$referred['id']} | Name: {$referred['name']}\n";
echo "Signed up via: " . ($referred['provider'] ?: 'email/password') . "\n";
echo "is_affiliate: " . ($referred['is_affiliate'] ? 'true' : 'false') . "\n";
echo "referred_by: " . ($referred['referred_by'] ?? 'NULL') . "\n";
echo "affiliate_enrolled_at: " . ($referred['affiliate_enrolled_at'] ?? 'NULL') . "\n\n";

$paymentStmt = $pdo->prepare("SELECT * FROM payments WHERE user_id = ? AND payable_type = 'affiliate_enrollment' ORDER BY created_at DESC");
$paymentStmt->execute([$referred['id']]);
$payments = $paymentStmt->fetchAll(PDO::FETCH_ASSOC);

echo "--- Enrollment payments found: " . count($payments) . " ---\n";
foreach ($payments as $p) {
    echo "  #{$p['id']} ref={$p['reference']} amount={$p['amount']} status={$p['status']} at={$p['created_at']}\n";
}
echo "\n";

$referrer = null;
if ($referrerEmail) {
    $referrer = fetchUserByEmail($pdo, $referrerEmail);
    if (!$referrer) {
        echo "⚠️  No user found with referrer_email: {$referrerEmail}\n\n";
    } else {
        echo "--- Referrer ---\n";
        echo "ID: {$referrer['id']} | Name: {$referrer['name']}\n";
        echo "is_affiliate: " . ($referrer['is_affiliate'] ? 'true' : 'false') . "\n\n";
    }
}

$referredByIdForCommission = $referred['referred_by'] ?: ($referrer['id'] ?? null);
$existingCommission = null;
if ($referredByIdForCommission) {
    $commStmt = $pdo->prepare('SELECT * FROM affiliate_commissions WHERE affiliate_id = ? AND referred_user_id = ?');
    $commStmt->execute([$referredByIdForCommission, $referred['id']]);
    $existingCommission = $commStmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

echo "--- Diagnosis ---\n";
$hasSuccessfulPayment = false;
foreach ($payments as $p) {
    if ($p['status'] === 'success') { $hasSuccessfulPayment = true; break; }
}

if (!$hasSuccessfulPayment) {
    echo "❌ No successful enrollment payment on record. Check Paystack's dashboard for this\n";
    echo "   transaction before changing anything here - if Paystack shows it failed, there's\n";
    echo "   nothing to fix on our side.\n";
} else {
    if (!$referred['is_affiliate']) {
        echo "⚠️  Payment succeeded but is_affiliate is still false - activation never completed.\n";
    } else {
        echo "✅ is_affiliate is already true.\n";
    }

    if (!$referred['referred_by']) {
        echo "⚠️  referred_by is NULL" . ($referrer ? " - will backfill from referrer_email if you confirm.\n" : " and no referrer_email was given, so the referral link can't be re-established.\n");
    } else {
        echo "✅ referred_by is set to user #{$referred['referred_by']}.\n";
    }

    if ($referredByIdForCommission) {
        if ($existingCommission) {
            echo "✅ A commission row already exists (#{$existingCommission['id']}, status={$existingCommission['status']}).\n";
        } else {
            echo "⚠️  No commission row exists for this referral - will create one if you confirm.\n";
        }
    }
}

echo "\n==========================================\n";

if (!$confirm) {
    echo "This was a DRY RUN. Nothing was changed.\n";
    echo "Re-run with &confirm=yes to apply the fixes described above.\n";
    echo "</pre>";
    exit;
}

if (!$hasSuccessfulPayment) {
    echo "Refusing to change anything: no successful payment on record.\n";
    echo "</pre>";
    exit;
}

echo "Applying fixes...\n\n";

try {
    $pdo->beginTransaction();

    if (!$referred['is_affiliate']) {
        $referralCode = strtoupper(substr(bin2hex(random_bytes(8)), 0, 8));
        $pdo->prepare("UPDATE users SET is_affiliate = 1, referral_code = ?, affiliate_enrolled_at = NOW() WHERE id = ?")
            ->execute([$referralCode, $referred['id']]);
        echo "✅ Set is_affiliate = true, referral_code = {$referralCode}\n";
        $referred['is_affiliate'] = 1;
    }

    if (!$referred['referred_by'] && $referrer) {
        $pdo->prepare("UPDATE users SET referred_by = ? WHERE id = ?")
            ->execute([$referrer['id'], $referred['id']]);
        echo "✅ Set referred_by = {$referrer['id']}\n";
        $referred['referred_by'] = $referrer['id'];
    }

    $finalAffiliateId = $referred['referred_by'] ?: ($referrer['id'] ?? null);
    if ($finalAffiliateId && !$existingCommission) {
        $commissionAmount = (ENROLLMENT_FEE * COMMISSION_RATE) / 100;
        $paymentId = $payments[0]['id'] ?? null;
        $pdo->prepare("INSERT INTO affiliate_commissions
                (affiliate_id, referred_user_id, payment_id, purchase_amount, commission_rate, commission_amount, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, 'approved', NOW(), NOW())")
            ->execute([$finalAffiliateId, $referred['id'], $paymentId, ENROLLMENT_FEE, COMMISSION_RATE, $commissionAmount]);
        echo "✅ Created commission: ₦{$commissionAmount} for affiliate #{$finalAffiliateId}\n";
    }

    $pdo->commit();
    echo "\n✅ Done.\n";
} catch (Exception $e) {
    $pdo->rollBack();
    echo "❌ Failed, rolled back: " . $e->getMessage() . "\n";
}

echo "\n==========================================\n";
echo "⚠️  DELETE THIS FILE from the server now!\n";
echo "</pre>";
