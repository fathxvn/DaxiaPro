<?php

namespace App\Http\Controllers\Admin\Settings;

use App\Http\Controllers\Controller;
use App\Services\ActivationSettings;
use App\Services\LozandServices;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class ActivationController extends Controller
{
    public function index(Request $request)
    {
        $result = $this->verify(safeDecrypt(config('site.product_key')), $request->getHost());
        $ip = (new LozandServices())->getIp();
        $template = config('site.template');

        return view("templates.$template.blades.admin.settings.activation", [
            'template' => $template,
            'page_title' => __('Activation Settings'),
            'license_information' => $result['license'],
            'verification_message' => $result['message'],
            'server_ip' => $ip['data']['ip'] ?? $request->server('SERVER_ADDR'),
        ]);
    }

    public function update(Request $request, ActivationSettings $settings)
    {
        $product = $request->input('product_key');
        $binso = $request->input('binso_api_key');
        if ($binso !== null && $binso !== '' && $binso !== 'DEMO' && !Str::isUuid($binso)) {
            return $this->respond($request, 400, __('Invalid binso api key.'));
        }

        // A Binso-only change verifies the stored license without activating it again.
        $activate = $product !== null && $product !== '';
        $key = $activate ? $product : safeDecrypt(config('site.product_key'));
        $result = $this->verify($key, $request->getHost(), $activate);
        if ($result['license'] === null) {
            return $this->respond($request, $result['status'], $result['message']);
        }

        $changes = [];
        if ($activate) {
            $changes['PRODUCT_KEY'] = encrypt($product);
        }
        if ($binso !== null && $binso !== '') {
            $changes['BINSO_API_KEY'] = encrypt($binso);
        }
        if ($changes && !$settings->save($changes)) {
            return $this->respond($request, 500, 'Vendor verification succeeded, but the settings could not be saved.');
        }

        $message = $activate
            ? __('License activated successfully for :domain', ['domain' => $request->getHost()])
            : 'License verified.';
        if ($changes && app()->configurationIsCached()) {
            $message = 'Settings saved. Rebuild the configuration cache and reopen Activation Settings to verify.';
        }

        return $this->respond($request, 200, $message);
    }

    private function verify(mixed $key, string $host, bool $activate = false): array
    {
        if (!Str::isUuid($key)) {
            return ['license' => null, 'status' => 400, 'message' => $activate
                ? __('Invalid product key.')
                : 'The stored license is missing or unreadable. Enter the original purchase key.'];
        }

        $unavailable = ['license' => null, 'status' => 503, 'message' => 'License verification is unavailable. Try again later.'];
        try {
            $client = Http::acceptJson()->withoutRedirecting()->connectTimeout(10)->timeout(30);
            $response = $activate
                ? $client->post('https://lozand.com/api/v1/license/activate', ['license_key' => $key, 'domain' => $host])
                : $client->withHeaders([
                    'x-license-key' => $key,
                    'x-domain' => $host,
                    'x-version' => config('site.version'),
                ])->get('https://lozand.com/api/v1/license/license-key/'.$key);
        } catch (ConnectionException) {
            // Transport exceptions may include the credential-bearing lookup URL.
            return $unavailable;
        }

        if ($response->serverError() || in_array($response->status(), [408, 429], true)) {
            return $unavailable;
        }

        $denied = ['license' => null, 'status' => 400, 'message' => __('License activation failed.')];
        if (in_array('LZ-LICENSE-ABUSE', [$response->json('code'), $response->json('message')], true)) {
            $denied['message'] = 'LZ-LICENSE-ABUSE';
            return $denied;
        }
        if ($response->clientError()) {
            return $denied;
        }
        if (!in_array($response->status(), [200, 201], true) || !is_array($body = $response->json())) {
            return $unavailable;
        }

        if ($this->rejected($body)) {
            return $denied;
        }
        $license = $body['data'] ?? null;
        if (!is_array($license) || !is_string($license['domain'] ?? null)) {
            return $unavailable;
        }
        if ($this->rejected($license) || strcasecmp($license['domain'], $host) !== 0
            || (array_key_exists('license_key', $license) && $license['license_key'] !== $key)) {
            return $denied;
        }

        return ['license' => ['domain' => $host] + array_filter(
            array_intersect_key($license, array_flip(['name', 'email', 'date'])), 'is_string'
        ), 'status' => 200, 'message' => ''];
    }

    private function rejected(array $record): bool
    {
        if (!empty($record['error']) || !empty($record['errors'])
            || (array_key_exists('status', $record) && !in_array($record['status'], ['success', 'active', 'valid', true], true))) {
            return true;
        }
        foreach (['success', 'active', 'valid'] as $flag) {
            if (array_key_exists($flag, $record) && $record[$flag] !== true) {
                return true;
            }
        }

        return false;
    }

    private function respond(Request $request, int $code, string $message)
    {
        $status = $code === 200 ? 'success' : 'error';

        return $request->expectsJson()
            ? response()->json(compact('status', 'message'), $code)
            : back()->with($status, $message);
    }
}
