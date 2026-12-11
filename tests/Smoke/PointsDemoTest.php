<?php

namespace Tests\Smoke;

use App\Models\Admin;
use App\Models\User;
use App\Services\PointsDemoLedger;
use App\Support\PointsDemo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;

class PointsDemoTest extends LocalMysqlTestCase
{
    private const PASSWORD = 'dxp-fixture-only-passphrase';

    protected function setUp(): void
    {
        parent::setUp();

        config(['dxp.demo_enabled' => true]);
        Mail::fake();
    }

    public function test_demo_requires_opt_in_and_the_isolated_environment(): void
    {
        config(['dxp.demo_enabled' => false]);
        $this->get(route('dxp.user.index'))->assertNotFound();
        $this->get(route('dxp.operator.index'))->assertNotFound();
        $this->postJson(route('dxp.operator.adjust'))->assertNotFound();

        config(['dxp.demo_enabled' => true, 'database.connections.mysql.host' => 'outside.example.test']);
        $this->get(route('dxp.user.index'))->assertNotFound();

        config(['database.connections.mysql.host' => 'mysql']);
        $this->app->instance('env', 'production');
        $this->get(route('dxp.user.index'))->assertNotFound();
        $this->app->instance('env', 'testing');

        $this->get(route('dxp.user.index'))->assertRedirect(route('user.login'));
        $this->get(route('dxp.operator.index'))->assertRedirect(route('admin.login'));
    }

    public function test_member_sees_only_their_balance_and_history_after_login_and_otp(): void
    {
        [$member, $accountId] = $this->member();
        $member->balance = '1234.56';
        $member->save();
        [, $otherAccountId] = $this->member();
        $operator = $this->admin();
        DB::table('dxp_demo_accounts')->where('id', $otherAccountId)->update(['balance' => 99]);
        DB::table('dxp_demo_entries')->insert([
            'account_id' => $otherAccountId,
            'operator_admin_id' => $operator->id,
            'delta' => 99,
            'balance_after' => 99,
            'request_id' => (string) Str::uuid(),
            'reason' => 'correction',
            'created_at' => now('UTC'),
        ]);

        $this->postJson(route('user.login.validate'), ['username' => $member->username, 'password' => self::PASSWORD])
            ->assertOk()->assertJsonPath('redirect', route('user.login.otp'));
        $this->get(route('dxp.user.index'))->assertRedirect(route('user.login.otp'));
        $this->postJson(route('user.login.otp.validate'), ['otp_code' => session('login_otp_code')])->assertOk();

        $this->get(route('dxp.user.index', ['account_id' => $otherAccountId]))
            ->assertOk()->assertSee('Saldo DXP')->assertSee('0 DXP')->assertSee('Belum ada perubahan poin.')
            ->assertDontSee('$1,234.56')->assertDontSee('99 DXP')
            ->assertDontSee('Koreksi demonstrasi')->assertDontSee('ID operator');
        $this->get(route('dxp.user.index', ['page' => 2, 'account_id' => $otherAccountId]))
            ->assertOk()->assertSee('Tidak ada catatan pada halaman ini.')->assertSee('Sebelumnya')
            ->assertDontSee('99 DXP');

        app(PointsDemoLedger::class)->adjust($operator->id, $accountId, (string) Str::uuid(), 15, 'scenario');
        $this->get(route('dxp.user.index', ['account_id' => $otherAccountId]))
            ->assertOk()->assertSee('15 DXP')->assertSee('Uji skenario')->assertDontSee('99 DXP');
        $this->assertDatabaseHas('users', ['id' => $member->id, 'balance' => '1234.56']);
        $this->get(route('user.dashboard'))->assertOk()
            ->assertSee('Exchange rates are temporarily unavailable.')
            ->assertSeeInOrder(['Wallet Balance', '$1,234.56'])
            ->assertDontSee('Saldo DXP');
        $this->postJson(route('dxp.operator.adjust'), $this->adjustment($accountId))->assertUnauthorized();
        $this->postJson(route('user.logout'))->assertOk();
        $this->get(route('dxp.user.index'))->assertRedirect(route('user.login'));
    }

