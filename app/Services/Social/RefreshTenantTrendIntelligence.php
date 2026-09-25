<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\BusinessKnowledgeItem;
use App\Models\SocialTrendSignal;
use App\Models\Tenant;
use App\Services\OpenAI\OpenAiStructuredResponsesClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use SimpleXMLElement;

final class RefreshTenantTrendIntelligence
{
    public function __construct(
        private readonly OpenAiStructuredResponsesClient $openai,
    ) {}

    /** @return array<string,mixed> */
    public function refresh(Tenant $tenant, int $lookbackDays = 14): array
    {
        $lookbackDays = max(3, min(30, $lookbackDays));

        $profile = $tenant->businessProfile()->first();
        if (! $profile) {
            return ['status' => 'no_business_profile', 'signals' => 0, 'evidence_items' => 0];
        }

        $knowledge = BusinessKnowledgeItem::query()
            ->where('tenant_id', $tenant->id)
            ->where('active', true)
            ->whereNotNull('verified_at')
            ->whereIn('kind', ['service', 'product', 'fact', 'faq'])
            ->latest('verified_at')
            ->limit(40)
            ->get();

        $queries = $this->queries(
            (string) $profile->business_name,
            (string) $profile->industry,
            (string) $profile->city,
            $knowledge->pluck('title')->filter()->all(),
        );

        if ($queries === []) {
            return ['status' => 'no_queries', 'signals' => 0, 'evidence_items' => 0];
        }

        $evidence = $this->collectEvidence($queries, $lookbackDays);

        if (count($evidence) < 2) {
            $this->expireStale($tenant);

            return [
                'status' => 'insufficient_evidence',
                'signals' => 0,
                'evidence_items' => count($evidence),
                'queries' => $queries,
            ];
        }

        $business = [
            'business_name' => $profile->business_name,
            'industry' => $profile->industry,
            'description' => $profile->description,
            'city' => $profile->city,
            'languages' => $profile->languages ?? [],
            'goals' => $profile->goals ?? [],
            'verified_knowledge' => $knowledge
                ->map(static fn (BusinessKnowledgeItem $item): array => [
                    'kind' => $item->kind,
                    'title' => $item->title,
                    'content' => mb_substr(trim($item->content), 0, 900),
                    'language' => $item->language,
                ])
                ->values()
                ->all(),
        ];

        $planned = $this->cluster($business, $evidence);
        $seen = [];
        $saved = 0;

        foreach ($planned as $candidate) {
            $signal = $this->persistCandidate(
                $tenant,
                $candidate,
                $evidence,
                $lookbackDays,
            );

            if (! $signal) {
                continue;
            }

            $saved++;
            $seen[] = $signal->topic_key;
        }

        if ($seen !== []) {
            SocialTrendSignal::query()
                ->where('tenant_id', $tenant->id)
                ->where('status', 'active')
                ->whereNotIn('topic_key', $seen)
                ->where(static fn ($query) => $query
                    ->whereNull('expires_at')
                    ->orWhere('expires_at', '<=', now()))
                ->update(['status' => 'expired']);
        }

        $this->expireStale($tenant);

        return [
            'status' => 'refreshed',
            'signals' => $saved,
            'evidence_items' => count($evidence),
            'queries' => $queries,
        ];
    }

    /** @param list<string> $knowledgeTitles @return list<string> */
    private function queries(
        string $businessName,
        string $industry,
        string $city,
        array $knowledgeTitles,
    ): array {
        $queries = collect([
            trim($industry.' trends'),
            trim($industry.' '.$city),
            trim($industry.' consumer trends'),
        ]);

        foreach (array_slice($knowledgeTitles, 0, 4) as $title) {
            if (is_string($title) && trim($title) !== '') {
                $queries->push(trim($title.' '.$industry));
            }
        }

        if ($businessName !== '' && $industry !== '') {
            $queries->push(trim($businessName.' '.$industry));
        }

        return $queries
            ->filter(static fn (string $query): bool => mb_strlen($query) >= 4)
            ->unique()
            ->take(6)
            ->values()
            ->all();
    }

    /** @param list<string> $queries @return list<array<string,mixed>> */
    private function collectEvidence(array $queries, int $lookbackDays): array
    {
        $cutoff = now()->subDays($lookbackDays);
        $items = [];

        foreach ($queries as $query) {
            $url = 'https://news.google.com/rss/search?'.http_build_query([
                'q' => $query,
                'hl' => 'en-US',
                'gl' => 'US',
                'ceid' => 'US:en',
            ]);

            $response = Http::withHeaders([
                'User-Agent' => 'AI-SMM-TrendIntelligence/1.0',
            ])
                ->accept('application/rss+xml, application/xml, text/xml')
                ->connectTimeout(8)
                ->timeout(18)
                ->retry(2, 300, throw: false)
                ->get($url);

            if (! $response->successful()) {
                continue;
            }

            foreach ($this->parseFeed($response->body(), $query) as $item) {
                $publishedAt = $item['published_at'] ?? null;

                if (! $publishedAt instanceof Carbon || $publishedAt->lt($cutoff)) {
                    continue;
                }

                $key = hash(
                    'sha256',
                    mb_strtolower((string) $item['title']).'|'.$item['source_domain'],
                );

                $items[$key] = $item;
            }
        }

        return collect($items)
            ->sortByDesc(static fn (array $item): int =>
                $item['published_at']->getTimestamp()
            )
            ->take(80)
            ->values()
            ->map(static fn (array $item): array => [
                ...$item,
                'published_at' => $item['published_at']->toIso8601String(),
            ])
            ->all();
    }

