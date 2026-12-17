<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Streaming Infrastructure Driver
    |--------------------------------------------------------------------------
    |
    | Real-time video ingestion & distribution driver. LiveKit is the primary
    | WebRTC SFU driver supporting concurrent mobile broadcasters, sub-second
    | latency, adaptive simulcast, signed access tokens, webhooks, and optional
    | room-composite Egress recording when a broadcaster consents to replay.
    |
    */
    'driver' => env('PULSE_STREAMING_DRIVER', 'livekit'),

    'livekit' => [
        // WebSocket URL clients connect to (e.g. wss://your-project.livekit.cloud or ws://192.168.x.x:7880)
        'ws_url' => env('LIVEKIT_WS_URL', ''),
        // HTTP API endpoint for server-to-server RoomService / Egress calls (defaults to ws_url rewritten to http/https)
        'api_url' => env('LIVEKIT_API_URL', ''),
        'api_key' => env('LIVEKIT_API_KEY', ''),
        'api_secret' => env('LIVEKIT_API_SECRET', ''),
        'token_ttl_seconds' => (int) env('LIVEKIT_TOKEN_TTL_SECONDS', 3600),
        'egress_enabled' => (bool) env('LIVEKIT_EGRESS_ENABLED', false),
        'egress_s3_bucket' => env('LIVEKIT_EGRESS_S3_BUCKET', ''),
        'egress_s3_region' => env('LIVEKIT_EGRESS_S3_REGION', 'us-east-1'),
        'egress_s3_access_key' => env('LIVEKIT_EGRESS_S3_ACCESS_KEY', ''),
        'egress_s3_secret' => env('LIVEKIT_EGRESS_S3_SECRET', ''),
        'egress_public_base_url' => env('LIVEKIT_EGRESS_PUBLIC_BASE_URL', ''),
    ],

    /*
    |--------------------------------------------------------------------------
    | Broadcast Lifecycle & Resource Controls
    |--------------------------------------------------------------------------
    */
    'streams' => [
        // Mark an active stream as failed/ended if broadcaster heartbeat stops arriving
        'heartbeat_timeout_seconds' => (int) env('PULSE_STREAM_HEARTBEAT_TIMEOUT', 90),
        // Drop viewer sessions that stopped sending heartbeats
        'viewer_timeout_seconds' => (int) env('PULSE_VIEWER_HEARTBEAT_TIMEOUT', 60),
        // Prevent a single user from holding multiple concurrent broadcasts in the same event
        'allow_duplicate_broadcaster' => (bool) env('PULSE_ALLOW_DUPLICATE_BROADCASTER', false),
        'default_max_concurrent' => (int) env('PULSE_DEFAULT_MAX_CONCURRENT_STREAMS', 25),
    ],

    /*
    |--------------------------------------------------------------------------
    | Event Moments Upload Controls
    |--------------------------------------------------------------------------
    */
    'moments' => [
        'max_image_kb' => (int) env('PULSE_MAX_IMAGE_KB', 15360), // 15 MB
        'max_video_kb' => (int) env('PULSE_MAX_VIDEO_KB', 61440), // 60 MB
        'max_video_seconds' => (int) env('PULSE_MAX_VIDEO_SECONDS', 90),
        'signed_media_ttl_minutes' => (int) env('PULSE_SIGNED_MEDIA_TTL_MINUTES', 180),
    ],

    /*
    |--------------------------------------------------------------------------
    | Default Authorization Policies (per-event configurable in event_pulse_settings)
    |--------------------------------------------------------------------------
    |
    | broadcast_policy: verified_attendees | ticket_holders | organizer_only | open
    | moment_upload_policy: verified_attendees | ticket_holders | organizer_only | open
    | viewing_policy: public | ticket_holders | verified_attendees
    |
    */
    'defaults' => [
        'broadcast_policy' => env('PULSE_DEFAULT_BROADCAST_POLICY', 'verified_attendees'),
        'moment_upload_policy' => env('PULSE_DEFAULT_MOMENT_UPLOAD_POLICY', 'ticket_holders'),
        'viewing_policy' => env('PULSE_DEFAULT_VIEWING_POLICY', 'public'),
    ],
];
