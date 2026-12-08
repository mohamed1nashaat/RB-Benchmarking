<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'facebook' => [
        'client_id' => env('FB_APP_ID'),
        'client_secret' => env('FB_APP_SECRET'),
        'redirect_uri' => env('FB_REDIRECT_URI'),
        'default_access_token' => env('FB_DEFAULT_ACCESS_TOKEN'),
    ],

    'google_ads' => [
        'client_id' => env('GOOGLE_ADS_CLIENT_ID'),
        'client_secret' => env('GOOGLE_ADS_CLIENT_SECRET'),
        'developer_token' => env('GOOGLE_ADS_DEVELOPER_TOKEN'),
        'api_key' => env('GOOGLE_ADS_API_KEY'),
    ],

    'tiktok' => [
        'client_id' => env('TIKTOK_CLIENT_ID'),
        'client_key' => env('TIKTOK_CLIENT_KEY'),
        'client_secret' => env('TIKTOK_CLIENT_SECRET'),
        'redirect_uri' => env('TIKTOK_REDIRECT_URI', 'https://rb-benchmarks.redbananas.com/api/tiktok/oauth/callback'),
    ],

    'snapchat' => [
        'client_id' => env('SNAPCHAT_CLIENT_ID'),
        'client_secret' => env('SNAPCHAT_CLIENT_SECRET'),
    ],

    'linkedin' => [
        'client_id' => env('LINKEDIN_CLIENT_ID'),
        'client_secret' => env('LINKEDIN_CLIENT_SECRET'),
    ],

    'twitter' => [
        'client_id' => env('TWITTER_CLIENT_ID'),
        'client_secret' => env('TWITTER_CLIENT_SECRET'),
    ],

    'pagespeed' => [
        'api_key' => env('PAGESPEED_API_KEY'),
    ],

    'ollama' => [
        'host'        => env('OLLAMA_HOST', 'http://localhost:11434'),
        'model'       => env('OLLAMA_MODEL', 'llama3.1:70b'),
        'embed_model' => env('OLLAMA_EMBED_MODEL', 'nomic-embed-text'),
        'api_key'     => env('OLLAMA_API_KEY'),
    ],

    // AI prompt tracking: each engine runs only when its key is set.
    // Sprout Social Public API: organic social analytics for the client dashboard's Social tab.
    'sprout' => [
        'token' => env('SPROUT_SOCIAL_API_TOKEN'),
        'customer_id' => env('SPROUT_SOCIAL_CUSTOMER_ID'),   // looked up from the token when empty
        'client_id' => env('SPROUT_SOCIAL_CLIENT_ID'),
        'client_secret' => env('SPROUT_SOCIAL_CLIENT_SECRET'),
        'base_url' => env('SPROUT_SOCIAL_BASE_URL', 'https://api.sproutsocial.com/v1'),
    ],

    'ai_tracking' => [
        'max_prompts' => (int) env('AI_TRACKING_MAX_PROMPTS', 50),
        'sentiment' => env('AI_TRACKING_SENTIMENT', 'ollama'),
        'openai' => ['key' => env('OPENAI_API_KEY'), 'model' => env('AI_TRACKING_OPENAI_MODEL', 'gpt-5-mini')],
        'gemini' => ['key' => env('GEMINI_API_KEY'), 'model' => env('AI_TRACKING_GEMINI_MODEL', 'gemini-3-flash-preview'), 'fallback' => env('AI_TRACKING_GEMINI_FALLBACK', 'gemini-3.6-flash')],
        'perplexity' => ['key' => env('PERPLEXITY_API_KEY'), 'model' => env('AI_TRACKING_PERPLEXITY_MODEL', 'sonar')],
        // Simulated: an open model on Ollama Cloud, reported apart from the real assistants.
        'ollama' => ['key' => env('AI_TRACKING_OLLAMA_KEY', env('OLLAMA_API_KEY')), 'host' => env('AI_TRACKING_OLLAMA_HOST', 'https://ollama.com'), 'model' => env('AI_TRACKING_OLLAMA_MODEL', 'gpt-oss:120b')],
        // Reached only through DataForSEO.
        'claude' => ['model' => env('AI_TRACKING_CLAUDE_MODEL', 'claude-haiku-4-5')],
        // DataForSEO: Google AI Overviews and AI Mode, plus any assistant with no key of its own,
        // or listed in 'via' ("gemini,perplexity", or "dataforseo" for all). Paid from DataForSEO credit.
        'via' => env('AI_TRACKING_VIA', 'direct'),
        // Assistants whose web answers come from their real consumer app, opened from the asking country (DataForSEO LLM Scraper).
        'scraper' => env('AI_TRACKING_SCRAPER', 'chatgpt,gemini'), // "none": ask ChatGPT and Gemini with our own keys (cheaper)
        'dataforseo' => ['login' => env('DATAFORSEO_LOGIN'), 'password' => env('DATAFORSEO_PASSWORD')],
    ],

];
