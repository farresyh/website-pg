<?php

/*
 * ADR-148: PekanClip platform providers, one driver per platform. Null means the platform is
 * not available yet: submissions on it are refused with `platform_unavailable`.
 * `fake` (FakeClipPlatform) is for tests and local development and is refused in production.
 * `tiktok` (Login Kit + Display API, PR 7): set only where the TikTok app may be used (Sandbox
 * locally; production after App Review, consent addendum C1). `youtube` (Google OAuth + Data API): set, it
 * serves test clippers only until the panel switch opens it (2026-12-23 addendum, Y10).
 */
return [
    'drivers' => [
        'tiktok' => env('CLIP_TIKTOK_DRIVER'),
        'youtube' => env('CLIP_YOUTUBE_DRIVER'),
    ],
];
