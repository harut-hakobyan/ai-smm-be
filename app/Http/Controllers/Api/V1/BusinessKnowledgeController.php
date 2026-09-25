<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BusinessKnowledgeItem;
use App\Models\Tenant;
use App\Services\Social\ImportWebsiteKnowledgeCandidates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class BusinessKnowledgeController extends Controller
{
    public function index(Tenant $tenant): JsonResponse
    {
        $items = BusinessKnowledgeItem::query()
            ->where('tenant_id', $tenant->id)
            ->orderByDesc('active')
            ->orderBy('kind')
            ->orderByDesc('verified_at')
            ->orderByDesc('id')
            ->get();

        $profile = $tenant->businessProfile()->first();

        return response()->json([
            'data' => [
                'items' => $items->map(fn (BusinessKnowledgeItem $item): array => $this->serialize($item)),
                'kinds' => BusinessKnowledgeItem::KINDS,
                'website' => $profile?->website,
            ],
        ]);
    }

    public function importWebsite(
        Request $request,
        Tenant $tenant,
        ImportWebsiteKnowledgeCandidates $importer,
    ): JsonResponse {
        $this->authorizeWrite($request, $tenant);

        try {
            $result = $importer->import($tenant, $request->user());
        } catch (\Throwable $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        }

        return response()->json(['data' => $result]);
    }

    public function store(Request $request, Tenant $tenant): JsonResponse
    {
        $this->authorizeWrite($request, $tenant);

        $validated = $request->validate($this->rules());

        $item = BusinessKnowledgeItem::query()->create([
            'tenant_id' => $tenant->id,
            'kind' => $validated['kind'],
            'title' => trim((string) $validated['title']),
            'content' => trim((string) $validated['content']),
            'language' => $this->nullable($validated['language'] ?? null),
            'metadata' => $validated['metadata'] ?? null,
            'source_type' => 'manual',
            'source_url' => $this->nullable($validated['source_url'] ?? null),
            'active' => (bool) ($validated['active'] ?? true),
            'verified_at' => now(),
            'created_by_user_id' => $request->user()->id,
            'updated_by_user_id' => $request->user()->id,
        ]);

        return response()->json(['data' => $this->serialize($item)], 201);
    }

    public function update(
        Request $request,
        Tenant $tenant,
        BusinessKnowledgeItem $knowledgeItem,
    ): JsonResponse {
        $this->authorizeWrite($request, $tenant);
        abort_unless((int) $knowledgeItem->tenant_id === (int) $tenant->id, 404);

        $validated = $request->validate($this->rules(true));

        $updates = [];
        foreach (['kind', 'title', 'content', 'language', 'metadata', 'source_url', 'active'] as $field) {
            if (array_key_exists($field, $validated)) {
                $updates[$field] = in_array($field, ['title', 'content'], true)
                    ? trim((string) $validated[$field])
                    : (in_array($field, ['language', 'source_url'], true)
                        ? $this->nullable($validated[$field])
                        : $validated[$field]);
            }
        }

        $updates['updated_by_user_id'] = $request->user()->id;
        $updates['verified_at'] = now();

        $knowledgeItem->forceFill($updates)->save();

        return response()->json(['data' => $this->serialize($knowledgeItem->refresh())]);
    }

    public function destroy(
        Request $request,
        Tenant $tenant,
        BusinessKnowledgeItem $knowledgeItem,
    ): JsonResponse {
        $this->authorizeWrite($request, $tenant);
        abort_unless((int) $knowledgeItem->tenant_id === (int) $tenant->id, 404);

        $knowledgeItem->delete();

        return response()->json(['deleted' => true]);
    }

    /** @return array<string,mixed> */
    private function rules(bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return [
            'kind' => [$required, 'string', Rule::in(BusinessKnowledgeItem::KINDS)],
            'title' => [$required, 'string', 'max:191'],
            'content' => [$required, 'string', 'max:5000'],
            'language' => ['sometimes', 'nullable', 'string', 'max:16'],
            'metadata' => ['sometimes', 'nullable', 'array'],
            'source_url' => ['sometimes', 'nullable', 'url:http,https', 'max:1000'],
            'active' => ['sometimes', 'boolean'],
        ];
    }

    private function authorizeWrite(Request $request, Tenant $tenant): void
    {
        $membership = $request->user()
            ->tenants()
            ->whereKey($tenant->id)
            ->first();

        abort_unless(
            in_array($membership?->pivot?->role, ['owner', 'admin'], true),
            403,
        );
    }

    /** @return array<string,mixed> */
    private function serialize(BusinessKnowledgeItem $item): array
    {
        return [
            'id' => $item->id,
            'kind' => $item->kind,
            'title' => $item->title,
            'content' => $item->content,
            'language' => $item->language,
            'metadata' => $item->metadata,
            'source_type' => $item->source_type,
            'source_url' => $item->source_url,
            'active' => $item->active,
            'verified_at' => $item->verified_at?->toIso8601String(),
            'created_at' => $item->created_at?->toIso8601String(),
            'updated_at' => $item->updated_at?->toIso8601String(),
        ];
    }

    private function nullable(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== ''
            ? trim($value)
            : null;
    }
}
