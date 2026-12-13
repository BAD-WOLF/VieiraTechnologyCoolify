<?php

namespace App\Services\Platform\Efi;

use Carbon\CarbonInterface;
use GuzzleHttp\Exception\ConnectException as GuzzleConnectException;
use GuzzleHttp\Exception\RequestException as GuzzleRequestException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Efí Bank API client (OAuth 2.0 client credentials with the Client ID and Client Secret of an Efí
 * application, which works for accounts without CNPJ, "Efí Pro"):
 *
 * - API Cobranças (https://dev.efipay.com.br/docs/api-cobrancas): boleto with a Pix QR code
 *   ("Bolix"), its notifications (a token posted to the charge's notification_url) and its status.
 * - API Pix (https://dev.efipay.com.br/docs/api-pix), standard API of the Banco Central: charges
 *   with a due date ("cobv") and the webhook of the Pix key. Every call, the token included, goes
 *   with the certificate of the application (mutual TLS).
 */
class EfiClient
{
    public const API_CHARGES = 'charges';

    public const API_PIX = 'pix';

    private const DUE_CHARGES = '/v2/cobv';

    /**
     * cURL errors of a request that never left this server: the host name was not resolved (6) or
     * the connection was refused, or the host or the network unreachable (7). Only these send again
     * a call that creates a charge; after a timeout (28), a reset (56) or an empty answer (52)
     * Efí may have created it.
     */
    public const UNSENT_CURL_ERRORS = [6, 7];

    public function token(string $api, bool $fresh = false): string
    {
        $cacheKey = self::tokenCacheKey($api);
        if (! $fresh && is_string($cached = Cache::get($cacheKey)) && $cached !== '') {
            return $cached;
        }

        return (string) $this->authorize($api)['access_token'];
    }

    /**
     * Asks Efí for a new token of the API (the Pix one with the certificate) and keeps it.
     *
     * @return array{access_token: string, scope?: string, expires_in?: int} answer of Efí
     */
    public function authorize(string $api): array
    {
        $request = Http::acceptJson()
            ->asJson()
            ->withBasicAuth((string) EfiSettings::value('client_id'), (string) EfiSettings::value('client_secret'))
            ->timeout((int) config('platform.efi.timeout', 30));
        $response = $api === self::API_PIX
            ? $request->withOptions($this->tlsOptions())->post(EfiSettings::pixUrl().'/oauth/token', ['grant_type' => 'client_credentials'])
            : $request->post(EfiSettings::chargesUrl().'/v1/authorize', ['grant_type' => 'client_credentials']);
        if ($response->failed() || blank($response->json('access_token'))) {
            throw EfiException::fromResponse($api === self::API_PIX ? 'Efí Pix authentication' : 'Efí Cobranças authentication', $response);
        }
        $answer = (array) $response->json();
        Cache::put(self::tokenCacheKey($api), (string) $answer['access_token'], max(60, (int) ($answer['expires_in'] ?? 600) - 60));

        return $answer;
    }

    public static function tokenCacheKey(string $api): string
    {
        return 'platform:efi:token:'.sha1(EfiSettings::environment().'|'.EfiSettings::value('client_id').'|'.$api);
    }

    public static function forgetTokens(): void
    {
        foreach ([self::API_CHARGES, self::API_PIX] as $api) {
            Cache::forget(self::tokenCacheKey($api));
        }
    }

    /**
     * Issues a boleto with a Pix QR code in one step.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed> "data" of the answer (charge_id, barcode, pix, link, pdf...)
     */
    public function createBoleto(array $payload): array
    {
        $data = (array) $this->request(self::API_CHARGES, 'POST', '/v1/charge/one-step', $payload, creates: true)->json('data');
        if (blank($data['charge_id'] ?? null)) {
            throw new EfiException('Efí did not return the charge id (charge_id).');
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    public function charge(string $chargeId): array
    {
        return (array) $this->request(self::API_CHARGES, 'GET', '/v1/charge/'.rawurlencode($chargeId))->json('data');
    }

    public function cancelCharge(string $chargeId): void
    {
        $this->request(self::API_CHARGES, 'PUT', '/v1/charge/'.rawurlencode($chargeId).'/cancel');
    }

    /**
     * Boletos whose custom_id is $customId (the number of an invoice), created from the day before
     * $since to tomorrow. The listing of the Cobranças API is in beta: when it fails, it is the
     * same as finding none.
     *
     * @return array<int, array<string, mixed>> each with its charge_id, status and custom_id
     */
    public function boletos(string $customId, CarbonInterface $since): array
    {
        try {
            $data = $this->request(self::API_CHARGES, 'GET', '/v1/charges', [
                'charge_type' => 'billet',
                'custom_id' => $customId,
                'begin_date' => $since->copy()->subDay()->toDateString(),
                'end_date' => now()->addDay()->toDateString(),
                'date_of' => 'creation',
            ])->json('data');
        } catch (\Throwable $e) {
            Log::warning('The listing of the Efí boletos failed (it is in beta); none found.', ['custom_id' => $customId, 'error' => $e->getMessage()]);

            return [];
        }

        $boletos = [];
        foreach (is_array($data) ? $data : [] as $boleto) {
            $chargeId = is_array($boleto) ? (string) (data_get($boleto, 'charge_id') ?? data_get($boleto, 'id') ?? '') : '';
            // Only the boletos of the invoice, whatever filter the beta listing applied.
            if ($chargeId === '' || (filled(data_get($boleto, 'custom_id')) && (string) data_get($boleto, 'custom_id') !== $customId)) {
                continue;
            }
            $boletos[] = [...$boleto, 'charge_id' => $chargeId];
        }

        return $boletos;
    }

    /**
     * Marks a boleto as paid ("settled"), the way the sandbox confirms a payment.
     */
    public function settleCharge(string $chargeId): void
    {
        $this->request(self::API_CHARGES, 'PUT', '/v1/charge/'.rawurlencode($chargeId).'/settle');
    }

    /**
     * Changes of the charges behind a notification token (the POST Efí sends to notification_url).
     *
     * @return array<int, array<string, mixed>>
     */
    public function notification(string $token): array
    {
        return array_values(array_filter((array) $this->request(self::API_CHARGES, 'GET', '/v1/notification/'.rawurlencode($token))->json('data'), 'is_array'));
    }

    /**
     * Creates the Pix charge with a due date "txid" (26 to 35 letters and digits).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createDueCharge(string $txid, array $payload): array
    {
        $charge = (array) $this->request(self::API_PIX, 'PUT', self::DUE_CHARGES.'/'.rawurlencode($txid), $payload, creates: true)->json();
        if (blank($charge['pixCopiaECola'] ?? null)) {
            throw new EfiException('Efí did not return the Pix code (pixCopiaECola).');
        }

        return $charge;
    }

    /**
     * @return array<string, mixed>
     */
    public function dueCharge(string $txid): array
    {
        return (array) $this->request(self::API_PIX, 'GET', self::DUE_CHARGES.'/'.rawurlencode($txid))->json();
    }

    public function cancelDueCharge(string $txid): void
    {
        $this->request(self::API_PIX, 'PATCH', self::DUE_CHARGES.'/'.rawurlencode($txid), ['status' => 'REMOVIDA_PELO_USUARIO_RECEBEDOR']);
    }

    /**
     * Pix notifications of the key go to "{url}/pix". Efí would only call a server that asks for
     * its client certificate; "x-skip-mtls-checking" turns that off, because the notifications
     * are authenticated by the secret token of the URL and their charges are always read back.
     */
    public function registerPixWebhook(string $pixKey, string $url): void
    {
        $this->request(self::API_PIX, 'PUT', '/v2/webhook/'.rawurlencode($pixKey), ['webhookUrl' => $url], headers: ['x-skip-mtls-checking' => 'true']);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $headers
     * @param  bool  $creates  the call creates a charge: it is sent again only when it never left (UNSENT_CURL_ERRORS)
     */
    public function request(string $api, string $method, string $path, array $payload = [], bool $retried = false, array $headers = [], bool $creates = false): Response
    {
        $url = ($api === self::API_PIX ? EfiSettings::pixUrl() : EfiSettings::chargesUrl()).$path;
        $request = $this->pending($api, $creates)->withHeaders($headers);
        $response = match ($method) {
            'GET' => $request->get($url, $payload),
            'POST' => $request->post($url, $payload),
            'PUT' => $request->put($url, $payload),
            'PATCH' => $request->patch($url, $payload),
            'DELETE' => $request->delete($url, $payload),
            default => throw new \InvalidArgumentException("Unsupported method {$method}"),
        };
        // An expired token: Efí refused the call without creating anything, so it goes again once.
        if ($response->status() === 401 && ! $retried) {
            $this->token($api, true);

            return $this->request($api, $method, $path, $payload, true, $headers, $creates);
        }
        if ($response->failed()) {
            throw EfiException::fromResponse("Efí {$method} {$path}", $response);
        }

        return $response;
    }

    /**
     * The request never reached Efí: the connection failed before anything was sent.
     */
    public static function neverSent(\Throwable $exception): bool
    {
        return $exception instanceof ConnectionException && in_array(self::curlError($exception), self::UNSENT_CURL_ERRORS, true);
    }

    /**
     * Whether Efí may have done what was asked although the call failed: the connection failed
     * (the answer may be what was lost), or Efí answered with an error of its own (5xx) or without
     * what was asked. A 4xx is a refusal: nothing was done.
     */
    public static function outcomeUnknown(\Throwable $exception): bool
    {
        return $exception instanceof ConnectionException
            || ($exception instanceof EfiException && (is_null($exception->status) || $exception->status >= 500));
    }

    /**
     * Efí refused the call (HTTP 4xx): nothing was created.
     */
    public static function refused(\Throwable $exception): bool
    {
        return $exception instanceof EfiException && ! is_null($exception->status) && $exception->status >= 400 && $exception->status < 500;
    }

    /**
     * cURL error of a failed connection, from the handler context of Guzzle or from the message
     * ("cURL error 7: Failed to connect...").
     */
    public static function curlError(\Throwable $exception): ?int
    {
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if (($cause instanceof GuzzleConnectException || $cause instanceof GuzzleRequestException) && is_numeric($cause->getHandlerContext()['errno'] ?? null)) {
                return (int) $cause->getHandlerContext()['errno'];
            }
            if (preg_match('/\bcURL error (\d+)\b/', $cause->getMessage(), $match)) {
                return (int) $match[1];
            }
        }

        return null;
    }

    private function pending(string $api, bool $creates = false): PendingRequest
    {
        $request = Http::acceptJson()
            ->asJson()
            ->withToken($this->token($api))
            ->timeout((int) config('platform.efi.timeout', 30))
            ->retry(2, 500, fn ($exception) => $exception instanceof ConnectionException && (! $creates || self::neverSent($exception)), throw: false);

        return $api === self::API_PIX ? $request->withOptions($this->tlsOptions()) : $request;
    }

    /**
     * @return array{cert: string, ssl_key: string}
     */
    private function tlsOptions(): array
    {
        return ['cert' => EfiSettings::certificatePath(), 'ssl_key' => EfiSettings::privateKeyPath()];
    }
}
