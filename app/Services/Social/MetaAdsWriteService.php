<?php
declare(strict_types=1);

namespace App\Services\Social;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class MetaAdsWriteService
{
    public function uploadImage(
        string $accessToken,
        string $adAccountId,
        string $bytes,
        string $filename,
        string $graphVersion,
    ): string {
        $response = $this->client($accessToken, $graphVersion)
            ->attach('filename', $bytes, $filename)
            ->post($this->edge($adAccountId, 'adimages'));

        if (! $response->successful()) {
            throw new RuntimeException(
                'Meta image upload failed'.$this->failure($response).'.',
            );
        }

        $images = $response->json('images', []);

        if (! is_array($images) || $images === []) {
            throw new RuntimeException(
                'Meta image upload returned no image hash.',
            );
        }

        foreach ($images as $row) {
            if (! is_array($row)) {
                continue;
            }

            $hash = trim((string) ($row['hash'] ?? ''));

            if ($hash !== '') {
                return $hash;
            }
        }

        throw new RuntimeException(
            'Meta image upload returned an unusable image hash.',
        );
    }

    /** @param array<string,mixed> $payload */
    public function createCampaign(
        string $accessToken,
        string $adAccountId,
        array $payload,
        string $graphVersion,
    ): string {
        return $this->createObject(
            $accessToken,
            $adAccountId,
            'campaigns',
            $payload,
            $graphVersion,
            'campaign',
        );
    }

    /** @param array<string,mixed> $payload */
    public function createAdSet(
        string $accessToken,
        string $adAccountId,
        array $payload,
        string $graphVersion,
    ): string {
        return $this->createObject(
            $accessToken,
            $adAccountId,
            'adsets',
            $payload,
            $graphVersion,
            'ad set',
        );
    }

    /** @param array<string,mixed> $payload */
    public function createCreative(
        string $accessToken,
        string $adAccountId,
        array $payload,
        string $graphVersion,
    ): string {
        return $this->createObject(
            $accessToken,
            $adAccountId,
            'adcreatives',
            $payload,
            $graphVersion,
            'creative',
        );
    }

    /** @param array<string,mixed> $payload */
    public function createAd(
        string $accessToken,
        string $adAccountId,
        array $payload,
        string $graphVersion,
    ): string {
        return $this->createObject(
            $accessToken,
            $adAccountId,
            'ads',
            $payload,
            $graphVersion,
            'ad',
        );
    }

    /** @return array<string,mixed> */
    public function insights(
        string $accessToken,
        string $adId,
        string $graphVersion,
        string $datePreset = 'maximum',
    ): array {
        $response = $this->client($accessToken, $graphVersion)
            ->get($this->url($adId.'/insights'), [
                'fields' => implode(',', [
                    'ad_id',
                    'date_start',
                    'date_stop',
                    'account_currency',
                    'spend',
                    'impressions',
                    'clicks',
                    'reach',
                    'frequency',
                    'actions',
                    'action_values',
                    'outbound_clicks',
                ]),
                'action_report_time' => 'conversion',
                'date_preset' => $datePreset,
                'time_increment' => 'all_days',
            ]);

        if (! $response->successful()) {
            throw new RuntimeException(
                'Meta ad insights sync failed'.$this->failure($response).'.',
            );
        }

        $data = $response->json('data', []);

        if (! is_array($data) || $data === []) {
            return [
                'ad_id' => $adId,
                'spend' => '0',
                'impressions' => '0',
                'clicks' => '0',
                'reach' => '0',
                'frequency' => null,
                'actions' => [],
                'action_values' => [],
                'outbound_clicks' => [],
            ];
        }

        $row = $data[0] ?? [];

        return is_array($row) ? $row : [];
    }

    public function activateObject(
        string $accessToken,
        string $objectId,
        string $graphVersion,
    ): void {
        $response = $this->client($accessToken, $graphVersion)
            ->asForm()
            ->post($this->url($objectId), [
                'status' => 'ACTIVE',
            ]);

        if (! $response->successful()) {
            throw new RuntimeException(
                'Meta activation failed'.$this->failure($response).'.',
            );
        }
    }