    public function test_p2p_preview_identifies_only_fixed_recipients_and_never_posts_a_transfer(): void
    {
        [$member, $accountId] = $this->member();
        [$otherMember, $otherAccountId] = $this->member();
        $operator = $this->admin();
        app(PointsDemoLedger::class)->adjust($operator->id, $accountId, (string) Str::uuid(), 35, 'scenario');
        $legacy = $this->legacyState();
        $accounts = DB::table('dxp_demo_accounts')->orderBy('id')->get()->toJson();
        $entries = DB::table('dxp_demo_entries')->orderBy('id')->get()->toJson();
        $url = route('dxp.user.p2p');
        $this->actingAs($member, 'web')->withSession(['user_otp_verified' => true]);

        $this->get(route('dxp.user.index'))->assertOk()->assertSee($url);
        $this->get($url)->assertOk()->assertSee('User ID penerima')
            ->assertSeeInOrder([
                'Contoh riwayat simulasi',
                'Keluar', 'Rani Demo · DEMO-001', '-25 DXP',
                'Masuk', 'Bima Demo · DEMO-002', '+40 DXP',
            ])
            ->assertSee('aria-describedby="amount-help"', false)
            ->assertSee('Poin bulat, 1–10.000 DXP.')
            ->assertDontSee('Konfirmasi simulasi')->assertDontSee($otherMember->username);

        $payload = ['recipient_id' => 'DEMO-002', 'amount' => '1234', 'account_id' => $otherAccountId];
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->post($url, $payload)->assertOk()->assertSee('Konfirmasi simulasi')
                ->assertSee('Penerima')->assertSee('Bima Demo · DEMO-002')->assertSee('1.234 DXP');
        }
        $this->post($url, [...$payload, 'amount' => '10000'])->assertOk()
            ->assertSee('Konfirmasi simulasi')->assertSee('<dd>10.000 DXP</dd>', false);
        $this->get($url)->assertOk()->assertDontSee('1.234 DXP')->assertSee('Contoh riwayat simulasi');

        $this->from($url)->post($url, ['recipient_id' => (string) $otherMember->id, 'amount' => '1.5'])
            ->assertRedirect($url)->assertSessionHasErrors(['recipient_id', 'amount']);
        $this->get($url)->assertOk()->assertSee('role="alert"', false)
            ->assertSee('Gunakan User ID dummy yang tersedia di formulir.')
            ->assertSee('Masukkan jumlah simulasi sebagai bilangan bulat')
            ->assertSee('aria-describedby="amount-help amount-error"', false)
            ->assertDontSee('Konfirmasi simulasi')->assertDontSee($otherMember->username);

        $input = ['recipient_id' => 'DEMO-001', 'amount' => '10'];
        foreach ([
            ['recipient_id', 'DEMO-999'],
            ['recipient_id', ['DEMO-001']],
            ['recipient_id', $otherMember->username],
            ['amount', true],
            ['amount', 0],
            ['amount', -1],
            ['amount', 10001],
            ['amount', '1e2'],
        ] as [$field, $value]) {
            $this->postJson($url, [...$input, $field => $value])->assertUnprocessable()->assertJsonValidationErrors($field);
        }

