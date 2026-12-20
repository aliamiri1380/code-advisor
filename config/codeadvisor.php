<?php

return [
    'dns_over_https' => env('CODEADVISOR_DNS_OVER_HTTPS', false),
    'allow_shared_ai' => env('CODEADVISOR_ALLOW_SHARED_AI', false),
    'mcp_rate_limit' => (int) env('CODEADVISOR_MCP_RATE_LIMIT', 200),
    'ai' => [
        'base_url' => env('CODEADVISOR_AI_BASE_URL', 'https://api.openai.com/v1'),
        'model' => env('CODEADVISOR_AI_MODEL', 'gpt-4.1-mini'),
        'key' => env('CODEADVISOR_AI_KEY'),
        'input_price' => env('CODEADVISOR_AI_INPUT_USD_PER_MILLION'),
        'output_price' => env('CODEADVISOR_AI_OUTPUT_USD_PER_MILLION'),
    ],
    'ai_profiles' => json_decode(env('CODEADVISOR_AI_PROFILES', '{}'), true) ?: [],
];