    /** @return list<array<string,mixed>> */
    private function parseFeed(string $xml, string $query): array
    {
        $previous = libxml_use_internal_errors(true);

        try {
            $rss = simplexml_load_string(
                $xml,
                SimpleXMLElement::class,
                LIBXML_NOCDATA | LIBXML_NONET,
            );

            if (! $rss instanceof SimpleXMLElement) {
                return [];
            }

            $items = [];

            foreach ($rss->channel->item ?? [] as $entry) {
                $title = trim((string) ($entry->title ?? ''));
                if ($title === '') {
                    continue;
                }

                try {
                    $published = Carbon::parse((string) ($entry->pubDate ?? 'now'));
                } catch (\Throwable) {
                    continue;
                }

                $sourceUrl = trim((string) ($entry->source['url'] ?? ''));
                $sourceName = trim((string) ($entry->source ?? ''));
                $sourceDomain = parse_url($sourceUrl, PHP_URL_HOST);

                if (! is_string($sourceDomain) || $sourceDomain === '') {
                    $sourceDomain = $sourceName !== ''
                        ? Str::slug($sourceName)
                        : 'unknown';
                }

                $items[] = [
                    'title' => Str::limit($title, 260, ''),
                    'description' => Str::limit(
                        trim(strip_tags((string) ($entry->description ?? ''))),
                        500,
                        '',
                    ),
                    'link' => trim((string) ($entry->link ?? '')),
                    'source_name' => Str::limit($sourceName, 120, ''),
                    'source_domain' => Str::lower(Str::limit($sourceDomain, 180, '')),
                    'published_at' => $published,
                    'query' => $query,
                ];
            }

            return $items;
        } catch (\Throwable) {
            return [];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * @param array<string,mixed> $business
     * @param list<array<string,mixed>> $evidence
     * @return list<array<string,mixed>>
     */
    private function cluster(array $business, array $evidence): array
    {
        $decoded = $this->openai->generate(
            'tenant_social_trend_signals',
            $this->schema(),
            $this->instructions(),
            [
                'business' => $business,
                'evidence' => collect($evidence)
                    ->values()
                    ->map(static fn (array $item, int $index): array => [
                        'index' => $index,
                        'title' => $item['title'],
                        'description' => $item['description'],
                        'source_domain' => $item['source_domain'],
                        'published_at' => $item['published_at'],
                        'query' => $item['query'],
                    ])
                    ->all(),
            ],
            (string) config(
                'social.openai.trends.model',
                config('social.openai.director.model', 'gpt-5.6'),
            ),
            'low',
            3600,
        );

        return is_array($decoded['trends'] ?? null)
            ? array_values(array_filter($decoded['trends'], 'is_array'))
            : [];
    }

    /** @return array<string,mixed> */
    private function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'trends' => [
                    'type' => 'array',
                    'maxItems' => 8,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'topic_key' => ['type' => 'string'],
                            'topic' => ['type' => 'string'],
                            'category' => [
                                'type' => 'string',
                                'enum' => [
                                    'seasonality',
                                    'industry',
                                    'product_service',
                                    'local',
                                    'planning',
                                    'lifestyle',
                                    'culture',
                                    'content_style',
                                    'other',
                                ],
                            ],
                            'summary' => ['type' => 'string'],
                            'angle_hint' => ['type' => 'string'],
                            'evidence_indexes' => [
                                'type' => 'array',
                                'minItems' => 2,
                                'maxItems' => 12,
                                'items' => ['type' => 'integer'],
                            ],
                            'relevance_score' => [
                                'type' => 'integer',
                                'minimum' => 0,
                                'maximum' => 100,
                            ],
                        ],
                        'required' => [
                            'topic_key',
                            'topic',
                            'category',
                            'summary',
                            'angle_hint',
                            'evidence_indexes',
                            'relevance_score',
                        ],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['trends'],
            'additionalProperties' => false,
        ];
    }

    private function instructions(): string
    {
        return <<<'PROMPT'
Act as a conservative organic-social trend analyst for one isolated business tenant.

You receive recent external news/search evidence plus verified business context.

Identify only recurring themes that are genuinely relevant as creative inspiration for this business.

Rules:
- A trend requires at least two supplied evidence items from distinct sources.
- Reject politics, elections, war, armed conflict, security incidents, disasters, accidents, crime, health emergencies, deaths, scandals, tragedies, or exploitative/sensitive news.
- Reject themes that are merely about the business name itself unless they reflect a wider relevant trend.
- Do not turn a single headline into a trend.
- Do not assert that external evidence is true beyond the supplied snippets.
- The tenant's verified business knowledge is the only factual authority for public business claims.
- angle_hint is internal creative direction only. It must not instruct public copy to repeat external statistics, awards, rankings, dates, prices, weather, events, availability or other claims unless independently supported by verified business knowledge.
- relevance_score measures how naturally the theme can inspire this tenant's real products/services/content, not how sensational the topic is.
- evidence_indexes must reference only supplied evidence indexes.
- Prefer no trend over a weak or risky trend.
PROMPT;
    }