    public function pauseObject(
        string $accessToken,
        string $objectId,
        string $graphVersion,
    ): void {
        $response = $this->client($accessToken, $graphVersion)
            ->asForm()
            ->post($this->url($objectId), [
                'status' => 'PAUSED',
            ]);

        if (! $response->successful()) {
            throw new RuntimeException(
                'Emergency Meta pause failed'.$this->failure($response).'.',
            );
        }
    }

    /** @return array{status:?string,effective_status:?string} */
    public function status(
        string $accessToken,
        string $objectId,
        string $graphVersion,
    ): array {
        $response = $this->client($accessToken, $graphVersion)
            ->get($this->url($objectId), [
                'fields' => 'status,effective_status',
            ]);

        if (! $response->successful()) {
            throw new RuntimeException(
                'Meta object status verification failed'
                .$this->failure($response).'.',
            );
        }

        return [
            'status' => filled($response->json('status'))
                ? (string) $response->json('status')
                : null,
            'effective_status' => filled($response->json('effective_status'))
                ? (string) $response->json('effective_status')
                : null,
        ];
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function createObject(
        string $accessToken,
        string $adAccountId,
        string $edge,
        array $payload,
        string $graphVersion,
        string $label,
    ): string {
        $this->assertPausedWhenApplicable($payload, $label);

        $response = $this->client($accessToken, $graphVersion)
            ->asForm()
            ->post(
                $this->edge($adAccountId, $edge),
                $this->formPayload($payload),
            );

        if (! $response->successful()) {
            throw new RuntimeException(
                'Meta '.$label.' creation failed'
                .$this->failure($response).'.',
            );
        }

        $id = trim((string) $response->json('id'));

        if ($id === '') {
            throw new RuntimeException(
                'Meta '.$label.' creation returned no object id.',
            );
        }

        return $id;
    }

    /** @param array<string,mixed> $payload */
    private function formPayload(array $payload): array
    {
        $form = [];

        foreach ($payload as $key => $value) {
            if (is_array($value) || is_object($value)) {
                $form[$key] = json_encode(
                    $value,
                    JSON_THROW_ON_ERROR
                    | JSON_UNESCAPED_UNICODE
                    | JSON_UNESCAPED_SLASHES,
                );

                continue;
            }

            if (is_bool($value)) {
                $form[$key] = $value ? 'true' : 'false';
                continue;
            }

            if ($value !== null) {
                $form[$key] = (string) $value;
            }
        }

        return $form;
    }

    /** @param array<string,mixed> $payload */
    private function assertPausedWhenApplicable(
        array $payload,
        string $label,
    ): void {
        if ($label === 'creative') {
            return;
        }

        if (($payload['status'] ?? null) !== 'PAUSED') {
            throw new RuntimeException(
                'Refusing Meta '.$label
                .' creation because status is not PAUSED.',
            );
        }
    }

    private function edge(string $adAccountId, string $edge): string
    {
        $normalized = str_starts_with($adAccountId, 'act_')
            ? $adAccountId
            : 'act_'.$adAccountId;

        return $this->url($normalized.'/'.ltrim($edge, '/'));
    }

    private function url(string $path): string
    {
        return '/'.ltrim($path, '/');
    }

    private function client(
        string $accessToken,
        string $graphVersion,
    ): PendingRequest {
        $base = rtrim(
            (string) config(
                'social.meta_ads.graph_base_url',
                'https://graph.facebook.com',
            ),
            '/',
        );
        $version = trim($graphVersion, '/');

        return Http::withToken($accessToken)
            ->acceptJson()
            ->connectTimeout(10)
            ->timeout(90)
            ->retry(1, 500, throw: false)
            ->baseUrl($base.'/'.$version);
    }

    private function failure(Response $response): string
    {
        $parts = array_values(array_filter([
            $response->json('error.code'),
            $response->json('error.error_subcode'),
            is_string($response->json('error.message'))
                ? mb_substr((string) $response->json('error.message'), 0, 500)
                : null,
            is_string($response->json('error.error_user_title'))
                ? mb_substr((string) $response->json('error.error_user_title'), 0, 250)
                : null,
            is_string($response->json('error.error_user_msg'))
                ? mb_substr((string) $response->json('error.error_user_msg'), 0, 500)
                : null,
        ], static fn ($value): bool =>
            is_string($value) || is_int($value)
        ));

        return ' (HTTP '.$response->status()
            .($parts !== []
                ? ' / '.implode(' / ', array_map('strval', $parts))
                : '')
            .')';
    }
}
