<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\User;
use App\Models\AffiliateCommission;
use App\Models\Withdrawal;
use App\Models\Payment;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;

class AffiliateController extends Controller
{
    const AFFILIATE_ENROLLMENT_FEE = 3000; // ₦3,000
    const COMMISSION_RATE = 65; // 65% of the enrollment fee, to the referrer
    const PARTNER_COMMISSION_SHARE = 40; // of the platform's remaining share, to the partner
    const MINIMUM_WITHDRAWAL = 3000; // ₦3,000

    /**
     * Initiate affiliate enrollment payment
     */
    public function initiateEnrollment(Request $request)
    {
        $user = $request->user();

        if ($user->is_affiliate) {
            return response()->json([
                'message' => 'You are already an affiliate',
                'referral_link' => env('FRONTEND_URL') . '/register?ref=' . $user->referral_code,
            ], 400);
        }

        // Whether this enrollment has a valid referrer determines how much
        // of the fee is platform revenue (100% if not, 35% if so - the
        // referrer takes 65%). Locked in right now, at the moment the
        // charge is created, and carried through in metadata rather than
        // re-derived at verification time: the referrer's is_affiliate
        // status could otherwise change in the interim and desync the
        // commission we credit from the money Paystack actually routed
        // via transaction_charge below.
        $referrer = $user->referred_by ? User::find($user->referred_by) : null;
        $hasValidReferrer = $referrer && $referrer->is_affiliate && $referrer->id !== $user->id;

        $platformShare = $hasValidReferrer
            ? self::AFFILIATE_ENROLLMENT_FEE * (100 - self::COMMISSION_RATE) / 100
            : self::AFFILIATE_ENROLLMENT_FEE;

        // Everything not going to the partner's subaccount stays in the
        // main wallet - the referrer's 65% (paid out later via the normal
        // withdrawal flow) and the owner's 60% of the platform share both
        // settle there, since the owner already controls that account.
        $partnerAmount = $platformShare * self::PARTNER_COMMISSION_SHARE / 100;
        $mainAccountAmount = self::AFFILIATE_ENROLLMENT_FEE - $partnerAmount;

        $response = Http::withHeaders([
            'Authorization' => 'Bearer ' . env('PAYSTACK_SECRET_KEY'),
            'Content-Type' => 'application/json',
        ])->post('https://api.paystack.co/transaction/initialize', [
            'email' => $user->email,
            'amount' => self::AFFILIATE_ENROLLMENT_FEE * 100, // Convert to kobo
            'callback_url' => env('APP_URL') . '/api/affiliate/verify-enrollment',
            'subaccount' => config('services.paystack.partner_subaccount_code'),
            'transaction_charge' => (int) round($mainAccountAmount * 100), // kobo reserved for the main account
            'bearer' => 'account',
            'metadata' => [
                'user_id' => $user->id,
                'type' => 'affiliate_enrollment',
                'has_valid_referrer' => $hasValidReferrer,
            ],
        ]);

        if ($response->successful()) {
            return response()->json($response->json());
        }

        return response()->json([
            'message' => 'Payment initiation failed',
            'error' => $response->json()
        ], 500);
    }

