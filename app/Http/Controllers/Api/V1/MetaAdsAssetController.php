<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\MetaAdsConnection;
use App\Models\Tenant;
use App\Services\Social\MetaAdsOAuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

final class MetaAdsAssetController extends Controller
{
    public function __construct(
        private readonly MetaAdsOAuthService $metaAds,
    ) {}

    public function refresh(
        Request $request,
        Tenant $tenant,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);

        $connection = $this->connection($tenant);

        abort_unless(
            filled($connection->selected_ad_account_id),
            422,
            'Select a Meta ad account before discovering Pages and Pixels.',
        );

        try {
            $result = $this->metaAds->discoverExecutionAssets(
                $connection->access_token,
                $connection->selected_ad_account_id,
            );

            $pages = is_array($result['pages'] ?? null)
                ? $result['pages']
                : [];
            $pixels = is_array($result['pixels'] ?? null)
                ? $result['pixels']
                : [];

            $selectedPage = $this->preserveSelectedPage(
                $connection,
                $pages,
            );
            if (! $selectedPage) {
                $advertisable = collect($pages)
                    ->where('can_advertise', true)
                    ->values();

                if ($advertisable->count() === 1) {
                    $selectedPage = $advertisable->first();
                }
            }

            $selectedPixel = $this->preserveSelectedPixel(
                $connection,
                $pixels,
            );
            if (! $selectedPixel && count($pixels) === 1) {
                $selectedPixel = $pixels[0];
            }

            $assetCapabilities = $this->assetCapabilities(
                $result,
                $selectedPage,
                $selectedPixel,
            );

            $diagnostics = is_array($connection->diagnostics)
                ? $connection->diagnostics
                : [];
            $diagnostics['execution_assets'] = $result['diagnostics'] ?? [];

            $instagram = is_array($selectedPage['instagram_actor'] ?? null)
                ? $selectedPage['instagram_actor']
                : null;

            $connection->forceFill([
                'available_pages' => $pages,
                'selected_page_id' => $selectedPage['id'] ?? null,
                'selected_page_name' => $selectedPage['name'] ?? null,
                'selected_instagram_actor_id' => $instagram['id'] ?? null,
                'selected_instagram_username' => $instagram['username'] ?? null,
                'available_pixels' => $pixels,
                'selected_pixel_id' => $selectedPixel['id'] ?? null,
                'selected_pixel_name' => $selectedPixel['name'] ?? null,
                'asset_capabilities' => $assetCapabilities,
                'diagnostics' => $diagnostics,
                'assets_last_verified_at' => now(),
                'last_error' => null,
            ])->save();

            return response()->json([
                'data' => $this->assetState($connection->refresh()),
            ]);
        } catch (Throwable $exception) {
            report($exception);

            $connection->forceFill([
                'last_error' => Str::limit(
                    $exception->getMessage(),
                    4000,
                    '',
                ),
                'assets_last_verified_at' => now(),
            ])->save();

            return response()->json([
                'data' => $this->assetState($connection->refresh()),
            ], 422);
        }
    }

    public function selectPage(
        Request $request,
        Tenant $tenant,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);

        $validated = $request->validate([
            'page_id' => ['required', 'string', 'max:64'],
        ]);

        $connection = $this->connection($tenant);

        $page = collect($connection->available_pages ?? [])
            ->first(static fn ($row): bool =>
                is_array($row)
                && (string) ($row['id'] ?? '') === (string) $validated['page_id']
                && ($row['can_advertise'] ?? false) === true
            );

        abort_unless(
            is_array($page),
            422,
            'Select a verified Page that is available for advertising.',
        );

        $instagram = is_array($page['instagram_actor'] ?? null)
            ? $page['instagram_actor']
            : null;

        $connection->forceFill([
            'selected_page_id' => $page['id'],
            'selected_page_name' => $page['name'] ?? null,
            'selected_instagram_actor_id' => $instagram['id'] ?? null,
            'selected_instagram_username' => $instagram['username'] ?? null,
            'asset_capabilities' => $this->selectionCapabilities(
                $connection,
                page: $page,
            ),
            'last_error' => null,
        ])->save();

        return response()->json([
            'data' => $this->assetState($connection->refresh()),
        ]);
    }

    public function selectPixel(
        Request $request,
        Tenant $tenant,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);

        $validated = $request->validate([
            'pixel_id' => ['required', 'string', 'max:64'],
        ]);

        $connection = $this->connection($tenant);

        $pixel = collect($connection->available_pixels ?? [])
            ->first(static fn ($row): bool =>
                is_array($row)
                && (string) ($row['id'] ?? '') === (string) $validated['pixel_id']
            );

        abort_unless(
            is_array($pixel),
            422,
            'Select a verified Pixel available to the selected ad account.',
        );

        $connection->forceFill([
            'selected_pixel_id' => $pixel['id'],
            'selected_pixel_name' => $pixel['name'] ?? null,
            'asset_capabilities' => $this->selectionCapabilities(
                $connection,
                pixel: $pixel,
            ),
            'last_error' => null,
        ])->save();

        return response()->json([
            'data' => $this->assetState($connection->refresh()),
        ]);
    }

    private function connection(Tenant $tenant): MetaAdsConnection
    {
        $connection = MetaAdsConnection::query()
            ->where('tenant_id', $tenant->id)
            ->firstOrFail();

        abort_unless(
            is_string($connection->access_token)
                && trim($connection->access_token) !== '',
            422,
            'Meta Ads connection has no usable access token.',
        );

        return $connection;
    }

    /** @return array<string,mixed>|null */
    private function preserveSelectedPage(
        MetaAdsConnection $connection,
        array $pages,
    ): ?array {
        if (! filled($connection->selected_page_id)) {
            return null;
        }

        $page = collect($pages)->first(
            fn ($row): bool =>
                is_array($row)
                && (string) ($row['id'] ?? '')
                    === (string) $connection->selected_page_id
                && ($row['can_advertise'] ?? false) === true,
        );

        return is_array($page) ? $page : null;
    }

    /** @return array<string,mixed>|null */
    private function preserveSelectedPixel(
        MetaAdsConnection $connection,
        array $pixels,
    ): ?array {
        if (! filled($connection->selected_pixel_id)) {
            return null;
        }

        $pixel = collect($pixels)->first(
            fn ($row): bool =>
                is_array($row)
                && (string) ($row['id'] ?? '')
                    === (string) $connection->selected_pixel_id,
        );

        return is_array($pixel) ? $pixel : null;
    }

    /** @return array<string,bool> */
    private function assetCapabilities(
        array $result,
        ?array $page,
        ?array $pixel,
    ): array {
        $base = is_array($result['capabilities'] ?? null)
            ? $result['capabilities']
            : [];

        return [
            ...$base,
            'page_actor_ready' => is_array($page),
            'instagram_actor_ready' => is_array($page)
                && filled($page['instagram_actor']['id'] ?? null),
            'pixel_ready' => is_array($pixel),
            'planning_only' => true,
            'execution_allowed' => false,
        ];
    }

    /** @return array<string,bool> */
    private function selectionCapabilities(
        MetaAdsConnection $connection,
        ?array $page = null,
        ?array $pixel = null,
    ): array {
        $base = is_array($connection->asset_capabilities)
            ? $connection->asset_capabilities
            : [];

        $selectedPage = $page;

        if (! $selectedPage && filled($connection->selected_page_id)) {
            $selectedPage = collect($connection->available_pages ?? [])
                ->first(fn ($row): bool =>
                    is_array($row)
                    && (string) ($row['id'] ?? '')
                        === (string) $connection->selected_page_id
                );
        }

        $selectedPixel = $pixel;

        if (! $selectedPixel && filled($connection->selected_pixel_id)) {
            $selectedPixel = collect($connection->available_pixels ?? [])
                ->first(fn ($row): bool =>
                    is_array($row)
                    && (string) ($row['id'] ?? '')
                        === (string) $connection->selected_pixel_id
                );
        }

        return [
            ...$base,
            'page_actor_ready' => is_array($selectedPage),
            'instagram_actor_ready' => is_array($selectedPage)
                && filled($selectedPage['instagram_actor']['id'] ?? null),
            'pixel_ready' => is_array($selectedPixel),
            'planning_only' => true,
            'execution_allowed' => false,
        ];
    }

    /** @return array<string,mixed> */
    private function assetState(MetaAdsConnection $connection): array
    {
        return [
            'available_pages' => $connection->available_pages ?? [],
            'selected_page' => $connection->selected_page_id ? [
                'id' => $connection->selected_page_id,
                'name' => $connection->selected_page_name,
                'instagram_actor' => $connection->selected_instagram_actor_id ? [
                    'id' => $connection->selected_instagram_actor_id,
                    'username' => $connection->selected_instagram_username,
                ] : null,
            ] : null,
            'available_pixels' => $connection->available_pixels ?? [],
            'selected_pixel' => $connection->selected_pixel_id ? [
                'id' => $connection->selected_pixel_id,
                'name' => $connection->selected_pixel_name,
            ] : null,
            'capabilities' => [
                ...($connection->asset_capabilities ?? []),
                'planning_only' => true,
                'execution_allowed' => false,
            ],
            'assets_last_verified_at' => $connection->assets_last_verified_at?->toIso8601String(),
            'diagnostics' => $connection->diagnostics['execution_assets'] ?? [],
            'last_error' => $connection->last_error,
        ];
    }

    private function ensureCanManage(
        Request $request,
        Tenant $tenant,
    ): void {
        $membership = $request->user()
            ->tenants()
            ->whereKey($tenant->id)
            ->first();

        abort_unless(
            in_array($membership?->pivot?->role, ['owner', 'admin'], true),
            403,
        );
    }
}
