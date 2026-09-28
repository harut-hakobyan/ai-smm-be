<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialRevenueIntelligenceRun;
use App\Models\Tenant;
use App\Services\OpenAI\OpenAiStructuredResponsesClient;
use RuntimeException;
use Throwable;

final class RunRevenueIntelligence
{
    public function __construct(
        private readonly OpenAiStructuredResponsesClient $openai,
        private readonly BuildTenantSmmBriefing $briefing,
    ) {}

    public function run(
        Tenant $tenant,
        SocialRevenueIntelligenceRun $run,
    ): SocialRevenueIntelligenceRun {
        if (config('social.openai.revenue.enabled') !== true) {
            throw new RuntimeException(
                'Revenue Intelligence is disabled or OpenAI is not configured.',
            );
        }

        $context = $this->briefing->build($tenant);
        $input = $this->commercialContext($tenant, $run, $context);

        $run->forceFill([
            'status' => 'running',
            'context_snapshot' => $input,
            'started_at' => $run->started_at ?? now(),
            'completed_at' => null,
            'error' => null,
        ])->save();

        try {
            $result = $this->openai->generate(
                'tenant_revenue_intelligence',
                $this->schema(),
                $this->instructions(),
                $input,
                (string) config(
                    'social.openai.revenue.model',
                    config('social.openai.director.model', 'gpt-5.6'),
                ),
                'medium',
                7000,
            );

            $run->forceFill([
                'status' => 'completed',
                'result' => $result,
                'completed_at' => now(),
                'error' => null,
            ])->save();

            return $run->refresh();
        } catch (Throwable $exception) {
            $message = mb_substr($exception->getMessage(), 0, 4000);

            $run->forceFill([
                'status' => 'failed',
                'error' => $message,
                'completed_at' => now(),
            ])->save();

            throw $exception;
        }
    }

