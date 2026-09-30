<?php

return [
    'publish_enabled' => (bool) env('SOCIAL_PUBLISH_ENABLED', false),
    'reply_send_enabled' => (bool) env('SOCIAL_REPLY_SEND_ENABLED', false),
    'openai' => [
        'api_key' => env('OPENAI_API_KEY'),
        'director' => [
            'enabled' => (bool) env('SOCIAL_SMM_DIRECTOR_ENABLED', false),
            'model' => env('SOCIAL_SMM_DIRECTOR_MODEL', 'gpt-5.6'),
            'timeout_seconds' => (int) env('SOCIAL_SMM_DIRECTOR_TIMEOUT_SECONDS', 180),
        ],
        'revenue' => [
            'enabled' => (bool) env(
                'SOCIAL_REVENUE_INTELLIGENCE_ENABLED',
                env('SOCIAL_SMM_DIRECTOR_ENABLED', false),
            ),
            'model' => env(
                'SOCIAL_REVENUE_INTELLIGENCE_MODEL',
                env('SOCIAL_SMM_DIRECTOR_MODEL', 'gpt-5.6'),
            ),
        ],
        'carousel' => [
            'planner_model' => env(
                'SOCIAL_CAROUSEL_PLANNER_MODEL',
                env('SOCIAL_SMM_DIRECTOR_MODEL', 'gpt-5.6'),
            ),
            'slide_count' => 4,
        ],
        'reels' => [
            'intelligence_enabled' => (bool) env('SOCIAL_REEL_INTELLIGENCE_ENABLED', true),
            'intelligence_model' => env(
                'SOCIAL_REEL_INTELLIGENCE_MODEL',
                env('SOCIAL_SMM_DIRECTOR_MODEL', 'gpt-5.6'),
            ),
            'planner_model' => env(
                'SOCIAL_REEL_PLANNER_MODEL',
                env('SOCIAL_SMM_DIRECTOR_MODEL', 'gpt-5.6'),
            ),
            'critic_model' => env(
                'SOCIAL_REEL_CRITIC_MODEL',
                env('SOCIAL_VISUAL_CRITIC_MODEL', 'gpt-5.6'),
            ),
            'learning_window_days' => (int) env('SOCIAL_REEL_LEARNING_WINDOW_DAYS', 120),
            'target_seconds' => (int) env('SOCIAL_REEL_TARGET_SECONDS', 15),
        ],
        'trends' => [
            'enabled' => (bool) env('SOCIAL_TREND_INTELLIGENCE_ENABLED', false),
            'model' => env(
                'SOCIAL_TREND_INTELLIGENCE_MODEL',
                env('SOCIAL_SMM_DIRECTOR_MODEL', 'gpt-5.6'),
            ),
            'lookback_days' => (int) env('SOCIAL_TREND_LOOKBACK_DAYS', 14),
        ],
        'market' => [
            'enabled' => (bool) env('SOCIAL_MARKET_INTELLIGENCE_ENABLED', false),
            'model' => env(
                'SOCIAL_MARKET_INTELLIGENCE_MODEL',
                env('SOCIAL_SMM_DIRECTOR_MODEL', 'gpt-5.6'),
            ),
            'lookback_days' => (int) env('SOCIAL_MARKET_LOOKBACK_DAYS', 30),
            'timeout_seconds' => max(
                120,
                min(540, (int) env('SOCIAL_MARKET_TIMEOUT_SECONDS', 300)),
            ),
            'max_sources' => max(10, min(100, (int) env('SOCIAL_MARKET_MAX_SOURCES', 40))),
            'min_distinct_sources' => max(2, min(10, (int) env('SOCIAL_MARKET_MIN_DISTINCT_SOURCES', 3))),
        ],
        'paid_growth' => [
            'enabled' => (bool) env('SOCIAL_PAID_GROWTH_ENABLED', false),
            'timeout_seconds' => max(
                90,
                min(540, (int) env('SOCIAL_PAID_GROWTH_TIMEOUT_SECONDS', 240)),
            ),
            'max_output_tokens' => max(
                8000,
                min(30000, (int) env('SOCIAL_PAID_GROWTH_MAX_OUTPUT_TOKENS', 20000)),
            ),
            'model' => env(
                'SOCIAL_PAID_GROWTH_MODEL',
                env('SOCIAL_SMM_DIRECTOR_MODEL', 'gpt-5.6'),
            ),
            'execution_enabled' => (bool) env('SOCIAL_PAID_GROWTH_EXECUTION_ENABLED', false),
            'paused_write_enabled' => (bool) env(
                'SOCIAL_PAID_GROWTH_PAUSED_WRITE_ENABLED',
                false,
            ),
            'paused_safety_monitor_enabled' => (bool) env(
                'SOCIAL_PAID_GROWTH_PAUSED_SAFETY_MONITOR_ENABLED',
                true,
            ),
            'activation_enabled' => (bool) env(
                'SOCIAL_PAID_GROWTH_ACTIVATION_ENABLED',
                false,
            ),
        ],
        'experiments' => [
            'enabled' => (bool) env('SOCIAL_EXPERIMENTS_ENABLED', false),
            'model' => env(
                'SOCIAL_EXPERIMENTS_MODEL',
                env('SOCIAL_SMM_DIRECTOR_MODEL', 'gpt-5.6'),
            ),
        ],
        'campaign' => [
            'enabled' => (bool) env(
                'SOCIAL_CAMPAIGN_PLANNER_ENABLED',
                env('SOCIAL_SMM_DIRECTOR_ENABLED', false),
            ),
            'model' => env(
                'SOCIAL_CAMPAIGN_PLANNER_MODEL',
                env('SOCIAL_SMM_DIRECTOR_MODEL', 'gpt-5.6'),
            ),
        ],
        'creator' => [
            'enabled' => (bool) env(
                'SOCIAL_CREATOR_ENABLED',
                env('SOCIAL_SMM_DIRECTOR_ENABLED', false),
            ),
            'model' => env('SOCIAL_CREATOR_MODEL', env('SOCIAL_SMM_DIRECTOR_MODEL', 'gpt-5.6')),
        ],
        'critic' => [
            'enabled' => (bool) env(
                'SOCIAL_CRITIC_ENABLED',
                env('SOCIAL_SMM_DIRECTOR_ENABLED', false),
            ),
            'model' => env('SOCIAL_CRITIC_MODEL', env('SOCIAL_SMM_DIRECTOR_MODEL', 'gpt-5.6')),
        ],
        'conversation' => [
            'enabled' => (bool) env(
                'SOCIAL_CONVERSATION_INTELLIGENCE_ENABLED',
                env('SOCIAL_SMM_DIRECTOR_ENABLED', false),
            ),
            'model' => env(
                'SOCIAL_CONVERSATION_MODEL',
                env('SOCIAL_SMM_DIRECTOR_MODEL', 'gpt-5.6'),
            ),
            'auto_reply_enabled' => false,
        ],
        'visual' => [
            'enabled' => (bool) env(
                'SOCIAL_VISUAL_ENABLED',
                env('SOCIAL_SMM_DIRECTOR_ENABLED', false),
            ),
            'image_model' => env('SOCIAL_VISUAL_IMAGE_MODEL', 'gpt-image-2.5-sunburst'),
            'quality' => env('SOCIAL_VISUAL_QUALITY', 'medium'),
            'ai_full_creative_quality' => env(
                'SOCIAL_AI_FULL_CREATIVE_QUALITY',
                env('SOCIAL_VISUAL_QUALITY', 'medium'),
            ),
            'max_revisions' => max(0, min(3, (int) env('SOCIAL_VISUAL_MAX_REVISIONS', 2))),
            'story_max_ai_revisions' => max(
                0,
                min(1, (int) env('SOCIAL_STORY_MAX_AI_REVISIONS', 1)),
            ),
            'critic_model' => env(
                'SOCIAL_VISUAL_CRITIC_MODEL',
                env('SOCIAL_SMM_DIRECTOR_MODEL', 'gpt-5.6'),
            ),
            'intelligence_enabled' => (bool) env('SOCIAL_VISUAL_INTELLIGENCE_ENABLED', true),
            'intelligence_model' => env(
                'SOCIAL_VISUAL_INTELLIGENCE_MODEL',
                env('SOCIAL_SMM_DIRECTOR_MODEL', 'gpt-5.6'),
            ),
        ],
    ],
    'image_generation' => [
        'default_provider' => env('SOCIAL_IMAGE_GENERATION_PROVIDER', 'openai'),
        'gemini' => [
            'api_key' => env(
                'GOOGLE_AI_STUDIO_API_KEY',
                env('GEMINI_API_KEY'),
            ),
            'default_model' => env(
                'SOCIAL_GEMINI_IMAGE_MODEL',
                'gemini-3.1-flash-image',
            ),
            'image_size' => env(
                'SOCIAL_GEMINI_IMAGE_SIZE',
                '1K',
            ),
        ],
    ],
    'manychat' => [
        'webhook_secret' => env('MANYCHAT_WEBHOOK_SECRET'),
        'tenant_slug' => env('MANYCHAT_TENANT_SLUG'),
    ],
    'meta_ads' => [
        'enabled' => (bool) env('META_ADS_ENABLED', false),
        'client_id' => env('META_ADS_CLIENT_ID'),
        'client_secret' => env('META_ADS_CLIENT_SECRET'),
        'redirect_uri' => env(
            'META_ADS_REDIRECT_URI',
            rtrim((string) env('APP_URL', ''), '/').'/api/v1/integrations/meta-ads/callback',
        ),
        'graph_base_url' => env('META_ADS_GRAPH_BASE_URL', 'https://graph.facebook.com'),
        'graph_version' => env('META_ADS_GRAPH_VERSION', 'v24.0'),
        'scopes' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env(
                'META_ADS_SCOPES',
                'ads_management,ads_read,business_management,pages_show_list,pages_read_engagement,instagram_basic',
            )),
        ))),
    ],
    'instagram' => [
        'client_id' => env('INSTAGRAM_CLIENT_ID'),
        'client_secret' => env('INSTAGRAM_CLIENT_SECRET'),
        'redirect_uri' => env(
            'INSTAGRAM_REDIRECT_URI',
            rtrim((string) env('APP_URL', ''), '/').'/api/v1/integrations/instagram/callback',
        ),
        'graph_base_url' => env('INSTAGRAM_GRAPH_BASE_URL', 'https://graph.instagram.com'),
        'graph_version' => env('INSTAGRAM_GRAPH_VERSION', ''),
        'reels_share_to_feed' => (bool) env('INSTAGRAM_REELS_SHARE_TO_FEED', true),
        'webhook_verify_token' => env('INSTAGRAM_WEBHOOK_VERIFY_TOKEN'),
        'scopes' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env(
                'INSTAGRAM_SCOPES',
                'instagram_business_basic,instagram_business_content_publish,instagram_business_manage_insights,instagram_business_manage_comments,instagram_business_manage_messages',
            )),
        ))),
    ],
];
