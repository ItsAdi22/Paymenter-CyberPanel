<?php

namespace Paymenter\Extensions\Servers\CyberPanel;

use App\Classes\Extension\Server;
use App\Models\Service;
use App\Rules\Domain;
use Exception;
use Illuminate\Support\Str;

class CyberPanel extends Server
{
    private function request(string $endpoint, array $data = []): array
    {
        $host = rtrim($this->config('host'), '/');

        if (parse_url($host, PHP_URL_PORT) === null) {
            throw new Exception(
                "No port found in your CyberPanel host URL. " .
                "CyberPanel requires port 8090 (ex: https://1.2.3.4:8090). current value: \"{$host}\""
            );
        }

        $url = "{$host}/api/{$endpoint}";

        $payload = array_merge([
            'adminUser' => $this->config('username'),
            'adminPass' => $this->config('password'),
        ], $data);

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);

        $result   = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if (curl_errno($ch)) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new Exception('CyberPanel request failed: ' . $error);
        }

        curl_close($ch);

        if ($result === false || trim($result) === '') {
            throw new Exception("CyberPanel returned an empty response (HTTP {$httpCode}) at [{$url}]. Please verify your host configuration.");
        }

        $decoded = json_decode($result, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            $preview = trim(substr(strip_tags($result), 0, 300));
            throw new Exception("CyberPanel returned a non-JSON response (HTTP {$httpCode}) at [{$url}]. Preview: {$preview}");
        }

        if (isset($decoded['status']) && (int) $decoded['status'] !== 1) {
            $msg = $decoded['error_message'] ?? $decoded['errorMessage'] ?? $decoded['msg'] ?? 'Unknown CyberPanel error';
            throw new Exception($msg);
        }

        return $decoded;
    }

    private function rawRequest(string $host, string $username, string $password, string $endpoint, array $data = []): array
    {
        $host = rtrim($host, '/');
        $url  = "{$host}/api/{$endpoint}";

        $payload = array_merge([
            'adminUser' => $username,
            'adminPass' => $password,
        ], $data);

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);

        $result = curl_exec($ch);
        curl_close($ch);

        if (!$result) {
            throw new Exception('Unable to reach CyberPanel.');
        }

        $decoded = json_decode($result, true);

        if (json_last_error() !== JSON_ERROR_NONE || empty($decoded)) {
            throw new Exception('Invalid response from CyberPanel.');
        }

        return $decoded;
    }

    private function buildUsername(Service $service): string
    {
        $base = strtolower(preg_replace('/[^A-Za-z0-9]/', '', $service->user->name));

        if (empty($base)) {
            $base = 'user' . $service->user->id;
        }

        return substr($base, 0, 16);
    }

    private function fetchPackages(string $host, string $username, string $password): array
    {
        try {
            $response = $this->rawRequest($host, $username, $password, 'fetchPackages');

            $packages = $response['data'] ?? $response['packages'] ?? $response['packageList'] ?? [];

            $options = [];
            foreach ($packages as $package) {
                $name = is_array($package)
                    ? ($package['packageName'] ?? $package['name'] ?? null)
                    : (string) $package;

                if (!empty($name)) {
                    $options[] = ['value' => $name, 'label' => $name];
                }
            }

            return $options;
        } catch (Exception $e) {
            return [];
        }
    }

    private function userExists(string $username): bool
    {
        try {
            $response = $this->request('getUserInfo', ['username' => $username]);
            return !empty($response['data']) || isset($response['email']) || isset($response['firstName']);
        } catch (Exception $e) {
            return false;
        }
    }

    public function getConfig($values = []): array
    {
        return [
            [
                'name'        => 'host',
                'label'       => 'Host',
                'type'        => 'text',
                'required'    => true,
                'description' => 'URL CyberPanel (ex: https://1.2.3.4:8090 or https://exemple.com:8090)',
            ],
            [
                'name'        => 'username',
                'label'       => 'Admin Username',
                'type'        => 'text',
                'required'    => true,
                'description' => 'CyberPanel admin username',
            ],
            [
                'name'        => 'password',
                'label'       => 'Admin Password',
                'type'        => 'password',
                'required'    => true,
                'description' => 'CyberPanel admin password',
            ],
        ];
    }

    public function getProductConfig($values = []): array
    {
        $host     = $values['host']     ?? $this->config('host', '');
        $username = $values['username'] ?? $this->config('username', '');
        $password = $values['password'] ?? $this->config('password', '');

        $packages = (!empty($host) && !empty($username) && !empty($password))
            ? $this->fetchPackages($host, $username, $password)
            : [];

        $aclField = [
            'name'        => 'acl',
            'type'        => 'select',
            'label'       => 'ACL',
            'required'    => true,
            'description' => 'ACL assigned to the user if they are newly created',
            'options'     => [
                ['value' => 'user',     'label' => 'User'],
                ['value' => 'reseller', 'label' => 'Reseller'],
                ['value' => 'admin',    'label' => 'Admin'],
            ],
        ];

        $packageField = !empty($packages)
            ? [
                'name'        => 'package',
                'type'        => 'select',
                'label'       => 'Package',
                'required'    => true,
                'description' => 'CyberPanel package to assign to the account',
                'options'     => $packages,
            ]
            : [
                'name'        => 'package',
                'type'        => 'text',
                'label'       => 'Package',
                'required'    => true,
                'description' => 'The CyberPanel hosting package name',
            ];

        return [$packageField, $aclField];
    }

    public function testConfig(): bool|string
    {
        try {
            $this->request('verifyConn');
            return true;
        } catch (Exception $e) {
            return $e->getMessage();
        }
    }

    public function getCheckoutConfig(): array
    {
        return [
            [
                'name'        => 'domain',
                'type'        => 'text',
                'label'       => 'Domain Name',
                'required'    => true,
                'validation'  => [new Domain, 'required'],
                'placeholder' => 'example.com',
            ],
        ];
    }

    public function createServer(Service $service, $settings, $properties): array
    {
        $username = $this->buildUsername($service);
        $password = null;

        if ($this->userExists($username)) {

            $this->request('createWebsite', [
                'domainName'   => $properties['domain'],
                'ownerEmail'   => $service->user->email,
                'packageName'  => $settings['package'],
                'websiteOwner' => $username,
                'acl'          => $settings['acl'] ?? 'user',
            ]);
        } else {
            $password = Str::password(12);

            $this->request('createWebsite', [
                'domainName'    => $properties['domain'],
                'ownerEmail'    => $service->user->email,
                'packageName'   => $settings['package'],
                'websiteOwner'  => $username,
                'ownerPassword' => $password,
                'acl'           => $settings['acl'] ?? 'user',
            ]);
        }

        $service->properties()->updateOrCreate(
            ['key' => 'domain'],
            ['name' => 'CyberPanel Domain', 'value' => $properties['domain']]
        );

        $service->properties()->updateOrCreate(
            ['key' => 'cyberpanel_username'],
            ['name' => 'CyberPanel Username', 'value' => $username]
        );

        $returnData = [
            'domain'   => $properties['domain'],
            'username' => $username,
        ];

        if ($password !== null) {
            $returnData['password'] = $password;
        }

        return $returnData;
    }

    public function suspendServer(Service $service, $settings, $properties): bool
    {
        if (empty($properties['domain'])) {
            throw new Exception('This service has no associated domain.');
        }

        $this->request('submitWebsiteStatus', [
            'websiteName' => $properties['domain'],
            'state'       => 'Suspend',
        ]);

        return true;
    }

    public function unsuspendServer(Service $service, $settings, $properties): bool
    {
        if (empty($properties['domain'])) {
            throw new Exception('This service has no associated domain.');
        }

        $this->request('submitWebsiteStatus', [
            'websiteName' => $properties['domain'],
            'state'       => 'Un-Suspend',
        ]);

        return true;
    }

    public function terminateServer(Service $service, $settings, $properties): bool
    {
        if (empty($properties['domain'])) {
            throw new Exception('This service has no associated domain.');
        }

        $this->request('deleteWebsite', [
            'domainName' => $properties['domain'],
        ]);

        $service->properties()->whereIn('key', ['domain', 'cyberpanel_username'])->delete();

        return true;
    }

    public function getActions(Service $service, $settings, $properties): array
    {
        return [
            [
                'name'     => 'control_panel',
                'label'    => 'Go to CyberPanel',
                'function' => 'getURLPanel',
                'type'     => 'button',
            ],
        ];
    }

    public function getURLPanel(Service $service): string
    {
        return rtrim($this->config('host'), '/');
    }
}
