<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Publishes lightweight invalidation events directly to the notification Redis
 * Pub/Sub channel (`cms:domain-events`) with HTTP fallback so all connected
 * browser tabs refresh via the single SSE stream without extra HTTP polling.
 */
class RealtimeEventPublisher
{
    public const DOMAIN_CHANNEL = 'cms:domain-events';

    public function publish(
        string $resource,
        string $action,
        string|int|null $entityId = null,
        string|int|null $contractId = null,
        ?int $actorId = null,
    ): bool {
        $envelope = [
            'resource'    => $resource,
            'action'      => $action,
            'entity_id'   => $entityId,
            'contract_id' => $contractId,
            'actor_id'    => $actorId,
            'timestamp'   => now()->toISOString(),
            'seq'         => microtime(true),
        ];

        if (app()->environment('testing')) {
            return false;
        }

        if ($this->publishViaRedis($envelope)) {
            return true;
        }

        return $this->publishViaHttpFallback($envelope);
    }

    /**
     * @param array<string, mixed> $envelope
     */
    private function publishViaRedis(array $envelope): bool
    {
        $host = (string) env('REDIS_HOST', config('database.redis.default.host', 'redis'));
        $port = (int) env('REDIS_PORT', config('database.redis.default.port', 6379));
        $password = env('REDIS_PASSWORD', config('database.redis.default.password'));
        $password = is_string($password) && $password !== '' && $password !== 'null' ? $password : null;

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(sprintf('tcp://%s:%d', $host, $port), $errno, $errstr, 0.8);
        if (!is_resource($socket)) {
            return false;
        }

        try {
            stream_set_timeout($socket, 1);

            if ($password !== null) {
                $this->writeCommand($socket, ['AUTH', $password]);
                if (fgets($socket) === false) {
                    return false;
                }
            }

            $json = json_encode($envelope, JSON_THROW_ON_ERROR);
            $this->writeCommand($socket, ['PUBLISH', self::DOMAIN_CHANNEL, $json]);
            fgets($socket);

            return true;
        } catch (Throwable $e) {
            Log::debug('RealtimeEventPublisher: Redis publish skipped', ['error' => $e->getMessage()]);
            return false;
        } finally {
            @fclose($socket);
        }
    }

    /**
     * @param array<string, mixed> $envelope
     */
    private function publishViaHttpFallback(array $envelope): bool
    {
        try {
            $baseUrl = rtrim((string) (config('services.notifications.url') ?: env('NOTIFICATION_SERVICE_URL', 'http://notification:8000/api')), '/');
            $secret = (string) (config('services.internal.secret') ?: env('INTERNAL_SERVICE_SECRET', ''));

            $res = Http::connectTimeout(1)->timeout(2)->withHeaders([
                'Accept'            => 'application/json',
                'X-Internal-Secret' => $secret,
            ])->post("{$baseUrl}/internal/domain-events", $envelope);

            return $res->successful();
        } catch (Throwable $e) {
            Log::debug('RealtimeEventPublisher: HTTP fallback skipped', ['error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * @param resource     $socket
     * @param list<string> $args
     */
    private function writeCommand($socket, array $args): void
    {
        $buffer = '*' . count($args) . "\r\n";
        foreach ($args as $arg) {
            $buffer .= '$' . strlen($arg) . "\r\n" . $arg . "\r\n";
        }
        fwrite($socket, $buffer);
    }
}
