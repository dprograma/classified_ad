<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

use App\Models\Ad;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Barryvdh\DomPDF\Facade\Pdf;

class PaymentController extends Controller
{
    public function verifyPayment(Request $request)
    {
        // This method handles Paystack callbacks (both GET and POST)
        $reference = $request->input('reference') ?? $request->input('trxref');
        
        if (!$reference) {
            return redirect(env('FRONTEND_URL') . '/payment/callback?status=error&message=' . urlencode('Payment reference not found'));
        }

        $response = Http::withHeaders([
            'Authorization' => 'Bearer ' . env('PAYSTACK_SECRET_KEY'),
        ])->get('https://api.paystack.co/transaction/verify/' . $reference);

        if ($response->successful() && $response->json()['data']['status'] === 'success') {
            $data = $response->json()['data'];
            $metadata = $data['metadata'];

            // Check if payment record already exists (avoid duplicates)
            $existingPayment = Payment::where('reference', $reference)->first();
            if (!$existingPayment) {
                $amount = $data['amount'] / 100; // Convert back from kobo

                // Calculate commission for Books category
                $platformCommission = 0;
                $sellerAmount = $amount;
                $commissionRate = 0;

                if ($metadata['type'] === 'book') {
                    $commissionRate = 20; // 20% platform commission
                    $platformCommission = $amount * 0.20;
                    $sellerAmount = $amount * 0.80; // 80% goes to seller
                }

                $payment = Payment::create([
                    'user_id' => $metadata['user_id'],
                    'payable_id' => $metadata['ad_id'],
                    'payable_type' => $metadata['type'],
                    'amount' => $amount,
                    'platform_commission' => $platformCommission,
                    'seller_amount' => $sellerAmount,
                    'commission_rate' => $commissionRate,
                    'reference' => $reference,
                    'status' => 'success',
                ]);


            }

            // Redirect to frontend success page
            return redirect(env('FRONTEND_URL') . '/payment/callback?status=success&reference=' . $reference . '&ad_id=' . $metadata['ad_id'] . '&type=' . ($metadata['type'] ?? ''));
        } else {
            // Redirect to frontend error page
            return redirect(env('FRONTEND_URL') . '/payment/callback?status=error&reference=' . $reference . '&message=' . urlencode('Payment verification failed'));
        }
    }

    /**
     * Books category IDs used to identify which of this user's ads are
     * book listings (for seller-side earnings, not just buyer purchases).
     */
    private const BOOK_CATEGORY_IDS = [83, 84, 85, 86];

