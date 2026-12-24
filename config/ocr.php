<?php

declare(strict_types=1);

return [
    'default' => env('OCR_DRIVER', 'tesseract'),
    'default_profile' => env('OCR_PROFILE', 'balanced'),

    'database' => [
        'connection' => env('OCR_DB_CONNECTION') ?: null,
        'morph_key_type' => env('OCR_MORPH_KEY_TYPE', 'string'), // 'string' | 'id' | 'uuid' | 'ulid'
    ],

    'workspace' => [
        'store' => env('OCR_WORKSPACE_STORE', 'cache'), // 'cache' | 'database'
        'cache_store' => env('OCR_CACHE_STORE') ?: null,
        'cache_prefix' => env('OCR_CACHE_PREFIX', 'anagnosis'),
        'ttl_minutes' => (int) env('OCR_WORKSPACE_TTL_MINUTES', 60),
    ],

    'storage' => [
        'temp_disk' => env('OCR_TEMP_DISK', 'local'),
        'archive_disk' => env('OCR_ARCHIVE_DISK', 'local'),
        'scratch_path' => env('OCR_SCRATCH_PATH', storage_path('app/ocr-scratch')),
        'encrypt_files' => (bool) env('OCR_ENCRYPT_FILES', false),
        'retention' => [
            'default_policy' => env('OCR_RETENTION_POLICY', 'ephemeral'), // ephemeral | redacted_only | retain_days | permanent
            'retain_days' => (int) env('OCR_RETENTION_DAYS', 30),
        ],
    ],

    'limits' => [
        'max_file_size_kb' => (int) env('OCR_MAX_FILE_SIZE_KB', 25600),
        'max_chunk_total_kb' => (int) env('OCR_MAX_CHUNK_TOTAL_KB', 102400),
        'max_pdf_pages' => (int) env('OCR_MAX_PDF_PAGES', 50),
        'max_image_megapixels' => (int) env('OCR_MAX_IMAGE_MEGAPIXELS', 50),
        'max_container_files' => 25,
        'max_container_nesting_depth' => 2,
        'max_container_uncompressed_kb' => 51200,
        'process_timeout_seconds' => (int) env('OCR_PROCESS_TIMEOUT', 60),
        'omp_thread_limit' => (int) env('OCR_OMP_THREAD_LIMIT', 1),
        'process_nice' => 10, // Unix only; ignored on Windows
        'rate_limit_per_minute' => (int) env('OCR_RATE_LIMIT_PER_MINUTE', 30),
    ],

    'drivers' => [
        'tesseract' => [
            'binary' => env('TESSERACT_BINARY'),
            'tessdata_dir' => env('TESSDATA_DIR'),
            'user_words_path' => env('TESSERACT_USER_WORDS_PATH') ?: null,
            'user_patterns_path' => env('TESSERACT_USER_PATTERNS_PATH') ?: null,
            'languages' => ['eng'],
            'oem' => 3,
            'psm' => 3,
            'auto_retry_threshold' => 0.55,
        ],
        'pdf_native' => [
            'pdftotext_binary' => env('PDFTOTEXT_BINARY'),
            'pdftoppm_binary' => env('PDFTOPPM_BINARY'),
            'pdfdetach_binary' => env('PDFDETACH_BINARY'),
            'gs_binary' => env('GS_BINARY'),
            'text_layer_mode' => 'skip', // skip | redo | force
            'fallback_driver' => 'tesseract',
            'extract_embedded_xml' => true,
            'extract_acroforms' => true,
        ],
        'browser_wasm' => [
            'enabled' => true,
            'allow_zero_server_image_mode' => true,
            'zero_server_image_default' => false,
        ],
        'remote_http' => [
            'endpoint' => env('OCR_REMOTE_ENDPOINT'),
            'token' => env('OCR_REMOTE_TOKEN'),
            'mode' => 'sync', // sync | async_poll
            'poll_interval_ms' => 1000,
            'timeout_seconds' => 120,
            'data_locality' => 'self_hosted', // self_hosted | external
            'requires_consent' => false,
            'circuit_breaker' => [
                'failure_threshold' => 5,
                'cooldown_seconds' => 60,
            ],
        ],
        'apple_vision' => [
            'binary' => env('OCR_APPLE_VISION_BINARY'),
        ],
        'barcode' => [
            'zbarimg_binary' => env('ZBARIMG_BINARY') ?: null,
        ],
        'fixture' => [
            'fixtures_path' => env('OCR_FIXTURES_PATH', resource_path('ocr-fixtures')),
            'strict_match' => false,
        ],
    ],

    'pipeline' => [
        'pre_processors' => [],
        'post_processors' => [],
        'cache_page_ocr' => true,
        'cache_ttl_minutes' => 1440,
        'dictionaries' => [], // ['misread' => 'replacement']
    ],

    'templates' => [
        'store' => env('OCR_TEMPLATE_STORE', 'database'), // database | json_files
        'json_path' => env('OCR_TEMPLATES_PATH', resource_path('ocr-templates')),
        'auto_apply_threshold' => 0.85,
        'suggest_threshold' => 0.60,
        'drift_override_rate_threshold' => 0.25,
        'multi_tenant' => false,
        'owner_resolver' => null, // ?callable(Authenticatable|null): ?Model
    ],

    'targets' => [
        'registry' => [
            // 'record' => App\Ocr\Targets\RecordTarget::class,
        ],
        'undo_window_seconds' => 300,
        'qa_sampling_rate' => 0.0, // 0.0–1.0 (v2.0)
    ],

    'ai' => [
        'default' => env('OCR_AI_PROVIDER') ?: null, // null = completely disabled
        'fallback' => env('OCR_AI_FALLBACK_PROVIDER') ?: null, // MUST NEVER downgrade locality
        'allowed_providers' => null, // null = lock HTTP /ai/assist strictly to ai.default; array of keys = allowlist
        'circuit_breaker' => [
            'failure_threshold' => 5,
            'cooldown_seconds' => 60,
        ],
        'allow_freeform_prompts' => true,
        'allow_image_context' => false,
        'privacy_policy_url' => env('OCR_PRIVACY_POLICY_URL') ?: null,
        'consent_disclosure_version' => env('OCR_AI_DISCLOSURE_VERSION', '2026-01'),
        'pseudonymize_pii_default' => false,
        'quotas' => [
            'daily_tokens_per_user' => env('OCR_AI_DAILY_USER_TOKENS'),
            'daily_requests_per_user' => env('OCR_AI_DAILY_USER_REQUESTS'),
        ],
        'providers' => [
            'openai' => [
                'driver' => 'openai',
                'provider_name' => 'OpenAI',
                'api_key' => env('OPENAI_API_KEY'),
                'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
                'model' => env('OCR_OPENAI_MODEL', 'gpt-4.1-mini'),
                'endpoint_region' => env('OCR_OPENAI_REGION', 'US / Global'),
                'data_locality' => 'external',
                'requires_consent' => true,
                'supports_vision' => true,
                'supports_structured_output' => true,
            ],
            'anthropic' => [
                'driver' => 'anthropic',
                'provider_name' => 'Anthropic',
                'api_key' => env('ANTHROPIC_API_KEY'),
                'base_url' => env('ANTHROPIC_BASE_URL', 'https://api.anthropic.com/v1'),
                'model' => env('OCR_ANTHROPIC_MODEL', 'claude-sonnet-4-6'),
                'endpoint_region' => env('OCR_ANTHROPIC_REGION', 'US / Global'),
                'data_locality' => 'external',
                'requires_consent' => true,
                'supports_vision' => true,
                'supports_structured_output' => true,
            ],
            'gemini' => [
                'driver' => 'gemini',
                'provider_name' => 'Google Gemini',
                'api_key' => env('GEMINI_API_KEY'),
                'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
                'model' => env('OCR_GEMINI_MODEL', 'gemini-2.5-flash'),
                'endpoint_region' => env('OCR_GEMINI_REGION', 'Global'),
                'data_locality' => 'external',
                'requires_consent' => true,
                'supports_vision' => true,
                'supports_structured_output' => true,
            ],
            'openai_compatible' => [
                'driver' => 'openai_compatible',
                'provider_name' => env('OCR_OPENAI_COMPATIBLE_NAME', 'OpenAI-Compatible Gateway'),
                'api_key' => env('OCR_OPENAI_COMPATIBLE_KEY'),
                'base_url' => env('OCR_OPENAI_COMPATIBLE_BASE_URL'),
                'model' => env('OCR_OPENAI_COMPATIBLE_MODEL', 'default'),
                'endpoint_region' => env('OCR_OPENAI_COMPATIBLE_REGION'),
                'data_locality' => env('OCR_OPENAI_COMPATIBLE_LOCALITY', 'external'),
                'requires_consent' => (bool) env('OCR_OPENAI_COMPATIBLE_REQUIRES_CONSENT', true),
                'supports_vision' => (bool) env('OCR_OPENAI_COMPATIBLE_VISION', false),
                'supports_structured_output' => (bool) env('OCR_OPENAI_COMPATIBLE_STRUCTURED', false),
            ],
            'ollama' => [
                'driver' => 'ollama',
                'provider_name' => 'Ollama (Self-Hosted)',
                'base_url' => env('OLLAMA_URL', 'http://127.0.0.1:11434'),
                'model' => env('OCR_OLLAMA_MODEL', 'llama3.2-vision'),
                'endpoint_region' => 'Local / Private VPC',
                'data_locality' => 'self_hosted',
                'requires_consent' => false,
                'supports_vision' => true,
                'supports_structured_output' => false,
            ],
            'browser' => [
                'driver' => 'browser',
                'provider_name' => 'Browser On-Device AI',
                'data_locality' => 'browser',
                'requires_consent' => false,
                'supports_vision' => false,
                'supports_structured_output' => false,
            ],
            'laravel_ai_bridge' => [
                'driver' => 'laravel_ai_bridge',
                'provider_name' => env('OCR_LARAVEL_AI_BRIDGE_NAME', 'Laravel AI Bridge'),
                'resolver' => null, // ?callable(AiRequest): AiResponse
                'data_locality' => env('OCR_LARAVEL_AI_BRIDGE_LOCALITY', 'external'),
                'requires_consent' => (bool) env('OCR_LARAVEL_AI_BRIDGE_REQUIRES_CONSENT', true),
                'supports_vision' => false,
                'supports_structured_output' => true,
            ],
            'fake' => [
                'driver' => 'fake',
                'provider_name' => 'Mock External AI (Sandbox)',
                'endpoint_region' => 'Local Mock Sandbox',
                'data_locality' => 'external',
                'requires_consent' => true,
                'supports_vision' => true,
                'supports_structured_output' => true,
            ],
        ],
    ],

    'queues' => [
        'connection' => env('OCR_QUEUE_CONNECTION') ?: null,
        'queue' => env('OCR_QUEUE', 'ocr'),
        'max_concurrent_jobs' => (int) env('OCR_MAX_CONCURRENT_JOBS', 2),
        'broadcast_events' => (bool) env('OCR_BROADCAST_EVENTS', false),
    ],

    'routes' => [
        'enabled' => true,
        'prefix' => 'ocr',
        'middleware' => ['web', 'auth'],
        'ai_enabled' => null, // null = auto (ai.default !== null); true = register & gate at runtime; false = never register
        'api_enabled' => false,
        'api_prefix' => 'api/ocr',
        'api_middleware' => ['api', 'auth:sanctum'],
        'signed_preview_ttl_minutes' => 15,
    ],

    'webhooks' => [
        'enabled' => false,
        'signing_secret' => env('OCR_WEBHOOK_SECRET'),
        'endpoints' => [], // [['url' => '...', 'events' => ['scan.completed', 'template.matched', 'record.committed']]]
        'max_retries' => 3,
        'rate_limit_per_minute' => 60,
    ],

    'security' => [
        'antivirus_hook' => null, // ?class-string<AntivirusScanner>
        'strip_metadata_on_archive' => true,
        'redact_logs' => true,
        'log_channel' => env('OCR_LOG_CHANNEL', 'stack'),
        'allowed_mime_types' => [
            'image/png',
            'image/jpeg',
            'image/bmp',
            'image/gif',
            'image/webp',
            'image/tiff',
            'image/heic',
            'image/heif',
            'application/pdf',
        ],
        'allow_container_uploads' => false, // v2.0: enables application/zip, message/rfc822, .docx
    ],

    'notifications' => [
        'channels' => ['database'],
        'template_drift_channels' => null, // null = inherit notifications.channels
        'batch_completed_channels' => null, // null = inherit notifications.channels
        'review_required_channels' => null, // null = inherit notifications.channels
        'date_trigger_channels' => null, // null = inherit notifications.channels
        'notifiable_resolver' => null, // ?callable(OcrTemplateDriftDetected): (object|iterable<object>|null)
        'batch_notifiable_resolver' => null, // ?callable(OcrBatch): (object|iterable<object>|null)
    ],

    'features' => [
        'templates' => true,
        'template_inheritance' => true,
        'template_drift_detection' => true,
        'impact_simulator' => true,
    ],
];
