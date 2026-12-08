<?php

namespace App\Services\Evolution;

use App\Models\Instance;
use App\Services\Evolution\Data\QrCode;
use App\Services\Evolution\Exceptions\EvolutionConnectionException;
use App\Services\Evolution\Exceptions\EvolutionException;
use App\Services\Evolution\Exceptions\EvolutionLicenseRequiredException;
use App\Services\Evolution\Exceptions\EvolutionNotFoundException;
use App\Services\Evolution\Exceptions\EvolutionRequestException;
use App\Services\Evolution\Exceptions\EvolutionUnauthorizedException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;

/**
 * The only place in the code base that talks HTTP to the Evolution API.
 *
 * - The global key is used only to create, list and delete instances.
 * - Everything else authenticates with the instance's own token.
 * - Only idempotent calls are retried; sends are never retried here.
 *
 * Endpoints and payloads were checked against Evolution v2.3.8; see
 * docs/evolution-notes.md.
 */
class EvolutionClient
{
    /**
     * @param  array{base_url: string, api_key: ?string, timeout: int, connect_timeout: int, retries: int, integration: string, webhook_events: list<string>}  $config
     */
    public function __construct(
        private readonly HttpFactory $http,
        private readonly array $config,
    ) {}

    // ---------------------------------------------------------------------
    // Global key operations
    // ---------------------------------------------------------------------