    /**
     * Verify affiliate enrollment payment
     */
    public function verifyEnrollment(Request $request)
    {
        $reference = $request->input('reference') ?? $request->input('trxref');

        if (!$reference) {
            return redirect(env('FRONTEND_URL') . '/dashboard?tab=affiliate&status=error&message=' . urlencode('Payment reference not found'));
        }

        $response = Http::withHeaders([
            'Authorization' => 'Bearer ' . env('PAYSTACK_SECRET_KEY'),
        ])->get('https://api.paystack.co/transaction/verify/' . $reference);

        if ($response->successful() && $response->json()['data']['status'] === 'success') {
            $data = $response->json()['data'];
            $metadata = $data['metadata'];

            if ($metadata['type'] !== 'affiliate_enrollment') {
                return redirect(env('FRONTEND_URL') . '/dashboard?tab=affiliate&status=error&message=' . urlencode('Invalid payment type'));
            }

            $user = User::find($metadata['user_id']);

            if (!$user) {
                return redirect(env('FRONTEND_URL') . '/dashboard?tab=affiliate&status=error&message=' . urlencode('User not found'));
            }

            // Check if payment already processed
            $existingPayment = Payment::where('reference', $reference)->first();
            if (!$existingPayment) {
                // Payment creation and affiliate activation must succeed or
                // fail together - otherwise a Payment row could exist while
                // is_affiliate stays false, and the `$existingPayment` check
                // above would then permanently block ever retrying this
                // reference.
                try {
                    $payment = DB::transaction(function () use ($user, $reference, $data) {
                        $payment = Payment::create([
                            'user_id' => $user->id,
                            'payable_id' => $user->id,
                            'payable_type' => 'affiliate_enrollment',
                            'amount' => $data['amount'] / 100,
                            'reference' => $reference,
                            'status' => 'success',
                        ]);

                        $user->is_affiliate = true;
                        $user->referral_code = strtoupper(Str::random(8));
                        $user->affiliate_enrolled_at = now();
                        $user->save();

                        return $payment;
                    });
                } catch (\Exception $e) {
                    Log::error('Affiliate enrollment activation failed: ' . $e->getMessage(), [
                        'reference' => $reference,
                        'user_id' => $user->id,
                    ]);

                    return redirect(env('FRONTEND_URL') . '/dashboard?tab=affiliate&status=error&message=' . urlencode(
                        'Payment received but activation failed. Please contact support with reference ' . $reference
                    ));
                }

                // Process affiliate commission for the referrer. Honor the
                // has_valid_referrer decision locked in at initiateEnrollment
                // time (it's what Paystack's transaction_charge split was
                // actually computed against) rather than re-checking
                // $affiliate->is_affiliate fresh here - if that status
                // changed in between, re-deriving it would credit a
                // commission that doesn't match the money Paystack really
                // routed to the main account vs the partner subaccount.
                try {
                    if ($user->referred_by && ($metadata['has_valid_referrer'] ?? false)) {
                        $affiliate = User::find($user->referred_by);

                        if ($affiliate) {
                            $commissionAmount = (self::AFFILIATE_ENROLLMENT_FEE * self::COMMISSION_RATE) / 100;

                            AffiliateCommission::create([
                                'affiliate_id' => $affiliate->id,
                                'referred_user_id' => $user->id,
                                'payment_id' => $payment->id,
                                'purchase_amount' => self::AFFILIATE_ENROLLMENT_FEE,
                                'commission_rate' => self::COMMISSION_RATE,
                                'commission_amount' => $commissionAmount,
                                'status' => 'approved',
                            ]);

                            Log::info("Affiliate enrollment commission: Affiliate #{$affiliate->id} earns ₦{$commissionAmount} from referral #{$user->id} enrollment");
                        }
                    }
                } catch (\Exception $e) {
                    Log::error('Affiliate enrollment commission error: ' . $e->getMessage());
                    // Don't block enrollment if commission processing fails
                }
            }

            return redirect(env('FRONTEND_URL') . '/dashboard?tab=affiliate&status=success&message=' . urlencode('Welcome to the affiliate program!'));
        }

        return redirect(env('FRONTEND_URL') . '/dashboard?tab=affiliate&status=error&message=' . urlencode('Payment verification failed'));
    }

