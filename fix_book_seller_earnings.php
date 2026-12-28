<?php
/**
 * Book Seller Earnings Backfill
 *
 * Payment::$fillable never included seller_amount/platform_commission/
 * commission_rate after the migration that added those columns, so
 * Eloquent silently dropped them on every INSERT - every book sale's
 * Payment row recorded seller_amount = 0 (and platform_commission = 0,
 * commission_rate = 0), even though the buyer paid the full amount and
 * the intended split was 80% to the seller / 20% platform commission.
 * That's why sellers' combined wallet/payment history showed 0 earnings
 * despite real sales. The code is fixed; this backfills the existing
 * rows that were written before the fix.
 *
 * This ONLY touches Payment rows with payable_type = 'book' and
 * status = 'success' whose seller_amount is currently 0 - it can't
 * mistake a correctly-zero row (e.g. payable_type = 'affiliate_enrollment',
 * where the whole amount is platform revenue by design) for a broken one,
 * and it's safe to re-run: once a row is fixed its seller_amount is no
 * longer 0, so it won't be touched again.
 *
 * INSTRUCTIONS:
 *   1. Upload this file to your public_html directory on the server.
 *   2. (Recommended) Change $secretToken below to your own value first.
 *   3. DRY RUN (shows findings, changes nothing):
 *        https://eunixma.com.ng/fix_book_seller_earnings.php?token=YOUR_TOKEN
 *   4. Review the list of affected payments carefully.
 *   5. APPLY THE FIX once you're sure, by adding &confirm=yes:
 *        https://eunixma.com.ng/fix_book_seller_earnings.php?token=YOUR_TOKEN&confirm=yes
 *   6. DELETE THIS FILE immediately after running it.
 */

// ── Security token ─────────────────────────────────────────────────────────
$secretToken = 'eunixma_seller_earnings_fix_2026';
if (!isset($_GET['token']) || $_GET['token'] !== $secretToken) {
    http_response_code(403);
    die('<h2>403 Forbidden</h2><p>Provide the correct token to run this script.</p>');
}

// ── Laravel root on the production server ──────────────────────────────────
$laravelRoot = '/home/eunixmac/eunixmac_api';

echo "<h2>Book Seller Earnings Backfill</h2>";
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

// Must match the book branch of PaymentController::verifyPayment().
const PLATFORM_COMMISSION_RATE = 20; // 20% platform commission
const SELLER_SHARE = 0.80;           // 80% goes to the seller

$confirm = isset($_GET['confirm']) && $_GET['confirm'] === 'yes';

$stmt = $pdo->prepare("
    SELECT id, user_id, payable_id, reference, amount, seller_amount, platform_commission, commission_rate, status, created_at
    FROM payments
    WHERE payable_type = 'book'
      AND status = 'success'
      AND seller_amount = 0
      AND amount > 0
    ORDER BY created_at ASC
");
$stmt->execute();
$affected = $stmt->fetchAll(PDO::FETCH_ASSOC);

echo "--- Affected book-sale payments found: " . count($affected) . " ---\n\n";

if (count($affected) === 0) {
    echo "✅ Nothing to fix - every book-sale payment already has a non-zero seller_amount.\n";
    echo "</pre>";
    exit;
}

$totalSellerAmountToCredit = 0.0;
foreach ($affected as $p) {
    $amount = (float) $p['amount'];
    $correctSellerAmount = round($amount * SELLER_SHARE, 2);
    $correctPlatformCommission = round($amount - $correctSellerAmount, 2);
    $totalSellerAmountToCredit += $correctSellerAmount;

    echo "  #{$p['id']} ref={$p['reference']} buyer_user_id={$p['user_id']} ad_id={$p['payable_id']} " .
         "amount=₦{$amount} at={$p['created_at']}\n";
    echo "      current:  seller_amount=₦{$p['seller_amount']} platform_commission=₦{$p['platform_commission']} commission_rate={$p['commission_rate']}\n";
    echo "      correct:  seller_amount=₦{$correctSellerAmount} platform_commission=₦{$correctPlatformCommission} commission_rate=" . PLATFORM_COMMISSION_RATE . "\n\n";
}

echo "==========================================\n";
echo "Total seller_amount that would be credited back to sellers: ₦" . number_format($totalSellerAmountToCredit, 2) . "\n\n";

if (!$confirm) {
    echo "This was a DRY RUN. Nothing was changed.\n";
    echo "Re-run with &confirm=yes to apply the fixes shown above.\n";
    echo "</pre>";
    exit;
}

echo "Applying fixes...\n\n";

try {
    $pdo->beginTransaction();

    $update = $pdo->prepare("
        UPDATE payments
        SET seller_amount = ?, platform_commission = ?, commission_rate = ?
        WHERE id = ? AND seller_amount = 0
    ");

    $fixedCount = 0;
    foreach ($affected as $p) {
        $amount = (float) $p['amount'];
        $correctSellerAmount = round($amount * SELLER_SHARE, 2);
        $correctPlatformCommission = round($amount - $correctSellerAmount, 2);

        $update->execute([$correctSellerAmount, $correctPlatformCommission, PLATFORM_COMMISSION_RATE, $p['id']]);
        if ($update->rowCount() > 0) {
            $fixedCount++;
            echo "✅ #{$p['id']}: seller_amount=₦{$correctSellerAmount} platform_commission=₦{$correctPlatformCommission}\n";
        } else {
            echo "⚠️  #{$p['id']}: skipped (seller_amount was no longer 0 - already fixed by something else)\n";
        }
    }

    $pdo->commit();
    echo "\n✅ Done. Fixed {$fixedCount} of " . count($affected) . " payment rows.\n";
} catch (Exception $e) {
    $pdo->rollBack();
    echo "❌ Failed, rolled back: " . $e->getMessage() . "\n";
}

echo "\n==========================================\n";
echo "⚠️  DELETE THIS FILE from the server now!\n";
echo "</pre>";
