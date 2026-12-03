<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Read-only client for the Asana REST API, authenticated with a personal access token.
 */
class AsanaClient
{
    public const BASE_URL = 'https://app.asana.com/api/1.0';

    public function __construct(private readonly string $accessToken) {}

    public static function fromConfig(): self
    {
        $token = (string) config('services.asana.token');

        if ($token === '') {
            throw new RuntimeException('Set ASANA_ACCESS_TOKEN in .env to a personal access token from https://app.asana.com/0/my-apps.');
        }

        return new self($token);
    }

    /**
     * Fetch one resource.
     *
     * @param  array<string, scalar>  $query
     * @return array<string, mixed>
     */
    public function get(string $path, array $query = []): array
    {
        return $this->request()->get($path, $query)->throw()->json('data') ?? [];
    }

    /**
     * Fetch every page of a collection.
     *
     * @param  array<string, scalar>  $query
     * @return list<array<string, mixed>>
     */
    public function all(string $path, array $query = []): array
    {
        $items = [];
        $offset = null;

        do {
            $response = $this->request()
                ->get($path, [...$query, 'limit' => 100, ...($offset ? ['offset' => $offset] : [])])
                ->throw();

            array_push($items, ...($response->json('data') ?? []));
            $offset = $response->json('next_page.offset');
        } while ($offset);

        return $items;
    }

    /**
     * Download a file from a pre-signed attachment URL. The Asana token is not sent to the file host.
     */
    public function download(string $url): string
    {
        return Http::timeout(120)->retry(3, 1000)->get($url)->throw()->body();
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl(self::BASE_URL)
            ->withToken($this->accessToken)
            ->acceptJson()
            ->timeout(60)
            ->retry(
                5,
                fn (int $attempt, Throwable $exception): int => $exception instanceof RequestException && $exception->response->header('Retry-After') !== ''
                    ? (int) $exception->response->header('Retry-After') * 1000
                    : $attempt * 1000,
                fn (Throwable $exception): bool => $exception instanceof RequestException && in_array($exception->response->status(), [429, 500, 502, 503, 504], true),
            );
    }
}