    /**
     * Get affiliate dashboard data
     */
    public function dashboard(Request $request)
    {
        $user = $request->user();

        if (!$user->is_affiliate) {
            return response()->json([
                'message' => 'Not an affiliate',
                'enrollment_fee' => self::AFFILIATE_ENROLLMENT_FEE,
            ], 403);
        }

        $totalReferrals = User::where('referred_by', $user->id)->count();
        $successfulReferrals = User::where('referred_by', $user->id)->where('is_affiliate', true)->count();

        $affiliateCommissionEarnings = AffiliateCommission::where('affiliate_id', $user->id)
            ->whereIn('status', ['approved', 'paid'])
            ->sum('commission_amount');

        $pendingEarnings = AffiliateCommission::where('affiliate_id', $user->id)
            ->where('status', 'pending')
            ->sum('commission_amount');

        // One combined wallet: this affiliate's commissions plus any
        // book-sale earnings they have as a seller, matching whatever
        // WithdrawalController::stats() reports elsewhere in the app.
        $totalEarnings = $user->combined_earnings;
        $availableBalance = $user->getAvailableWithdrawalBalance();

        $totalWithdrawn = Withdrawal::where('user_id', $user->id)
            ->where('status', 'completed')
            ->sum('amount');

        $recentCommissions = AffiliateCommission::where('affiliate_id', $user->id)
            ->with(['referredUser:id,name,email', 'payment:id,created_at'])
            ->latest()
            ->take(10)
            ->get()
            ->map(function ($commission) {
                return [
                    'id' => $commission->id,
                    'referred_user' => $commission->referredUser->name ?? 'Unknown',
                    'referred_email' => $commission->referredUser->email ?? '',
                    'purchase_amount' => (float) $commission->purchase_amount,
                    'commission_amount' => (float) $commission->commission_amount,
                    'status' => $commission->status,
                    'date' => $commission->created_at,
                ];
            });

        $recentWithdrawals = Withdrawal::where('user_id', $user->id)
            ->with('bankAccount')
            ->latest()
            ->take(5)
            ->get();

        $primaryBankAccount = $user->bankAccounts()->where('is_primary', true)->first()
            ?? $user->bankAccounts()->first();

        return response()->json([
            'referral_code' => $user->referral_code,
            'referral_link' => env('FRONTEND_URL') . '/register?ref=' . $user->referral_code,
            'total_referrals' => $totalReferrals,
            'successful_referrals' => $successfulReferrals,
            'total_earnings' => (float) $totalEarnings,
            'affiliate_commission_earnings' => (float) $affiliateCommissionEarnings,
            'pending_earnings' => (float) $pendingEarnings,
            'available_balance' => (float) $availableBalance,
            'total_withdrawn' => (float) $totalWithdrawn,
            'commission_rate' => self::COMMISSION_RATE,
            'minimum_withdrawal' => self::MINIMUM_WITHDRAWAL,
            'recent_commissions' => $recentCommissions,
            'recent_withdrawals' => $recentWithdrawals,
            // Sourced from the same bank_accounts table every other
            // withdrawal flow uses, so this is the account withdrawals
            // actually disburse to - not the separate legacy fields.
            'bank_account' => $primaryBankAccount ? [
                'id' => $primaryBankAccount->id,
                'bank_name' => $primaryBankAccount->bank_name,
                'account_number' => $primaryBankAccount->account_number,
                'account_name' => $primaryBankAccount->account_name,
            ] : null,
        ]);
    }

    /**
     * Update bank account details
     */
    public function updateBankAccount(Request $request)
    {
        $request->validate([
            'bank_name' => 'required|string|max:255',
            'bank_code' => 'required|string|max:20',
            'bank_account_number' => 'required|string|max:20',
            'bank_account_name' => 'required|string|max:255',
        ]);

        $user = $request->user();

        // Verify bank account with Paystack
        $verifyResponse = Http::withHeaders([
            'Authorization' => 'Bearer ' . env('PAYSTACK_SECRET_KEY'),
        ])->get('https://api.paystack.co/bank/resolve', [
            'account_number' => $request->bank_account_number,
            'bank_code' => $request->bank_code,
        ]);

        if (!$verifyResponse->successful() || !$verifyResponse->json()['status']) {
            return response()->json([
                'message' => 'Could not verify bank account. Please check your details.',
                'error' => $verifyResponse->json()['message'] ?? 'Verification failed'
            ], 400);
        }

        $verifiedData = $verifyResponse->json()['data'];
        $accountName = $verifiedData['account_name'] ?? $request->bank_account_name;

        // Store in the same bank_accounts table every other withdrawal flow
        // uses, so this account is actually what the combined wallet pays
        // out to - not a separate, affiliate-only record.
        $bankAccount = $user->bankAccounts()
            ->where('account_number', $request->bank_account_number)
            ->where('bank_code', $request->bank_code)
            ->first();

        if ($bankAccount) {
            $bankAccount->update([
                'bank_name' => $request->bank_name,
                'account_name' => $accountName,
                'is_verified' => true,
                'verified_at' => now(),
            ]);
        } else {
            $bankAccount = $user->bankAccounts()->create([
                'bank_name' => $request->bank_name,
                'bank_code' => $request->bank_code,
                'account_number' => $request->bank_account_number,
                'account_name' => $accountName,
                'is_primary' => $user->bankAccounts()->count() === 0,
                'is_verified' => true,
                'verified_at' => now(),
            ]);
        }

        return response()->json([
            'message' => 'Bank account updated successfully',
            'bank_account' => [
                'id' => $bankAccount->id,
                'bank_name' => $bankAccount->bank_name,
                'account_number' => $bankAccount->account_number,
                'account_name' => $bankAccount->account_name,
            ],
        ]);
    }

