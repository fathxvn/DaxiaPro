<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\Settings\ActivationController;
use Dotenv\Dotenv;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Client\Request as Outgoing;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LicenseActivationTest extends TestCase
{
    private const HOST = 'licensed.example.test';
    private const KEY = '00000000-0000-4000-8000-000000000001';
    private const ACTIVATE = 'https://lozand.com/api/v1/license/activate';
    private const LOOKUP = 'https://lozand.com/api/v1/license/license-key/'.self::KEY;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/dxp-license-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        $this->app->useEnvironmentPath($this->directory)->loadEnvironmentFrom('.env');
        file_put_contents($this->directory.'/.env', "# test fixture\nBINSO_API_URL=https://market.example.test\nOTHER_SETTING=keep\n");
        chmod($this->directory.'/.env', 0600);
        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'site.product_key' => null,
            'site.binso_api_key' => null,
            'services.binso.base_url' => 'https://market.example.test',
            'services.binso.api_key' => null,
            'site.template' => 'bento',
        ]);
        $this->app['translator']->handleMissingKeysUsing(null);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    private function vendor(mixed $response, bool $activate = false): void
    {
        Http::fake([
            $activate ? self::ACTIVATE : self::LOOKUP => $response,
            'https://market.example.test/ip' => Http::response(['data' => ['ip' => '192.0.2.1']]),
        ]);
    }

    private function page(): array
    {
        $request = Request::create('https://'.self::HOST.'/admin/settings/activation');
        return app(ActivationController::class)->index($request)->getData();
    }

    private function submit(array $data)
    {
        // Exercise the registered POST route independently of admin login/session fixtures.
        return $this->withoutMiddleware()->postJson('https://'.self::HOST.'/admin/settings/activation', $data);
    }

    public function test_only_the_vendor_can_confirm_the_stored_key_for_this_host(): void
    {
        config(['site.product_key' => encrypt(self::KEY)]);
        $this->vendor(Http::response(['data' => ['domain' => self::HOST, 'license_key' => self::KEY, 'name' => 'Test owner']]));
        $page = $this->page();
        $this->assertSame(['domain' => self::HOST, 'name' => 'Test owner'], $page['license_information']);
        Http::assertSent(fn (Outgoing $r) => $r->method() === 'GET' && $r->url() === self::LOOKUP
            && $r->hasHeader('x-domain', self::HOST) && $r->hasHeader('x-license-key', self::KEY));
    }

    public function test_wrong_encryption_key_cannot_create_a_verified_record_or_call_the_license_endpoint(): void
    {
        $oldCipher = new Encrypter(random_bytes(32), 'AES-256-CBC');
        config(['site.product_key' => $oldCipher->encrypt(self::KEY)]);
        $this->vendor(Http::response());
        $page = $this->page();
        $this->assertNull($page['license_information']);
        $this->assertStringContainsString('unreadable', $page['verification_message']);
        $this->submit(['binso_api_key' => 'DEMO'])->assertStatus(400);
        Http::assertNotSent(fn (Outgoing $r) => str_starts_with($r->url(), 'https://lozand.com/'));
    }

    public static function rejections(): array
    {
        return [
            'vendor rejection' => [403, ['message' => 'LZ-LICENSE-ABUSE'], 400],
            'explicit denial with data' => [200, ['status' => 'error', 'data' => ['domain' => self::HOST]], 400],
            'inactive entitlement' => [200, ['data' => ['domain' => self::HOST, 'active' => false]], 400],
            'other domain' => [201, ['data' => ['domain' => 'other.example.test']], 400],
            'other credential' => [200, ['data' => ['domain' => self::HOST, 'license_key' => 'different']], 400],
            'malformed approval' => [200, ['message' => 'OK'], 503],
            'invalid JSON' => [200, '<html>Unavailable</html>', 503],
            'redirect' => [302, [], 503],
            'vendor failure' => [503, [], 503],
        ];
    }

    #[DataProvider('rejections')]
    public function test_unsuccessful_lookup_and_activation_leave_credentials_intact(int $status, array|string $body, int $expected): void
    {
        config(['site.product_key' => encrypt(self::KEY)]);
        $original = file_get_contents($this->directory.'/.env');
        Http::fake([
            'https://lozand.com/*' => Http::response($body, $status),
            'https://market.example.test/ip' => Http::response(['data' => ['ip' => '192.0.2.1']]),
        ]);
        $this->assertNull($this->page()['license_information']);
        $response = $this->submit(['product_key' => self::KEY, 'binso_api_key' => 'DEMO']);
        $response->assertStatus($expected)->assertJsonPath('status', 'error');
        if ($status === 403) {
            $response->assertJsonPath('message', 'LZ-LICENSE-ABUSE');
        }
        $this->assertSame($original, file_get_contents($this->directory.'/.env'));
    }

    public function test_connectivity_failure_leaves_both_paths_unverified(): void
    {
        config(['site.product_key' => encrypt(self::KEY)]);
        Http::fake([
            'https://lozand.com/*' => Http::failedConnection(),
            'https://market.example.test/ip' => Http::response(['data' => ['ip' => '192.0.2.1']]),
        ]);
        $this->assertNull($this->page()['license_information']);
        $this->submit(['product_key' => self::KEY])->assertStatus(503)->assertDontSee(self::KEY);
        $this->assertArrayNotHasKey('PRODUCT_KEY', Dotenv::parse(file_get_contents($this->directory.'/.env')));
    }

    public function test_confirmed_activation_repairs_the_stored_key_and_preserves_other_settings(): void
    {
        config(['site.product_key' => 'unreadable']);
        $this->vendor(Http::response(['status' => 'success', 'data' => ['domain' => self::HOST]], 201), true);
        $this->submit(['product_key' => self::KEY, 'binso_api_key' => 'DEMO'])->assertOk()->assertJsonPath('status', 'success');
        Http::assertSent(fn (Outgoing $r) => $r->method() === 'POST' && $r->url() === self::ACTIVATE
            && $r->data() === ['license_key' => self::KEY, 'domain' => self::HOST]);
        $saved = Dotenv::parse(file_get_contents($this->directory.'/.env'));
        $this->assertSame(self::KEY, decrypt($saved['PRODUCT_KEY']));
        $this->assertSame('DEMO', decrypt($saved['BINSO_API_KEY']));
        $this->assertSame('keep', $saved['OTHER_SETTING']);
        $this->assertSame(0600, fileperms($this->directory.'/.env') & 0777);
    }

    public function test_cached_key_does_not_hide_a_stale_disk_value(): void
    {
        config(['site.product_key' => encrypt(self::KEY)]);
        $this->app->instance('config_loaded_from_cache', true);
        file_put_contents($this->directory.'/.env', "PRODUCT_KEY=stale\nBINSO_API_KEY=keep\n");
        $this->vendor(Http::response(['data' => ['domain' => self::HOST]]), true);
        $this->submit(['product_key' => self::KEY])->assertOk()->assertSee('Rebuild the configuration cache');
        $saved = Dotenv::parse(file_get_contents($this->directory.'/.env'));
        $this->assertSame(self::KEY, decrypt($saved['PRODUCT_KEY']));
        $this->assertSame('keep', $saved['BINSO_API_KEY']);
    }

    public function test_binso_only_change_verifies_without_reactivating_or_rewriting_the_license(): void
    {
        $stored = encrypt(self::KEY);
        config(['site.product_key' => $stored]);
        file_put_contents($this->directory.'/.env', 'PRODUCT_KEY='.$stored."\n");
        $this->vendor(Http::response(['data' => ['domain' => self::HOST]]));
        $this->submit(['binso_api_key' => 'DEMO'])->assertOk();
        Http::assertSentCount(1);
        $saved = Dotenv::parse(file_get_contents($this->directory.'/.env'));
        $this->assertSame($stored, $saved['PRODUCT_KEY']);
        $this->assertSame('DEMO', decrypt($saved['BINSO_API_KEY']));
    }

    public function test_invalid_input_never_calls_vendor(): void
    {
        Http::fake();
        $this->submit(['product_key' => 'dummy-invalid'])->assertStatus(400);
        Http::assertNothingSent();
    }

    public function test_unsaved_key_is_reported_even_if_vendor_accepted_it(): void
    {
        unlink($this->directory.'/.env');
        $this->vendor(Http::response(['data' => ['domain' => self::HOST]]), true);
        $this->submit(['product_key' => self::KEY])->assertStatus(500)->assertJsonPath('status', 'error');
    }
}