        $this->assertSame($accounts, DB::table('dxp_demo_accounts')->orderBy('id')->get()->toJson());
        $this->assertSame($entries, DB::table('dxp_demo_entries')->orderBy('id')->get()->toJson());
        $this->assertSame($legacy, $this->legacyState());
    }

    public function test_p2p_form_and_preview_require_the_existing_dummy_member_guard(): void
    {
        $url = route('dxp.user.p2p');
        $payload = ['recipient_id' => 'DEMO-001', 'amount' => '10'];
        config(['dxp.demo_enabled' => false]);
        $this->get($url)->assertNotFound();
        $this->postJson($url, $payload)->assertNotFound();

        config(['dxp.demo_enabled' => true]);
        $this->get($url)->assertRedirect(route('user.login'));
        $this->postJson($url, $payload)->assertUnauthorized();
        $this->actingAs($this->admin(), 'admin')->withSession(['admin_otp_verified' => true]);
        $this->postJson($url, $payload)->assertUnauthorized();

        [$member] = $this->member();
        $this->actingAs($member, 'web')->get($url)->assertRedirect(route('user.login.otp'));
        $this->withSession(['user_otp_verified' => true, 'admin_impersonation' => true]);
        $this->get($url)->assertForbidden();
        $this->postJson($url, $payload)->assertForbidden();

        session()->forget('admin_impersonation');
        [$nonDummy] = $this->member(dummy: false);
        $this->actingAs($nonDummy, 'web')->postJson($url, $payload)->assertForbidden();
    }

    public function test_operator_changes_audit_history_once_without_touching_legacy_balances(): void
    {
        [$member, $accountId] = $this->member();
        [, $otherAccountId] = $this->member();
        $operator = $this->admin();
        $legacy = $this->legacyState();

        $this->postJson(route('admin.login.validate'), ['login' => $operator->username, 'password' => self::PASSWORD])
            ->assertOk()->assertJsonPath('redirect', route('admin.login.otp'));
        $this->get(route('dxp.operator.index'))->assertRedirect(route('admin.login.otp'));
        $this->postJson(route('admin.login.otp.validate'), ['otp_code' => session('admin_login_otp_code')])->assertOk();
        $this->get(route('dxp.operator.index'))->assertOk()
            ->assertSee('Panel operator')->assertSee('Belum ada perubahan poin.')->assertSee('Menyimpan penyesuaian')
            ->assertSee($member->username.' · #'.$accountId.' · 0 DXP');

        $credit = $this->adjustment($accountId);
        $this->postJson(route('dxp.operator.adjust'), $credit)->assertRedirect(route('dxp.operator.index'))
            ->assertSessionHas('dxp_status', 'Penyesuaian DXP telah tercatat.');
        $this->postJson(route('dxp.operator.adjust'), [...$credit, 'request_id' => strtoupper($credit['request_id'])])
            ->assertRedirect(route('dxp.operator.index'))
            ->assertSessionHas('dxp_status', 'Permintaan ini sudah tercatat. Saldo DXP tidak berubah lagi.');
        $this->postJson(route('dxp.operator.adjust'), [...$credit, 'account_id' => $otherAccountId])->assertConflict();
        $this->postJson(route('dxp.operator.adjust'), [...$credit, 'amount' => 11])->assertConflict();
        $this->post(route('dxp.operator.adjust'), [...$credit, 'amount' => 11])
            ->assertRedirect(route('dxp.operator.index'))->assertSessionHasErrors('adjustment');
        $this->get(route('dxp.operator.index'))->assertOk()
            ->assertSee('Periksa riwayat sebelum mengirim lagi.');
        $this->assertDatabaseHas('dxp_demo_accounts', ['id' => $accountId, 'balance' => 10]);
        $this->assertDatabaseHas('dxp_demo_accounts', ['id' => $otherAccountId, 'balance' => 0]);

        $this->postJson(route('dxp.operator.adjust'), [
            ...$this->adjustment($accountId),
            'action' => 'debit',
            'amount' => 3,
            'reason' => 'correction',
        ])->assertRedirect(route('dxp.operator.index'));
        $this->assertDatabaseHas('dxp_demo_accounts', ['id' => $accountId, 'balance' => 7]);
        $entries = DB::table('dxp_demo_entries')->where('account_id', $accountId)->orderBy('id')->get();
        $this->assertCount(2, $entries);
        $this->assertSame(7, $entries->sum('delta'));
        $this->assertSame([10, 7], $entries->pluck('balance_after')->all());
        $this->assertSame([$operator->id, $operator->id], $entries->pluck('operator_admin_id')->all());
        $this->assertSame(['scenario', 'correction'], $entries->pluck('reason')->all());
        $this->get(route('dxp.operator.index'))->assertOk()->assertSee('Riwayat audit')->assertSee('+10 DXP')->assertSee('-3 DXP')
            ->assertSee($member->username.' · #'.$accountId);
        $this->assertSame($legacy, $this->legacyState());

        $this->postJson(route('admin.logout'))->assertOk();
        $this->get(route('dxp.operator.index'))->assertRedirect(route('admin.login'));
    }

    public function test_member_and_operator_history_displays_directions_and_paginates(): void
    {
        [$member, $accountId] = $this->member();
        [$other, $otherAccountId] = $this->member();
        $operator = $this->admin();
        $ledger = app(PointsDemoLedger::class);
        $this->travelTo(now('UTC')->setDate(2025, 3, 15)->setTime(12, 34, 56));

        $ledger->adjust($operator->id, $accountId, (string) Str::uuid(), 40, 'scenario');
        for ($i = 0; $i < 14; $i++) {
            $ledger->adjust($operator->id, $accountId, (string) Str::uuid(), 1, 'scenario');
        }
        $ledger->adjust($operator->id, $accountId, (string) Str::uuid(), -3, 'correction');
        $ledger->adjust($operator->id, $otherAccountId, (string) Str::uuid(), 99, 'scenario');

        $this->actingAs($member, 'web')->withSession(['user_otp_verified' => true]);
        $this->get(route('dxp.user.index', ['account_id' => $otherAccountId]))->assertOk()
            ->assertSee('class="table-scroll" tabindex="0" role="region"', false)
            ->assertSee('aria-label="Tabel riwayat poin"', false)
            ->assertSee('Waktu (UTC)')
            ->assertSeeInOrder(['2025-03-15 12:34:56', 'Keluar', '-3 DXP', '51 DXP', 'Koreksi demonstrasi'])
            ->assertSee('Arah')
            ->assertSee(route('dxp.user.index', ['page' => 2]))
            ->assertDontSee('+40 DXP')->assertDontSee('+99 DXP')->assertDontSee('ID operator');
        $this->get(route('dxp.user.index', ['page' => 2]))->assertOk()
            ->assertSeeInOrder(['Masuk', '+40 DXP'])
            ->assertSee('Sebelumnya')->assertDontSee('Berikutnya')->assertDontSee('-3 DXP');
        $this->get(route('dxp.user.index', ['page' => 3]))->assertOk()
            ->assertSee('Tidak ada catatan pada halaman ini.')->assertSee('Sebelumnya')
            ->assertDontSee('aria-label="Tabel riwayat poin"', false);

        $this->actingAs($operator, 'admin')->withSession(['admin_otp_verified' => true]);
        $this->get(route('dxp.operator.index'))->assertOk()
            ->assertSee('class="table-scroll" tabindex="0" role="region"', false)
            ->assertSee('aria-label="Tabel riwayat audit"', false)
            ->assertSee('ID operator')
            ->assertSeeInOrder([$other->username.' · #'.$otherAccountId, 'Masuk', '+99 DXP', 'Keluar', '-3 DXP'])
            ->assertSee(route('dxp.operator.index', ['page' => 2]))->assertDontSee('+40 DXP');
        $this->get(route('dxp.operator.index', ['page' => 2]))->assertOk()
            ->assertSeeInOrder(['Masuk', '+40 DXP'])
            ->assertSee('Sebelumnya')->assertDontSee('Berikutnya')->assertDontSee('+99 DXP');
        $this->get(route('dxp.operator.index', ['page' => 3]))->assertOk()
            ->assertSee('Tidak ada catatan pada halaman ini.')->assertSee('Sebelumnya')
            ->assertDontSee('aria-label="Tabel riwayat audit"', false);
    }

    public function test_operator_can_review_history_after_member_loses_adjustment_eligibility(): void
    {
        [$member, $accountId] = $this->member();
        $operator = $this->admin();
        app(PointsDemoLedger::class)->adjust($operator->id, $accountId, (string) Str::uuid(), 15, 'scenario');
        $entries = DB::table('dxp_demo_entries')->where('account_id', $accountId);
        $originalEntry = (array) $entries->sole();
        $member->update(['status' => 'suspended']);

        $this->actingAs($operator, 'admin')->withSession(['admin_otp_verified' => true]);
        $this->get(route('dxp.operator.index'))->assertOk()
            ->assertSee('Tidak ada akun dummy yang dapat disesuaikan.')
            ->assertSee($member->username)->assertSee('+15 DXP')
            ->assertDontSee('id="dxp-adjustment"', false);
        $this->postJson(route('dxp.operator.adjust'), $this->adjustment($accountId))->assertNotFound();
        $this->post(route('dxp.operator.adjust'), $this->adjustment($accountId))
            ->assertRedirect(route('dxp.operator.index'))->assertSessionHasErrors('adjustment');
        $this->get(route('dxp.operator.index'))->assertOk()->assertSee('Akun dummy ini tidak tersedia untuk penyesuaian.');
        $this->withSession(['admin_impersonation' => true])
            ->getJson(route('dxp.operator.index'))->assertForbidden()->assertDontSee($member->username);
        session()->forget('admin_impersonation');

        $this->actingAs($member, 'web')->withSession(['user_otp_verified' => true])
            ->getJson(route('dxp.user.index'))->assertForbidden()->assertDontSee('15 DXP');

        $this->assertDatabaseHas('dxp_demo_accounts', ['id' => $accountId, 'balance' => 15]);
        $this->assertSame($originalEntry, (array) $entries->sole());
    }

    public function test_demo_rejects_unenrolled_admins_non_dummy_identities_and_impersonation(): void
    {
        $unregisteredAdmin = $this->admin(enrolled: false);
        $this->actingAs($unregisteredAdmin, 'admin')->withSession(['admin_otp_verified' => true]);
        $this->get(route('dxp.operator.index'))->assertForbidden()->assertSee('Akses demonstrasi DXP ditolak');

        $otherAdmin = $this->admin(dummy: false);
        $this->actingAs($otherAdmin, 'admin');
        $this->postJson(route('dxp.operator.adjust'))->assertForbidden();

        $operator = $this->admin();
        $this->actingAs($operator, 'admin')->withSession(['admin_impersonation' => true]);
        $this->postJson(route('dxp.operator.adjust'))->assertForbidden();
        session()->forget('admin_impersonation');

        $operator->update(['status' => 0]);
        $this->actingAs($operator->refresh(), 'admin')->postJson(route('dxp.operator.adjust'))->assertForbidden();
        $this->getJson(route('dxp.operator.index'))->assertForbidden();

        $revoked = $this->admin();
        $this->actingAs($revoked, 'admin')->get(route('dxp.operator.index'))->assertOk();
        DB::table('dxp_demo_operators')->where('admin_id', $revoked->id)->delete();
        $this->getJson(route('dxp.operator.index'))->assertForbidden();
        $this->postJson(route('dxp.operator.adjust'))->assertForbidden();

        [$otherUser] = $this->member(dummy: false);
        $this->actingAs($otherUser, 'web')->withSession(['user_otp_verified' => true]);
        $this->get(route('dxp.user.index'))->assertForbidden();
    }

    public function test_adjustment_rejects_invalid_input_and_balance_bounds(): void
    {
        [, $accountId] = $this->member();
        [, $otherId] = $this->member(dummy: false);
        $this->actingAs($this->admin(), 'admin')->withSession(['admin_otp_verified' => true]);

        foreach ([
            ['amount', '1.5'],
            ['amount', 0],
            ['amount', -1],
            ['amount', 10001],
            ['amount', '999999999999999999999'],
            ['amount', true],
            ['account_id', true],
            ['account_id', ['1']],
            ['action', ['credit']],
            ['action', 'transfer'],
            ['reason', ''],
            ['request_id', 'invalid-key'],
        ] as [$field, $value]) {
            $this->postJson(route('dxp.operator.adjust'), [...$this->adjustment($accountId), $field => $value])
                ->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->postJson(route('dxp.operator.adjust'), $this->adjustment($otherId))->assertNotFound();
        $this->postJson(route('dxp.operator.adjust'), [...$this->adjustment($accountId), 'action' => 'debit'])
            ->assertUnprocessable()->assertJsonValidationErrors('amount')
            ->assertJsonPath('errors.amount.0', 'Saldo DXP tidak cukup untuk pengurangan ini.');
        $this->from(route('dxp.operator.index'))
            ->post(route('dxp.operator.adjust'), [...$this->adjustment($accountId), 'amount' => 0])
            ->assertRedirect(route('dxp.operator.index'))->assertSessionHasErrors('amount');
        $form = $this->get(route('dxp.operator.index'))->assertOk()
            ->assertSee('id="dxp-adjust-errors" role="alert" tabindex="-1"', false)
            ->assertSee("document.getElementById('dxp-adjust-errors').focus();", false)
            ->assertSee('Masukkan jumlah DXP sebagai bilangan bulat antara 1 dan 10.000.');
        $this->assertMatchesRegularExpression(
            '/<input[^>]*name="amount"[^>]*aria-describedby="dxp-amount-help dxp-adjust-errors"\s+aria-invalid="true"/',
            $form->getContent(),
        );
        $this->assertDatabaseHas('dxp_demo_accounts', ['id' => $accountId, 'balance' => 0]);
        $this->assertDatabaseMissing('dxp_demo_entries', ['account_id' => $accountId]);

        $this->postJson(route('dxp.operator.adjust'), [...$this->adjustment($accountId), 'amount' => 10000])
            ->assertRedirect(route('dxp.operator.index'));
        $this->get(route('dxp.operator.index'))->assertOk()
            ->assertDontSee('id="dxp-adjust-errors"', false)
            ->assertDontSee("document.getElementById('dxp-adjust-errors').focus();", false);
        $this->postJson(route('dxp.operator.adjust'), $this->adjustment($accountId))
            ->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->assertDatabaseHas('dxp_demo_accounts', ['id' => $accountId, 'balance' => 10000]);
    }

    public function test_failure_between_audit_insert_and_balance_update_rolls_back_both(): void
    {
        [, $accountId] = $this->member();
        $this->actingAs($this->admin(), 'admin')->withSession(['admin_otp_verified' => true]);
        $payload = $this->adjustment($accountId);
        $simulateFailure = true;
        DB::connection()->beforeExecuting(function (string $query) use (&$simulateFailure) {
            if ($simulateFailure && str_starts_with($query, 'update `dxp_demo_accounts`')) {
                throw new RuntimeException('Simulated local ledger write failure.');
            }
        });

        $this->postJson(route('dxp.operator.adjust'), $payload)->assertServerError();
        $simulateFailure = false;
        $this->assertDatabaseMissing('dxp_demo_entries', ['request_id' => $payload['request_id']]);
        $this->assertDatabaseHas('dxp_demo_accounts', ['id' => $accountId, 'balance' => 0]);
        $this->postJson(route('dxp.operator.adjust'), $payload)->assertRedirect(route('dxp.operator.index'));
        $this->assertDatabaseHas('dxp_demo_accounts', ['id' => $accountId, 'balance' => 10]);
    }

    public function test_ledger_rejects_invalid_adjustments_before_writing(): void
    {
        [, $accountId] = $this->member();
        $operator = $this->admin();
        $requestId = (string) Str::uuid();

        foreach ([
            ['reason', $requestId, 10, 'invalid-reason'],
            ['request_id', 'invalid-key', 10, 'scenario'],
            ['amount', $requestId, 0, 'scenario'],
            ['amount', $requestId, -10001, 'scenario'],
        ] as [$field, $id, $delta, $reason]) {
            try {
                app(PointsDemoLedger::class)->adjust($operator->id, $accountId, $id, $delta, $reason);
                $this->fail("Invalid $field must be rejected.");
            } catch (\Illuminate\Validation\ValidationException $exception) {
                $this->assertArrayHasKey($field, $exception->errors());
            }
        }

        $this->assertDatabaseMissing('dxp_demo_entries', [
            'request_id' => $requestId,
        ]);

        $this->assertDatabaseHas('dxp_demo_accounts', [
            'id' => $accountId,
            'balance' => 0,
        ]);
    }

    private function member(bool $dummy = true): array
    {
        $username = PointsDemo::MEMBER_PREFIX.Str::lower(Str::random(12));
        $user = User::create([
            'first_name' => 'Dummy',
            'last_name' => 'Member',
            'username' => $username,
            'email' => $username.'@'.($dummy ? PointsDemo::DOMAIN : 'example.test'),
            'password' => self::PASSWORD,
        ]);

        return [$user->refresh(), DB::table('dxp_demo_accounts')->insertGetId(['user_id' => $user->id])];
    }

    private function admin(bool $enrolled = true, bool $dummy = true): Admin
    {
        $username = PointsDemo::OPERATOR_PREFIX.Str::lower(Str::random(12));
        $admin = Admin::create([
            'name' => 'Dummy Operator',
            'username' => $username,
            'email' => $username.'@'.($dummy ? PointsDemo::DOMAIN : 'example.test'),
            'password' => self::PASSWORD,
        ]);
        if ($enrolled) {
            DB::table('dxp_demo_operators')->insert(['admin_id' => $admin->id]);
        }

        return $admin->refresh();
    }

    private function adjustment(int $accountId): array
    {
        return [
            'account_id' => $accountId,
            'action' => 'credit',
            'amount' => 10,
            'reason' => 'scenario',
            'request_id' => (string) Str::uuid(),
        ];
    }

    private function legacyState(): array
    {
        $state = ['users' => DB::table('users')->select('id', 'balance', 'referral_code', 'referrer_id')->orderBy('id')->get()->toJson()];
        foreach (['transactions', 'deposits', 'withdrawals', 'investments', 'investment_earnings', 'trading_accounts', 'jobs'] as $table) {
            $state[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }

        return $state;
    }
}