    /**
     * Get list of banks from Paystack
     */
    public function getBanks()
    {
        $response = Http::withHeaders([
            'Authorization' => 'Bearer ' . env('PAYSTACK_SECRET_KEY'),
        ])->get('https://api.paystack.co/bank?country=nigeria');

        if ($response->successful()) {
            return response()->json($response->json()['data']);
        }

        return response()->json([
            'message' => 'Could not fetch banks list'
        ], 500);
    }

    /**
     * Request withdrawal. Affiliates share the same combined wallet
     * (book-sale earnings + affiliate commissions), the same bank_accounts
     * table, and the same admin-approval flow as every other withdrawal -
     * this just forwards into that single code path (WithdrawalController)
     * instead of duplicating its balance checks and disbursement logic.
     */
    public function requestWithdrawal(Request $request)
    {
        $user = $request->user();

        if (!$user->is_affiliate) {
            return response()->json(['message' => 'Not an affiliate'], 403);
        }

        if (!$request->filled('bank_account_id') && !$request->filled('account_number')) {
            $bankAccount = $user->bankAccounts()->where('is_primary', true)->where('is_verified', true)->first()
                ?? $user->bankAccounts()->where('is_verified', true)->first();

            if (!$bankAccount) {
                return response()->json([
                    'message' => 'Please set up your bank account first'
                ], 400);
            }

            $request->merge(['bank_account_id' => $bankAccount->id]);
        }

        return app(WithdrawalController::class)->store($request);
    }

    /**
     * Get withdrawal history
     */
    public function withdrawalHistory(Request $request)
    {
        $user = $request->user();

        $withdrawals = Withdrawal::where('user_id', $user->id)
            ->with('bankAccount')
            ->latest()
            ->paginate(15);

        return response()->json($withdrawals);
    }

    /**
     * Get list of referred users
     */
    public function referrals(Request $request)
    {
        $user = $request->user();

        if (!$user->is_affiliate) {
            return response()->json(['message' => 'Not an affiliate'], 403);
        }

        $referrals = User::where('referred_by', $user->id)
            ->select('id', 'name', 'email', 'created_at', 'is_affiliate')
            ->latest()
            ->get()
            ->map(function ($referral) use ($user) {
                $commission = AffiliateCommission::where('affiliate_id', $user->id)
                    ->where('referred_user_id', $referral->id)
                    ->first();

                return [
                    'id' => $referral->id,
                    'name' => $referral->name,
                    'email' => $referral->email,
                    'joined_at' => $referral->created_at,
                    'is_affiliate' => (bool) $referral->is_affiliate,
                    'enrollment_fee' => $referral->is_affiliate ? self::AFFILIATE_ENROLLMENT_FEE : 0,
                    'total_commission' => $commission ? (float) $commission->commission_amount : 0,
                ];
            });

        return response()->json($referrals);
    }

    /**
     * Get commission history
     */
    public function commissionHistory(Request $request)
    {
        $user = $request->user();

        $commissions = AffiliateCommission::where('affiliate_id', $user->id)
            ->with(['referredUser:id,name,email'])
            ->latest()
            ->paginate(15);

        return response()->json($commissions);
    }
}