    /** @param array<string,mixed> $context @return array<string,mixed> */
    private function commercialContext(
        Tenant $tenant,
        SocialRevenueIntelligenceRun $run,
        array $context,
    ): array {
        return [
            'tenant' => [
                'id' => $tenant->id,
                'name' => $tenant->name,
                'timezone' => $tenant->timezone,
            ],
            'market_scope_hint' => [
                'city' => $context['business']['city'] ?? null,
                'timezone' => $tenant->timezone,
                'rule' => 'Use only configured tenant geography and reliable market evidence. Do not silently broaden the market.',
            ],
            'run_request' => $run->request ?? [],
            'business' => $context['business'] ?? [],
            'business_knowledge' => $context['business_knowledge'] ?? [],
            'performance' => $context['performance'] ?? [],
            'learning_patterns' => $context['learning_patterns'] ?? [],
            'conversation_intelligence' => $context['conversation_intelligence'] ?? [],
            'audience_intelligence' => $context['audience_intelligence'] ?? [],
            'content_fatigue' => $context['content_fatigue'] ?? [],
            'publication_performance_intelligence' =>
                $context['publication_performance_intelligence'] ?? [],
            'sales_attribution' => $context['sales_attribution'] ?? [],
            'seasonality_intelligence' => $context['seasonality_intelligence'] ?? [],
            'trend_intelligence' => $context['trend_intelligence'] ?? [],
            'market_intelligence' => $context['market_intelligence'] ?? [],
            'experiment_intelligence' => $context['experiment_intelligence'] ?? [],
            'source_media_inventory' => $context['source_media_inventory'] ?? [],
            'execution_capabilities' => $context['execution_capabilities'] ?? [],
            'recent_content' => $context['recent_content'] ?? [],
            'measurement_policy' => [
                'primary' => 'orders_and_revenue',
                'profit_when_verified' => true,
                'qualified_purchase_intent_is_proxy_when_sales_attribution_missing' => true,
                'engagement_and_reach_are_secondary' => true,
                'do_not_invent_conversion_or_revenue' => true,
                'external_market_is_hypothesis_support_not_tenant_fact' => true,
                'external_opportunity_requires_verified_tenant_product_before_execution' => true,
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function schema(): array
    {
        $score = [
            'type' => 'integer',
            'minimum' => 0,
            'maximum' => 100,
        ];

        $requiredMedia = [
            'type' => 'object',
            'properties' => [
                'subject' => ['type' => 'string'],
                'asset_type' => [
                    'type' => 'string',
                    'enum' => ['image', 'video'],
                ],
                'min_count' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => 4,
                ],
                'rationale' => ['type' => 'string'],
                'match_terms' => [
                    'type' => 'array',
                    'maxItems' => 8,
                    'items' => ['type' => 'string'],
                ],
            ],
            'required' => [
                'subject',
                'asset_type',
                'min_count',
                'rationale',
                'match_terms',
            ],
            'additionalProperties' => false,
        ];

        return [
            'type' => 'object',
            'properties' => [
                'status' => [
                    'type' => 'string',
                    'enum' => ['ready', 'insufficient_data'],
                ],
                'confidence' => [
                    'type' => 'string',
                    'enum' => ['low', 'medium', 'high'],
                ],
                'summary' => ['type' => 'string'],
                'market_scope' => [
                    'type' => 'object',
                    'properties' => [
                        'label' => ['type' => 'string'],
                        'basis' => ['type' => 'string'],
                    ],
                    'required' => ['label', 'basis'],
                    'additionalProperties' => false,
                ],
                'objective' => [
                    'type' => 'object',
                    'properties' => [
                        'primary' => [
                            'type' => 'string',
                            'enum' => [
                                'orders',
                                'revenue',
                                'profit_when_known',
                                'qualified_leads',
                            ],
                        ],
                        'optimization_rule' => ['type' => 'string'],
                    ],
                    'required' => ['primary', 'optimization_rule'],
                    'additionalProperties' => false,
                ],
                'funnel_diagnosis' => [
                    'type' => 'object',
                    'properties' => [
                        'primary_bottleneck' => [
                            'type' => 'string',
                            'enum' => [
                                'reach',
                                'engagement',
                                'profile_visit',
                                'qualified_leads',
                                'conversion',
                                'repeat_purchase',
                                'unknown',
                            ],
                        ],
                        'summary' => ['type' => 'string'],
                        'evidence' => [
                            'type' => 'array',
                            'maxItems' => 5,
                            'items' => ['type' => 'string'],
                        ],
                    ],
                    'required' => [
                        'primary_bottleneck',
                        'summary',
                        'evidence',
                    ],
                    'additionalProperties' => false,
                ],
                'portfolio_strategy' => [
                    'type' => 'object',
                    'properties' => [
                        'exploit_percent' => [
                            'type' => 'integer',
                            'minimum' => 50,
                            'maximum' => 95,
                        ],
                        'explore_percent' => [
                            'type' => 'integer',
                            'minimum' => 5,
                            'maximum' => 50,
                        ],
                        'rationale' => ['type' => 'string'],
                    ],
                    'required' => [
                        'exploit_percent',
                        'explore_percent',
                        'rationale',
                    ],
                    'additionalProperties' => false,
                ],
                'opportunities' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => 5,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'string'],
                            'title' => ['type' => 'string'],
                            'product_or_offer' => ['type' => 'string'],
                            'commercial_goal' => [
                                'type' => 'string',
                                'enum' => [
                                    'direct_order',
                                    'qualified_dm',
                                    'website_order',
                                    'repeat_order',
                                    'upsell',
                                    'product_discovery',
                                ],
                            ],
                            'funnel_stage' => [
                                'type' => 'string',
                                'enum' => [
                                    'discovery',
                                    'consideration',
                                    'intent',
                                    'conversion',
                                    'retention',
                                ],
                            ],
                            'target_audience' => ['type' => 'string'],
                            'sales_score' => $score,
                            'confidence' => [
                                'type' => 'string',
                                'enum' => ['low', 'medium', 'high'],
                            ],
                            'purchase_intent_score' => $score,
                            'tenant_fit_score' => $score,
                            'market_demand_score' => $score,
                            'seasonality_score' => $score,
                            'media_readiness_score' => $score,
                            'competition_opportunity_score' => $score,
                            'expected_value_class' => [
                                'type' => 'string',
                                'enum' => ['low', 'medium', 'high', 'unknown'],
                            ],
                            'recommended_formats' => [
                                'type' => 'array',
                                'minItems' => 1,
                                'maxItems' => 3,
                                'items' => [
                                    'type' => 'string',
                                    'enum' => [
                                        'photo',
                                        'carousel',
                                        'story',
                                        'story_video',
                                        'reel',
                                    ],
                                ],
                            ],
                            'offer_angle' => ['type' => 'string'],
                            'cta_strategy' => ['type' => 'string'],
                            'evidence' => [
                                'type' => 'array',
                                'maxItems' => 5,
                                'items' => ['type' => 'string'],
                            ],
                            'assumptions' => [
                                'type' => 'array',
                                'maxItems' => 5,
                                'items' => ['type' => 'string'],
                            ],
                            'required_media' => [
                                'type' => 'array',
                                'maxItems' => 3,
                                'items' => $requiredMedia,
                            ],
                            'execution_readiness' => [
                                'type' => 'string',
                                'enum' => [
                                    'ready',
                                    'waiting_for_asset',
                                    'needs_business_fact',
                                    'experimental',
                                ],
                            ],
                            'test_type' => [
                                'type' => 'string',
                                'enum' => ['exploit', 'explore'],
                            ],
                            'rationale' => ['type' => 'string'],
                        ],
                        'required' => [
                            'id',
                            'title',
                            'product_or_offer',
                            'commercial_goal',
                            'funnel_stage',
                            'target_audience',
                            'sales_score',
                            'confidence',
                            'purchase_intent_score',
                            'tenant_fit_score',
                            'market_demand_score',
                            'seasonality_score',
                            'media_readiness_score',
                            'competition_opportunity_score',
                            'expected_value_class',
                            'recommended_formats',
                            'offer_angle',
                            'cta_strategy',
                            'evidence',
                            'assumptions',
                            'required_media',
                            'execution_readiness',
                            'test_type',
                            'rationale',
                        ],
                        'additionalProperties' => false,
                    ],
                ],
                'next_measurements' => [
                    'type' => 'array',
                    'maxItems' => 8,
                    'items' => ['type' => 'string'],
                ],
                'data_gaps' => [
                    'type' => 'array',
                    'maxItems' => 8,
                    'items' => ['type' => 'string'],
                ],
            ],
            'required' => [
                'status',
                'confidence',
                'summary',
                'market_scope',
                'objective',
                'funnel_diagnosis',
                'portfolio_strategy',
                'opportunities',
                'next_measurements',
                'data_gaps',
            ],
            'additionalProperties' => false,
        ];
    }

    private function instructions(): string
    {
        $path = resource_path('prompts/smm/revenue_intelligence.md');
        $text = is_file($path) ? file_get_contents($path) : false;

        if (! is_string($text) || trim($text) === '') {
            throw new RuntimeException('Revenue Intelligence prompt is missing.');
        }

        return $text;
    }
}
