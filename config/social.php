<?php

return [
    'publish_enabled' => (bool) env('SOCIAL_PUBLISH_ENABLED', false),
    'instagram' => [
        'client_id' => env('INSTAGRAM_CLIENT_ID'),
        'client_secret' => env('INSTAGRAM_CLIENT_SECRET'),
        'redirect_uri' => env(
            'INSTAGRAM_REDIRECT_URI',
            rtrim((string) env('APP_URL', ''), '/').'/api/v1/integrations/instagram/callback',
        ),
        'scopes' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env(
                'INSTAGRAM_SCOPES',
                'instagram_business_basic,instagram_business_content_publish,instagram_business_manage_insights,instagram_business_manage_comments,instagram_business_manage_messages',
            )),
        ))),
    ],
];