    /**
     * @param array<string,mixed> $candidate
     * @param list<array<string,mixed>> $evidence
     */
    private function persistCandidate(
        Tenant $tenant,
        array $candidate,
        array $evidence,
        int $lookbackDays,
    ): ?SocialTrendSignal {
        $indexes = collect(
            is_array($candidate['evidence_indexes'] ?? null)
                ? $candidate['evidence_indexes']
                : [],
        )
            ->map(static fn ($index): int => (int) $index)
            ->filter(static fn (int $index): bool => array_key_exists($index, $evidence))
            ->unique()
            ->take(12)
            ->values();

        if ($indexes->count() < 2) {
            return null;
        }

        $selected = $indexes
            ->map(static fn (int $index): array => $evidence[$index])
            ->values();

        $sourceDomains = $selected
            ->pluck('source_domain')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (count($sourceDomains) < 2) {
            return null;
        }

        $freshness = (int) round($selected->avg(function (array $item): int {
            $hours = Carbon::parse((string) $item['published_at'])->diffInHours(now());

            return match (true) {
                $hours <= 24 => 100,
                $hours <= 72 => 85,
                $hours <= 168 => 65,
                $hours <= 336 => 40,
                default => 20,
            };
        }));

        $evidenceCount = $selected->count();
        $sourceCount = count($sourceDomains);
        $momentum = (int) round(min(
            100,
            ($evidenceCount * 12) + ($sourceCount * 15) + ($freshness * 0.35),
        ));
        $relevance = max(0, min(100, (int) ($candidate['relevance_score'] ?? 0)));
        $overall = (int) round(
            ($relevance * 0.45) + ($freshness * 0.30) + ($momentum * 0.25),
        );

        $confidence = $sourceCount >= 3
            && $evidenceCount >= 4
            && $relevance >= 70
            && $overall >= 70
                ? 'high'
                : ($sourceCount >= 2
                    && $evidenceCount >= 2
                    && $relevance >= 60
                    && $overall >= 55
                        ? 'medium'
                        : 'low');

        $topic = Str::limit(trim((string) ($candidate['topic'] ?? '')), 191, '');
        $topicKey = Str::slug(
            trim((string) ($candidate['topic_key'] ?? $topic)),
            '_',
        );

        if ($topic === '' || $topicKey === '') {
            return null;
        }

        $existing = SocialTrendSignal::query()
            ->where('tenant_id', $tenant->id)
            ->where('topic_key', $topicKey)
            ->first();

        $now = now();

        return SocialTrendSignal::query()->updateOrCreate(
            [
                'tenant_id' => $tenant->id,
                'topic_key' => $topicKey,
            ],
            [
                'uuid' => $existing?->uuid,
                'topic' => $topic,
                'category' => in_array(
                    $candidate['category'] ?? null,
                    [
                        'seasonality',
                        'industry',
                        'product_service',
                        'local',
                        'planning',
                        'lifestyle',
                        'culture',
                        'content_style',
                        'other',
                    ],
                    true,
                ) ? (string) $candidate['category'] : 'other',
                'summary' => Str::limit(
                    trim((string) ($candidate['summary'] ?? '')),
                    1200,
                    '',
                ),
                'angle_hint' => Str::limit(
                    trim((string) ($candidate['angle_hint'] ?? '')),
                    900,
                    '',
                ),
                'queries' => $selected->pluck('query')->filter()->unique()->values()->all(),
                'source_domains' => $sourceDomains,
                'evidence' => $selected
                    ->map(static fn (array $item): array => [
                        'title' => $item['title'],
                        'source_name' => $item['source_name'],
                        'source_domain' => $item['source_domain'],
                        'published_at' => $item['published_at'],
                        'link' => $item['link'],
                    ])
                    ->values()
                    ->all(),
                'evidence_count' => $evidenceCount,
                'source_count' => $sourceCount,
                'freshness_score' => $freshness,
                'momentum_score' => $momentum,
                'relevance_score' => $relevance,
                'overall_score' => $overall,
                'confidence' => $confidence,
                'status' => 'active',
                'model' => (string) config(
                    'social.openai.trends.model',
                    config('social.openai.director.model', 'gpt-5.6'),
                ),
                'first_seen_at' => $existing?->first_seen_at ?? $now,
                'last_seen_at' => $now,
                'expires_at' => $now->copy()->addDays(max(2, min(10, $lookbackDays))),
            ],
        );
    }

    private function expireStale(Tenant $tenant): void
    {
        SocialTrendSignal::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->update(['status' => 'expired']);
    }
}