    /**
     * Creates a Baileys instance with a token we generated ourselves.
     *
     * @return array<string, mixed>
     */
    public function createInstance(string $name, string $token): array
    {
        return $this->send('POST', '/instance/create', $this->globalKey(), [
            'instanceName' => $name,
            'token' => $token,
            'integration' => $this->config['integration'],
            'qrcode' => false,
            'groupsIgnore' => true,
            'rejectCall' => false,
            'alwaysOnline' => false,
            'readMessages' => false,
            'readStatus' => false,
            'syncFullHistory' => false,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function fetchInstances(?string $name = null): array
    {
        $query = $name !== null ? '?instanceName='.rawurlencode($name) : '';

        return array_values($this->send('GET', '/instance/fetchInstances'.$query, $this->globalKey(), idempotent: true));
    }

    /**
     * Deletes the instance on the gateway. Already missing counts as success.
     */
    public function deleteInstance(string $name): void
    {
        try {
            $this->send('DELETE', '/instance/delete/'.rawurlencode($name), $this->globalKey(), idempotent: true);
        } catch (EvolutionNotFoundException) {
            // Already gone.
        }
    }

    // ---------------------------------------------------------------------
    // Instance token operations
    // ---------------------------------------------------------------------

    public function setWebhook(Instance $instance, string $url): void
    {
        $this->forInstance('POST', 'webhook/set', $instance, [
            'webhook' => [
                'enabled' => true,
                'url' => $url,
                'byEvents' => false,
                'base64' => false,
                'events' => $this->config['webhook_events'],
            ],
        ], idempotent: true);
    }

    /**
     * @return array<string, mixed>
     */
    public function findWebhook(Instance $instance): array
    {
        return $this->forInstance('GET', 'webhook/find', $instance, idempotent: true);
    }

    public function setSettings(Instance $instance): void
    {
        $this->forInstance('POST', 'settings/set', $instance, [
            'rejectCall' => false,
            'msgCall' => '',
            'groupsIgnore' => true,
            'alwaysOnline' => false,
            'readMessages' => false,
            'readStatus' => false,
            'syncFullHistory' => false,
        ], idempotent: true);
    }

    /**
     * Starts (or continues) pairing and returns the current QR code.
     */
    public function connect(Instance $instance): QrCode
    {
        return QrCode::fromArray($this->forInstance('GET', 'instance/connect', $instance, idempotent: true));
    }

    /**
     * @return string open|connecting|close|refused
     */
    public function connectionState(Instance $instance): string
    {
        $response = $this->forInstance('GET', 'instance/connectionState', $instance, idempotent: true);

        return (string) ($response['instance']['state'] ?? $response['state'] ?? 'close');
    }

    public function restart(Instance $instance): void
    {
        $this->forInstance('POST', 'instance/restart', $instance);
    }

    /**
     * Ends the WhatsApp session. "Not connected" counts as success.
     */
    public function logout(Instance $instance): void
    {
        try {
            $this->forInstance('DELETE', 'instance/logout', $instance);
        } catch (EvolutionRequestException $e) {
            if ($e->status !== 400 && ! $e instanceof EvolutionNotFoundException) {
                throw $e;
            }
        }
    }

    /**
     * One entry per number, normalized from the gateway's OnWhatsAppDto.
     *
     * @param  list<string>  $numbers
     * @return list<array{jid: string|null, exists: bool, number: string|null, name: string|null, lid: string|null}>
     */
    public function whatsappNumbers(Instance $instance, array $numbers): array
    {
        $response = $this->forInstance('POST', 'chat/whatsappNumbers', $instance, ['numbers' => $numbers], idempotent: true);
        $string = fn (mixed $value): ?string => is_string($value) && $value !== '' ? $value : null;

        return array_values(array_map(fn ($item) => [
            'jid' => $string(is_array($item) ? ($item['jid'] ?? null) : null),
            'exists' => is_array($item) && ($item['exists'] ?? false) === true,
            'number' => $string(is_array($item) ? ($item['number'] ?? null) : null),
            'name' => $string(is_array($item) ? ($item['name'] ?? null) : null),
            'lid' => $string(is_array($item) ? ($item['lid'] ?? null) : null),
        ], $response));
    }

    /**
     * @param  array<string, mixed>|null  $quoted  {key: {...}, message: {...}}
     * @return array<string, mixed> prepared message (key.id is the WhatsApp message id)
     */
    public function sendText(Instance $instance, string $number, string $text, ?array $quoted = null): array
    {
        return $this->forInstance('POST', 'message/sendText', $instance, array_filter([
            'number' => $number,
            'text' => $text,
            'quoted' => $quoted,
        ], fn ($v) => $v !== null));
    }

    /**
     * @param  string  $mediaType  image|video|document
     * @param  string  $media  base64 (no data: prefix) or URL
     * @param  array<string, mixed>|null  $quoted
     * @return array<string, mixed>
     */
    public function sendMedia(Instance $instance, string $number, string $mediaType, string $media, string $mimeType, ?string $fileName = null, ?string $caption = null, ?array $quoted = null): array
    {
        return $this->forInstance('POST', 'message/sendMedia', $instance, array_filter([
            'number' => $number,
            'mediatype' => $mediaType,
            'mimetype' => $mimeType,
            'media' => $media,
            'fileName' => $fileName,
            'caption' => $caption,
            'quoted' => $quoted,
        ], fn ($v) => $v !== null && $v !== ''));
    }

    /**
     * Sends an audio file as a regular audio message.
     *
     * @param  array<string, mixed>|null  $quoted
     * @return array<string, mixed>
     */
    public function sendAudio(Instance $instance, string $number, string $audio, ?array $quoted = null): array
    {
        return $this->forInstance('POST', 'message/sendWhatsAppAudio', $instance, array_filter([
            'number' => $number,
            'audio' => $audio,
            'quoted' => $quoted,
        ], fn ($v) => $v !== null));
    }

    /**
     * @param  list<array{remoteJid: string, fromMe: bool, id: string}>  $keys
     */
    public function markAsRead(Instance $instance, array $keys): void
    {
        if ($keys === []) {
            return;
        }

        $this->forInstance('POST', 'chat/markMessageAsRead', $instance, ['readMessages' => $keys], idempotent: true);
    }

    /**
     * @param  array<string, mixed>  $message  raw message (key + message) as received by webhook
     * @return array{base64: string, mimetype?: string|null, fileName?: string|null, mediaType?: string|null}
     */
    public function getBase64FromMediaMessage(Instance $instance, array $message): array
    {
        $response = $this->forInstance('POST', 'chat/getBase64FromMediaMessage', $instance, [
            'message' => $message,
            'convertToMp4' => false,
        ], idempotent: true, timeout: max(60, $this->config['timeout']));

        if (! isset($response['base64']) || ! is_string($response['base64'])) {
            throw new EvolutionRequestException('Media download returned no content.', 200, $this->redact($response));
        }

        return $response;
    }

    public function fetchProfilePictureUrl(Instance $instance, string $number): ?string
    {
        $response = $this->forInstance('POST', 'chat/fetchProfilePictureUrl', $instance, ['number' => $number], idempotent: true);

        $url = $response['profilePictureUrl'] ?? null;

        return is_string($url) && $url !== '' ? $url : null;
    }

    // ---------------------------------------------------------------------
    // Plumbing
    // ---------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $body
     * @return array<mixed>
     */
    private function forInstance(string $method, string $path, Instance $instance, array $body = [], bool $idempotent = false, ?int $timeout = null): array
    {
        return $this->send($method, '/'.$path.'/'.rawurlencode($instance->evolution_name), $instance->token, $body, $idempotent, $timeout);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<mixed>
     */
    private function send(string $method, string $path, string $apiKey, array $body = [], bool $idempotent = false, ?int $timeout = null): array
    {
        try {
            $response = $this->request($apiKey, $idempotent, $timeout)->send($method, $path, $body === [] ? [] : ['json' => $body]);
        } catch (ConnectionException $e) {
            throw new EvolutionConnectionException('Evolution API unreachable: '.$e->getMessage(), previous: $e);
        } catch (RequestException $e) {
            $response = $e->response;
        }

        if ($response->failed()) {
            throw $this->toException($response, $method, $path);
        }

        $json = $response->json();

        return is_array($json) ? $json : [];
    }

    private function request(string $apiKey, bool $idempotent, ?int $timeout): PendingRequest
    {
        $request = $this->http
            ->baseUrl($this->config['base_url'])
            ->withHeaders(['apikey' => $apiKey])
            ->acceptJson()
            ->asJson()
            ->connectTimeout($this->config['connect_timeout'])
            ->timeout($timeout ?? $this->config['timeout']);

        if ($idempotent && $this->config['retries'] > 0) {
            $request->retry(
                $this->config['retries'] + 1,
                fn (int $attempt) => $attempt * 300,
                fn (\Throwable $e) => $e instanceof ConnectionException
                    || ($e instanceof RequestException && $e->response->serverError() && ! $this->isLicenseError($e->response)),
                throw: false,
            );
        }

        return $request;
    }

    private function toException(Response $response, string $method, string $path): EvolutionException
    {
        $status = $response->status();
        $json = $response->json();
        $body = is_array($json) ? $this->redact($json) : null;
        // Never put tokens in messages: the path only has the opaque instance name.
        $message = sprintf('Evolution API %s %s failed with HTTP %d: %s', $method, strtok($path, '?'), $status, $this->summarize($body, $response->body()));

        return match (true) {
            $this->isLicenseError($response) => new EvolutionLicenseRequiredException($message, $status, $body),
            $status === 404 => new EvolutionNotFoundException($message, $status, $body),
            $status === 401, $status === 403 => new EvolutionUnauthorizedException($message, $status, $body),
            default => new EvolutionRequestException($message, $status, $body),
        };
    }

    private function isLicenseError(Response $response): bool
    {
        return $response->status() === 503 && str_contains($response->body(), 'LICENSE_REQUIRED');
    }

    /**
     * @param  array<mixed>|null  $body
     */
    private function summarize(?array $body, string $raw): string
    {
        $message = $body['response']['message'] ?? $body['message'] ?? $body['error'] ?? null;

        if (is_array($message)) {
            $message = implode('; ', array_map(fn ($m) => is_scalar($m) ? (string) $m : json_encode($m), $message));
        }

        return mb_substr(is_string($message) ? $message : $raw, 0, 300);
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    private function redact(array $data): array
    {
        array_walk_recursive($data, function (&$value, $key) {
            if (in_array($key, ['apikey', 'token', 'hash', 'base64'], true)) {
                $value = '[redacted]';
            }
        });

        return $data;
    }

    private function globalKey(): string
    {
        return (string) ($this->config['api_key'] ?: throw new EvolutionException('EVOLUTION_API_KEY is not configured.'));
    }
}
