<?php

return [
    'enabled' => env('AI_CHAT_ENABLED', false),
    'public_enabled' => env('AI_CHAT_PUBLIC_ENABLED', false),
    'key' => env('GEMINI_API_KEY', ''),
    'model' => env('GEMINI_MODEL', 'gemini-3.5-flash-lite'),
    'fallback_model' => env('GEMINI_FALLBACK_MODEL', 'gemini-4-hydrogen'),
    'timeout' => (int) env('AI_CHAT_TIMEOUT_SECONDS', 30),
    'max_tool_rounds' => (int) env('AI_CHAT_MAX_TOOL_ROUNDS', 4),
    'max_output_tokens' => 1200,
    'history_turns' => 8,
    'retention_minutes' => 120,
    'semantic_enabled' => env('AI_CHAT_SEMANTIC_ENABLED', true),
    'embedding_model' => env('AI_CHAT_EMBEDDING_MODEL', 'gemini-embedding-001'),
    'support_channels' => is_file(dirname(__DIR__, 2).'/config/support-channels.json')
        ? json_decode(file_get_contents(dirname(__DIR__, 2).'/config/support-channels.json'), true, 512, JSON_THROW_ON_ERROR) : [],
];
