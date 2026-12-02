<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class MicrosoftAuthService
{
    public function isConfigured(): bool
    {
        return filled(config('services.microsoft.client_id'))
            && filled(config('services.microsoft.client_secret'));
    }

    public function authorizationUrl(string $state): string
    {
        return $this->authority().'/oauth2/v2.0/authorize?'.http_build_query([
            'client_id' => config('services.microsoft.client_id'),
            'response_type' => 'code',
            'redirect_uri' => $this->redirectUri(),
            'response_mode' => 'query',
            'scope' => 'openid profile email User.Read',
            'state' => $state,
            'prompt' => 'select_account',
        ]);
    }

    /**
     * @return array{id: string, email: string, name: string, service_id: ?string, designation: ?string, location: ?string, phone: ?string, nic: ?string}
     */
    public function userFromCode(string $code): array
    {
        $token = $this->accessToken($code);
        $profile = $this->graphProfile($token);

        $email = strtolower(trim((string) ($profile['mail'] ?? $profile['userPrincipalName'] ?? '')));
        $name = trim((string) ($profile['displayName'] ?? ''));
        $id = trim((string) ($profile['id'] ?? ''));
        $phones = $profile['businessPhones'] ?? [];
        $phone = trim((string) ($profile['mobilePhone'] ?? (is_array($phones) ? ($phones[0] ?? '') : '')));

        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Microsoft did not provide an email address for this account.');
        }

        return [
            'id' => $id,
            'email' => $email,
            'name' => $name !== '' ? $name : Str::before($email, '@'),
            'service_id' => $this->employeeNumber($profile),
            'designation' => $this->nullableString($profile['jobTitle'] ?? null),
            'location' => $this->nullableString($profile['officeLocation'] ?? null),
            'phone' => $phone !== '' ? Str::limit($phone, 20, '') : null,
            'nic' => null,
        ];
    }

    public function redirectUri(): string
    {
        $configured = trim((string) config('services.microsoft.redirect'));

        return $configured !== '' ? $configured : route('login.microsoft.callback');
    }

    private function authority(): string
    {
        $tenant = trim((string) config('services.microsoft.tenant', 'organizations')) ?: 'organizations';

        return 'https://login.microsoftonline.com/'.rawurlencode($tenant);
    }

    private function accessToken(string $code): string
    {
        try {
            $response = $this->http()
                ->asForm()
                ->acceptJson()
                ->post($this->authority().'/oauth2/v2.0/token', [
                    'client_id' => config('services.microsoft.client_id'),
                    'client_secret' => config('services.microsoft.client_secret'),
                    'code' => $code,
                    'redirect_uri' => $this->redirectUri(),
                    'grant_type' => 'authorization_code',
                ])
                ->throw();
        } catch (ConnectionException $exception) {
            throw $this->failed($exception, $this->connectionMessage($exception, 'Microsoft'));
        } catch (RequestException $exception) {
            throw $this->failed($exception, $this->tokenErrorMessage($exception));
        }

        $token = (string) $response->json('access_token');

        if ($token === '') {
            throw new RuntimeException('Could not complete Microsoft sign-in. Please try again.');
        }

        return $token;
    }

    /**
     * @return array<string, mixed>
     */
    private function graphProfile(string $accessToken): array
    {
        $select = 'id,displayName,mail,userPrincipalName,jobTitle,officeLocation,mobilePhone,businessPhones,employeeId,onPremisesSamAccountName';

        try {
            $profile = $this->graphMe($accessToken, ['$select' => $select]);
        } catch (RuntimeException) {
            $profile = $this->graphMe($accessToken);
        }

        return $profile;
    }

    /**
     * @param  array<string, string>  $query
     * @return array<string, mixed>
     */
    private function graphMe(string $accessToken, array $query = []): array
    {
        try {
            $response = $this->http()
                ->withToken($accessToken)
                ->acceptJson()
                ->get('https://graph.microsoft.com/v1.0/me', $query)
                ->throw();
        } catch (ConnectionException $exception) {
            throw $this->failed($exception, $this->connectionMessage($exception, 'Microsoft Graph'));
        } catch (RequestException $exception) {
            throw $this->failed($exception, $this->graphErrorMessage($exception));
        }

        $profile = $response->json();

        if (! is_array($profile)) {
            throw new RuntimeException('Could not complete Microsoft sign-in. Please try again.');
        }

        return $profile;
    }

    /**
     * @param  array<string, mixed>  $profile
     */
    private function employeeNumber(array $profile): ?string
    {
        foreach (['employeeId', 'onPremisesSamAccountName'] as $key) {
            $digits = preg_replace('/\D+/', '', (string) ($profile[$key] ?? '')) ?? '';
            if ($digits === '') {
                continue;
            }

            if ($key === 'onPremisesSamAccountName' && $digits !== (string) ($profile[$key] ?? '')) {
                continue;
            }

            return strlen($digits) < 6 ? str_pad($digits, 6, '0', STR_PAD_LEFT) : $digits;
        }

        return null;
    }

    private function nullableString(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text !== '' ? $text : null;
    }

    private function tokenErrorMessage(RequestException $exception): string
    {
        $payload = $this->errorPayload($exception);
        $code = strtolower($payload['error'] ?? '');
        $description = $payload['error_description'] ?? $payload['error'] ?? '';

        if (str_contains($description, 'AADSTS50011') || str_contains($description, 'redirect_uri') || $code === 'invalid_grant' && str_contains($description, 'redirect')) {
            return 'Microsoft login redirect URL does not match Azure. Please contact an administrator.';
        }

        if (str_contains($description, 'AADSTS7000215') || str_contains($description, 'AADSTS7000222') || $code === 'invalid_client') {
            return 'Microsoft login is misconfigured (client secret). Please contact an administrator.';
        }

        if ($code === 'invalid_grant') {
            return 'Microsoft sign-in expired. Please try again.';
        }

        return 'Could not complete Microsoft sign-in. Please try again.';
    }

    private function graphErrorMessage(RequestException $exception): string
    {
        $status = $exception->response?->status();

        if (in_array($status, [401, 403], true)) {
            return 'Microsoft did not allow this app to read your work profile. Please contact an administrator.';
        }

        return 'Could not complete Microsoft sign-in. Please try again.';
    }

    /**
     * @return array{error?: string, error_description?: string}
     */
    private function errorPayload(RequestException $exception): array
    {
        $json = $exception->response?->json();

        return is_array($json) ? $json : [];
    }

    /**
     * @return array<string, array{ok: bool, status: ?int, error: ?string}>
     */
    public function probeConnectivity(): array
    {
        $targets = [
            'login' => $this->authority().'/v2.0/.well-known/openid-configuration',
            'graph' => 'https://graph.microsoft.com/',
        ];

        $results = [];

        foreach ($targets as $name => $url) {
            try {
                $response = $this->http()->get($url);
                $results[$name] = [
                    'ok' => $response->status() < 500,
                    'status' => $response->status(),
                    'error' => null,
                ];
            } catch (Throwable $exception) {
                $results[$name] = [
                    'ok' => false,
                    'status' => null,
                    'error' => $exception->getMessage(),
                ];
            }
        }

        return $results;
    }

    private function http(): PendingRequest
    {
        $options = [
            'connect_timeout' => 10,
            'timeout' => 30,
            'curl' => defined('CURLOPT_IPRESOLVE') ? [CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4] : [],
        ];

        $proxy = trim((string) config('services.microsoft.proxy'));
        if ($proxy !== '') {
            $options['proxy'] = $proxy;
        }

        $caBundle = trim((string) config('services.microsoft.ca_bundle'));
        if ($caBundle !== '') {
            $options['verify'] = $caBundle;
        }

        return Http::withOptions($options);
    }

    private function connectionMessage(ConnectionException $exception, string $target): string
    {
        $detail = trim(preg_replace('/\s+/', ' ', $exception->getMessage()) ?? '');
        $detail = Str::limit($detail, 180, '');

        if ($detail === '') {
            return "The application server could not reach {$target}. Allow outbound HTTPS or set MICROSOFT_HTTP_PROXY.";
        }

        return "The application server could not reach {$target}: {$detail}";
    }

    private function failed(Throwable $exception, string $message): RuntimeException
    {
        report($exception);

        return new RuntimeException($message, 0, $exception);
    }
}
