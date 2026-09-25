<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DataDeletionRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class DataDeletionRequestController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['nullable', 'email:rfc', 'max:254', 'required_without:instagram_username'],
            'instagram_username' => [
                'nullable',
                'string',
                'max:80',
                'required_without:email',
                'regex:/^[A-Za-z0-9._]+$/',
            ],
            'details' => ['nullable', 'string', 'max:1200'],
        ]);

        $row = DataDeletionRequest::query()->create([
            'public_id' => (string) Str::uuid(),
            'email' => isset($validated['email'])
                ? mb_strtolower(trim((string) $validated['email']))
                : null,
            'instagram_username' => isset($validated['instagram_username'])
                ? ltrim(trim((string) $validated['instagram_username']), '@')
                : null,
            'details' => isset($validated['details'])
                ? trim((string) $validated['details'])
                : null,
            'status' => 'pending',
            'source_ip_hash' => $request->ip()
                ? hash_hmac('sha256', (string) $request->ip(), (string) config('app.key'))
                : null,
            'submitted_at' => now(),
        ]);

        return response()->json([
            'data' => [
                'reference_id' => $row->public_id,
                'status' => $row->status,
                'submitted_at' => $row->submitted_at?->toIso8601String(),
            ],
        ], 201);
    }
}