    /**
     * Unified payment/earnings history. Payment.user_id is always the
     * BUYER, so $user->payments() alone only ever shows money a user
     * spent - it's blind to book sales they received as a seller and to
     * affiliate commissions they earned, both of which are attributed to
     * a different user_id (the buyer) or live in a different table
     * entirely. This merges all four sources into one chronological,
     * paginated, filterable ledger.
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $perPage = (int) $request->get('per_page', 15);
        $page = (int) $request->get('page', 1);
        $type = $request->get('type');

        $entries = collect();

        // 1. Payments this user made as a buyer (book purchases, the
        // affiliate enrollment fee, etc.)
        foreach ($user->payments()->get() as $payment) {
            $entries->push([
                'id' => 'payment_' . $payment->id,
                'reference' => $payment->reference,
                'description' => match ($payment->payable_type) {
                    'book' => 'Book Purchase',
                    'affiliate_enrollment' => 'Affiliate Enrollment Fee',
                    default => $payment->type ?? 'Payment',
                },
                'payable_type' => $payment->payable_type === 'book' ? 'Book' : 'Payment',
                'type' => match ($payment->payable_type) {
                    'book' => 'book_purchase',
                    'affiliate_enrollment' => 'affiliate_enrollment',
                    default => 'purchase',
                },
                'direction' => 'out',
                'amount' => (float) $payment->amount,
                'status' => $payment->status,
                'created_at' => $payment->created_at,
                'receipt_id' => $payment->id,
            ]);
        }

        // 2. Book sales this user received as a seller.
        $bookAdIds = $user->ads()->whereIn('category_id', self::BOOK_CATEGORY_IDS)->pluck('id');
        if ($bookAdIds->isNotEmpty()) {
            $sales = Payment::whereIn('payable_id', $bookAdIds)
                ->where('payable_type', 'book')
                ->with('user:id,name')
                ->get();

            foreach ($sales as $sale) {
                $entries->push([
                    'id' => 'book_sale_' . $sale->id,
                    'reference' => $sale->reference,
                    'description' => 'Book sale' . ($sale->user ? ' to ' . $sale->user->name : ''),
                    'payable_type' => 'Book Sale',
                    'type' => 'book_sale',
                    'direction' => 'in',
                    'amount' => (float) ($sale->seller_amount ?: $sale->amount),
                    'status' => $sale->status,
                    'created_at' => $sale->created_at,
                    'receipt_id' => null,
                ]);
            }
        }

        // 3. Affiliate commissions earned.
        foreach ($user->affiliateCommissions()->with('referredUser:id,name')->get() as $commission) {
            $entries->push([
                'id' => 'commission_' . $commission->id,
                'reference' => 'COMM-' . $commission->id,
                'description' => 'Affiliate commission' . ($commission->referredUser ? ' from ' . $commission->referredUser->name : ''),
                'payable_type' => 'Affiliate Commission',
                'type' => 'affiliate_payout',
                'direction' => 'in',
                'amount' => (float) $commission->commission_amount,
                'status' => $commission->status,
                'created_at' => $commission->created_at,
                'receipt_id' => null,
            ]);
        }

        // 4. Withdrawals out of the combined wallet.
        foreach ($user->withdrawals()->get() as $withdrawal) {
            $entries->push([
                'id' => 'withdrawal_' . $withdrawal->id,
                'reference' => $withdrawal->reference,
                'description' => 'Withdrawal to bank account',
                'payable_type' => 'Withdrawal',
                'type' => 'withdrawal',
                'direction' => 'out',
                'amount' => (float) $withdrawal->amount,
                'status' => $withdrawal->status,
                'created_at' => $withdrawal->created_at,
                'receipt_id' => null,
            ]);
        }

        if ($type && $type !== 'all') {
            $entries = $entries->filter(fn ($entry) => match ($type) {
                'materials' => $entry['payable_type'] === 'Book',
                'sales' => $entry['payable_type'] === 'Book Sale',
                'affiliate' => $entry['payable_type'] === 'Affiliate Commission',
                'withdrawals' => $entry['payable_type'] === 'Withdrawal',
                default => true,
            });
        }

        $sorted = $entries->sortByDesc('created_at')->values();
        $total = $sorted->count();
        $paged = $sorted->slice(($page - 1) * $perPage, $perPage)->values();

        return response()->json([
            'data' => $paged,
            'current_page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'last_page' => max(1, (int) ceil($total / $perPage)),
        ]);
    }

    public function stats(Request $request)
    {
        $user = $request->user();

        $bookAdIds = $user->ads()->whereIn('category_id', self::BOOK_CATEGORY_IDS)->pluck('id');

        // Money the user spent as a buyer.
        $totalSpent = $user->payments()->where('status', 'success')->sum('amount');

        // Money the user earned, combined across every revenue stream -
        // matches what WithdrawalController::stats() reports.
        $totalEarned = $user->combined_earnings;

        $materialPayments = $user->payments()->where('payable_type', 'book')->count();
        $salePayments = $bookAdIds->isNotEmpty()
            ? Payment::whereIn('payable_id', $bookAdIds)->where('payable_type', 'book')->count()
            : 0;
        $affiliatePayments = $user->affiliateCommissions()->count();
        $withdrawalPayments = $user->withdrawals()->count();

        $totalTransactions = $user->payments()->count() + $salePayments + $affiliatePayments + $withdrawalPayments;

        return response()->json([
            'total_spent' => (float) $totalSpent,
            'total_earned' => (float) $totalEarned,
            'total_transactions' => $totalTransactions,
            'material_payments' => $materialPayments,
            'sale_payments' => $salePayments,
            'affiliate_payments' => $affiliatePayments,
            'withdrawal_payments' => $withdrawalPayments,
        ]);
    }

    public function downloadReceipt(Request $request, Payment $payment)
    {
        $user = $request->user();

        // Check if user owns this payment
        if ($payment->user_id !== $user->id) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        // Only allow receipt download for successful payments
        if ($payment->status !== 'success') {
            return response()->json(['message' => 'Receipt only available for successful payments'], 400);
        }

        try {
            // Generate PDF receipt
            $receiptData = [
                'payment' => $payment,
                'user' => $user,
                'company' => [
                    'name' => 'EunixMac Classified Ads',
                    'address' => 'Lagos, Nigeria',
                    'email' => 'support@eunixmac.com',
                    'phone' => '+234 XXX XXX XXXX'
                ]
            ];

            $pdf = Pdf::loadView('receipts.payment', $receiptData);

            return $pdf->download("receipt-{$payment->reference}.pdf");
        } catch (\Exception $e) {
            \Log::error('Receipt generation error: ' . $e->getMessage());
            return response()->json(['message' => 'Unable to generate receipt. Please try again later.'], 500);
        }
    }

}
