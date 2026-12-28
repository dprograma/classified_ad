<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\User;
use App\Models\Category;
use App\Models\Ad;
use App\Models\Payment;
use App\Models\AffiliateCommission;
use App\Models\BankAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

/**
 * Covers the changes made in this round of work before production
 * deploy: the combined book+affiliate wallet, withdrawal admin
 * approval, affiliate enrollment's Paystack split/referrer guardrails,
 * the unified payment history ledger, and the Payment model
 * mass-assignment regression that silently zeroed seller earnings.
 */
class RecentChangesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Category::factory()->create(['id' => 83, 'name' => 'Books']);
    }

    private function createBookSale(User $seller, User $buyer, float $amount = 1000): Payment
    {
        $ad = Ad::create([
            'user_id' => $seller->id,
            'category_id' => 83,
            'title' => 'Physics Guide',
            'description' => 'A complete physics revision guide for sale',
            'price' => $amount,
            'location' => 'Lagos',
            'status' => 'active',
        ]);

        return Payment::create([
            'user_id' => $buyer->id,
            'payable_id' => $ad->id,
            'payable_type' => 'book',
            'type' => 'book_purchase',
            'amount' => $amount,
            'platform_commission' => $amount * 0.20,
            'seller_amount' => $amount * 0.80,
            'commission_rate' => 20,
            'reference' => 'ref_' . uniqid(),
            'status' => 'success',
        ]);
    }

    private function createCommission(User $affiliate, User $referredUser, float $commissionAmount, string $status = 'approved'): AffiliateCommission
    {
        $payment = Payment::create([
            'user_id' => $referredUser->id,
            'payable_id' => $referredUser->id,
            'payable_type' => 'affiliate_enrollment',
            'amount' => 3000,
            'reference' => 'enroll_' . uniqid(),
            'status' => 'success',
        ]);

        return AffiliateCommission::create([
            'affiliate_id' => $affiliate->id,
            'referred_user_id' => $referredUser->id,
            'payment_id' => $payment->id,
            'purchase_amount' => 3000,
            'commission_rate' => 65,
            'commission_amount' => $commissionAmount,
            'status' => $status,
        ]);
    }

    /** Regression test for the Payment::$fillable mass-assignment bug. */
    public function test_payment_seller_amount_and_commission_persist()
    {
        $seller = User::factory()->create(['is_agent' => true]);
        $buyer = User::factory()->create();

        $payment = $this->createBookSale($seller, $buyer, 1000);
        $payment->refresh();

        $this->assertEquals(800.00, (float) $payment->seller_amount);
        $this->assertEquals(200.00, (float) $payment->platform_commission);
        $this->assertEquals(20.00, (float) $payment->commission_rate);
    }

    public function test_book_earnings_reflect_actual_sales()
    {
        $seller = User::factory()->create(['is_agent' => true]);
        $buyer = User::factory()->create();

        $this->createBookSale($seller, $buyer, 1000);
        $this->createBookSale($seller, $buyer, 2000);

        $seller->refresh();

        $this->assertEquals(2400.00, (float) $seller->book_earnings); // 80% of 3000
    }

    public function test_combined_earnings_merge_book_and_affiliate_income()
    {
        $referrer = User::factory()->create(['is_affiliate' => true]);
        $buyer = User::factory()->create();

        $this->createBookSale($referrer, $buyer, 1000); // seller earnings: 800

        $this->createCommission($referrer, $buyer, 1950);

        $referrer->refresh();

        $this->assertEquals(800.00, (float) $referrer->book_earnings);
        $this->assertEquals(1950.00, (float) $referrer->affiliate_earnings);
        $this->assertEquals(2750.00, (float) $referrer->combined_earnings);
    }

    public function test_withdrawal_stats_reports_combined_wallet()
    {
        $user = User::factory()->create(['is_affiliate' => true]);
        $buyer = User::factory()->create();

        $this->createBookSale($user, $buyer, 1000); // 800 book earnings

        $this->createCommission($user, $buyer, 500);

        $response = $this->actingAs($user, 'sanctum')->getJson('/api/withdrawals/stats');

        $response->assertStatus(200)->assertJson([
            'book_earnings' => 800,
            'affiliate_earnings' => 500,
            'total_earnings' => 1300,
            'available_balance' => 1300,
        ]);
    }

    public function test_user_can_request_withdrawal_against_combined_balance()
    {
        $user = User::factory()->create();
        $buyer = User::factory()->create();
        $this->createBookSale($user, $buyer, 5000); // 4000 available

        $bankAccount = $user->bankAccounts()->create([
            'bank_name' => 'GTBank',
            'bank_code' => '058',
            'account_number' => '0123456789',
            'account_name' => $user->name,
            'is_primary' => true,
            'is_verified' => true,
            'verified_at' => now(),
        ]);

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/withdrawals', [
            'amount' => 3000,
            'bank_account_id' => $bankAccount->id,
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('withdrawals', [
            'user_id' => $user->id,
            'amount' => 3000,
            'status' => 'pending',
        ]);
    }

    public function test_withdrawal_request_rejected_when_amount_exceeds_combined_balance()
    {
        $user = User::factory()->create();
        $buyer = User::factory()->create();
        $this->createBookSale($user, $buyer, 1000); // 800 available, below the 3000 minimum anyway

        $bankAccount = $user->bankAccounts()->create([
            'bank_name' => 'GTBank',
            'bank_code' => '058',
            'account_number' => '0123456789',
            'account_name' => $user->name,
            'is_primary' => true,
            'is_verified' => true,
            'verified_at' => now(),
        ]);

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/withdrawals', [
            'amount' => 4000,
            'bank_account_id' => $bankAccount->id,
        ]);

        $response->assertStatus(400)->assertJsonFragment(['error' => 'Insufficient balance. Available: ₦800.00']);
    }

    public function test_affiliate_withdrawal_request_delegates_and_reuses_shared_bank_account()
    {
        $user = User::factory()->create(['is_affiliate' => true]);
        $buyer = User::factory()->create();
        $this->createCommission($user, $buyer, 5000);

        $user->bankAccounts()->create([
            'bank_name' => 'GTBank',
            'bank_code' => '058',
            'account_number' => '0123456789',
            'account_name' => $user->name,
            'is_primary' => true,
            'is_verified' => true,
            'verified_at' => now(),
        ]);

        // No bank_account_id/account_number supplied - requestWithdrawal
        // should fall back to the shared bank_accounts table.
        $response = $this->actingAs($user, 'sanctum')->postJson('/api/affiliate/withdraw', [
            'amount' => 3000,
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('withdrawals', [
            'user_id' => $user->id,
            'amount' => 3000,
        ]);
        $this->assertEquals(1, $user->bankAccounts()->count()); // no duplicate created
    }

    public function test_non_affiliate_cannot_request_affiliate_withdrawal()
    {
        $user = User::factory()->create(['is_affiliate' => false]);

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/affiliate/withdraw', [
            'amount' => 3000,
        ]);

        $response->assertStatus(403);
    }

    public function test_admin_can_approve_withdrawal_and_it_gets_disbursed()
    {
        Http::fake([
            'api.paystack.co/transferrecipient' => Http::response([
                'status' => true,
                'data' => ['recipient_code' => 'RCP_test123'],
            ], 200),
            'api.paystack.co/transfer' => Http::response([
                'status' => true,
                'data' => ['transfer_code' => 'TRF_test123'],
            ], 200),
        ]);

        $admin = User::factory()->create(['is_admin' => true]);
        $user = User::factory()->create();
        $buyer = User::factory()->create();
        $this->createBookSale($user, $buyer, 5000);

        $bankAccount = $user->bankAccounts()->create([
            'bank_name' => 'GTBank',
            'bank_code' => '058',
            'account_number' => '0123456789',
            'account_name' => $user->name,
            'is_primary' => true,
            'is_verified' => true,
            'verified_at' => now(),
        ]);

        $withdrawal = $user->withdrawals()->create([
            'bank_account_id' => $bankAccount->id,
            'amount' => 3000,
            'fee' => 50,
            'net_amount' => 2950,
            'status' => 'pending',
            'reference' => \App\Models\Withdrawal::generateReference(),
        ]);

        $response = $this->actingAs($admin, 'sanctum')
            ->putJson("/api/admin/withdrawals/{$withdrawal->id}/approve");

        $response->assertStatus(200);
        $this->assertDatabaseHas('withdrawals', [
            'id' => $withdrawal->id,
            'status' => 'completed',
            'paystack_transfer_code' => 'TRF_test123',
        ]);
    }

    public function test_admin_can_reject_withdrawal_without_disbursing()
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $user = User::factory()->create();
        $buyer = User::factory()->create();
        $this->createBookSale($user, $buyer, 5000);

        $bankAccount = $user->bankAccounts()->create([
            'bank_name' => 'GTBank',
            'bank_code' => '058',
            'account_number' => '0123456789',
            'account_name' => $user->name,
            'is_primary' => true,
            'is_verified' => true,
            'verified_at' => now(),
        ]);

        $withdrawal = $user->withdrawals()->create([
            'bank_account_id' => $bankAccount->id,
            'amount' => 3000,
            'fee' => 50,
            'net_amount' => 2950,
            'status' => 'pending',
            'reference' => \App\Models\Withdrawal::generateReference(),
        ]);

        $response = $this->actingAs($admin, 'sanctum')
            ->putJson("/api/admin/withdrawals/{$withdrawal->id}/reject", [
                'reason' => 'Suspicious activity',
            ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('withdrawals', [
            'id' => $withdrawal->id,
            'status' => 'rejected',
            'reason' => 'Suspicious activity',
        ]);
    }

    public function test_non_admin_cannot_approve_withdrawal()
    {
        $user = User::factory()->create(['is_admin' => false]);
        $buyer = User::factory()->create();
        $this->createBookSale($user, $buyer, 5000);

        $bankAccount = $user->bankAccounts()->create([
            'bank_name' => 'GTBank', 'bank_code' => '058', 'account_number' => '0123456789',
            'account_name' => $user->name, 'is_primary' => true, 'is_verified' => true, 'verified_at' => now(),
        ]);

        $withdrawal = $user->withdrawals()->create([
            'bank_account_id' => $bankAccount->id, 'amount' => 3000, 'fee' => 50,
            'net_amount' => 2950, 'status' => 'pending',
            'reference' => \App\Models\Withdrawal::generateReference(),
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->putJson("/api/admin/withdrawals/{$withdrawal->id}/approve");

        $response->assertStatus(403);
    }

    public function test_payment_history_merges_all_four_sources()
    {
        $user = User::factory()->create(['is_affiliate' => true]);
        $buyer = User::factory()->create();

        // Buyer-side purchase.
        Payment::create([
            'user_id' => $user->id,
            'payable_id' => 999,
            'payable_type' => 'affiliate_enrollment',
            'amount' => 3000,
            'reference' => 'buy_ref',
            'status' => 'success',
        ]);

        // Seller-side book sale.
        $this->createBookSale($user, $buyer, 1000);

        // Affiliate commission.
        $this->createCommission($user, $buyer, 500);

        // Withdrawal.
        $bankAccount = $user->bankAccounts()->create([
            'bank_name' => 'GTBank', 'bank_code' => '058', 'account_number' => '0123456789',
            'account_name' => $user->name, 'is_primary' => true, 'is_verified' => true, 'verified_at' => now(),
        ]);
        $user->withdrawals()->create([
            'bank_account_id' => $bankAccount->id, 'amount' => 500, 'fee' => 50,
            'net_amount' => 450, 'status' => 'pending',
            'reference' => \App\Models\Withdrawal::generateReference(),
        ]);

        $response = $this->actingAs($user, 'sanctum')->getJson('/api/payments');

        $response->assertStatus(200);
        $types = collect($response->json('data'))->pluck('payable_type')->sort()->values()->all();
        $this->assertEquals(['Affiliate Commission', 'Book Sale', 'Payment', 'Withdrawal'], $types);
        $this->assertEquals(4, $response->json('total'));

        $bookSaleEntry = collect($response->json('data'))->firstWhere('payable_type', 'Book Sale');
        $this->assertEquals(800.0, $bookSaleEntry['amount']); // seller_amount, not the full sale amount
    }

    public function test_payment_stats_total_earned_matches_combined_earnings()
    {
        $user = User::factory()->create(['is_affiliate' => true]);
        $buyer = User::factory()->create();

        $this->createBookSale($user, $buyer, 1000); // 800
        $this->createCommission($user, $buyer, 500);

        $response = $this->actingAs($user, 'sanctum')->getJson('/api/payments/stats');

        $response->assertStatus(200)->assertJson([
            'total_earned' => 1300.0,
            'sale_payments' => 1,
            'affiliate_payments' => 1,
        ]);
    }

    public function test_enrollment_split_without_referrer_sends_full_platform_share_to_main_account()
    {
        $fakeHttp = Http::fake([
            'api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'data' => ['authorization_url' => 'https://checkout.paystack.com/x', 'reference' => 'ref_x'],
            ], 200),
        ]);

        $user = User::factory()->create(['is_affiliate' => false, 'referred_by' => null]);

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/affiliate/enroll');

        $response->assertStatus(200);

        Http::assertSent(function ($request) {
            if ($request->url() !== 'https://api.paystack.co/transaction/initialize') {
                return true;
            }
            // Not referred: platform keeps the whole ₦3,000. Partner gets
            // 40% of that (₦1,200 = 120000 kobo), main account keeps the
            // other 60% (₦1,800 = 180000 kobo) via transaction_charge.
            return $request['transaction_charge'] === 180000
                && $request['subaccount'] === config('services.paystack.partner_subaccount_code')
                && $request['metadata']['has_valid_referrer'] === false;
        });
    }

    public function test_enrollment_split_with_valid_referrer_reserves_referrer_share_in_main_account()
    {
        $referrer = User::factory()->create(['is_affiliate' => true]);
        $user = User::factory()->create(['is_affiliate' => false, 'referred_by' => $referrer->id]);

        Http::fake([
            'api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'data' => ['authorization_url' => 'https://checkout.paystack.com/x', 'reference' => 'ref_x'],
            ], 200),
        ]);

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/affiliate/enroll');

        $response->assertStatus(200);

        Http::assertSent(function ($request) {
            if ($request->url() !== 'https://api.paystack.co/transaction/initialize') {
                return true;
            }
            // Referred: platform's share is only 35% of ₦3,000 = ₦1,050.
            // Partner gets 40% of that (₦420 = 42000 kobo); everything
            // else - the referrer's 65% (₦1,950) plus the owner's 60% of
            // ₦1,050 (₦630) = ₦2,580 = 258000 kobo - stays in main account.
            return $request['transaction_charge'] === 258000
                && $request['metadata']['has_valid_referrer'] === true;
        });
    }

    public function test_verify_enrollment_credits_referrer_commission_only_when_locked_in_as_valid()
    {
        $referrer = User::factory()->create(['is_affiliate' => true]);
        $user = User::factory()->create(['is_affiliate' => false, 'referred_by' => $referrer->id]);

        Http::fake([
            'api.paystack.co/transaction/verify/*' => Http::response([
                'status' => true,
                'data' => [
                    'status' => 'success',
                    'amount' => 300000, // ₦3,000 in kobo
                    'metadata' => [
                        'user_id' => $user->id,
                        'type' => 'affiliate_enrollment',
                        'has_valid_referrer' => true,
                    ],
                ],
            ], 200),
        ]);

        $this->get('/api/affiliate/verify-enrollment?reference=ref_locked_true');

        $user->refresh();
        $this->assertTrue((bool) $user->is_affiliate);

        $this->assertDatabaseHas('affiliate_commissions', [
            'affiliate_id' => $referrer->id,
            'referred_user_id' => $user->id,
            'commission_amount' => 1950, // 65% of 3000
        ]);
    }

    public function test_verify_enrollment_does_not_credit_commission_when_locked_in_as_invalid()
    {
        $referrer = User::factory()->create(['is_affiliate' => true]);
        $user = User::factory()->create(['is_affiliate' => false, 'referred_by' => $referrer->id]);

        Http::fake([
            'api.paystack.co/transaction/verify/*' => Http::response([
                'status' => true,
                'data' => [
                    'status' => 'success',
                    'amount' => 300000,
                    'metadata' => [
                        'user_id' => $user->id,
                        'type' => 'affiliate_enrollment',
                        // Locked in as false at initiation time (e.g. the
                        // referrer wasn't a valid affiliate back then) -
                        // verification must honor that, not re-derive it
                        // from the referrer's now-current status.
                        'has_valid_referrer' => false,
                    ],
                ],
            ], 200),
        ]);

        $this->get('/api/affiliate/verify-enrollment?reference=ref_locked_false');

        $user->refresh();
        $this->assertTrue((bool) $user->is_affiliate);

        $this->assertDatabaseMissing('affiliate_commissions', [
            'affiliate_id' => $referrer->id,
            'referred_user_id' => $user->id,
        ]);
    }

    public function test_dead_become_affiliate_route_delegates_to_same_enrollment_logic()
    {
        Http::fake([
            'api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'data' => ['authorization_url' => 'https://checkout.paystack.com/x', 'reference' => 'ref_x'],
            ], 200),
        ]);

        $user = User::factory()->create(['is_affiliate' => false]);

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/user/become-affiliate');

        $response->assertStatus(200);

        Http::assertSent(function ($request) {
            // Delegating to AffiliateController::initiateEnrollment means
            // this dead/duplicate route now gets the subaccount split too,
            // instead of routing 100% to the main account like before.
            return $request->url() !== 'https://api.paystack.co/transaction/initialize'
                || $request['subaccount'] === config('services.paystack.partner_subaccount_code');
        });
    }

    public function test_ad_image_upload_rejects_oversized_file_with_validation_error()
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        $user = User::factory()->create();
        $category = Category::factory()->create();

        $oversized = \Illuminate\Http\UploadedFile::fake()->image('big.jpg')->size(6000); // > 5MB

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/ads', [
            'title' => 'Test Ad',
            'description' => 'This is a test ad description',
            'price' => 100,
            'location' => 'Lagos',
            'category_id' => $category->id,
            'images' => [$oversized],
        ]);

        $response->assertStatus(422)->assertJsonValidationErrors(['images.0']);
    }

    public function test_unauthenticated_requests_return_401_not_500()
    {
        // Regression test for the Handler::handleApiException bug where
        // AuthenticationException (not an HttpException subclass) fell
        // into the generic 500 branch instead of being mapped to 401.
        $response = $this->getJson('/api/withdrawals/stats');

        $response->assertStatus(401)->assertJson(['message' => 'Unauthenticated.']);
    }

    public function test_login_response_includes_user_data()
    {
        // Regression test: Login.jsx reads response.user and
        // response.access_token - the backend must return both.
        $user = User::factory()->create();

        $response = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $response->assertStatus(200)->assertJsonStructure(['user' => ['id', 'name', 'email'], 'access_token']);
        $this->assertEquals($user->id, $response->json('user.id'));
    }
}
