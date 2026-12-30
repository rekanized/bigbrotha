<?php

namespace Tests\Unit;

use App\Services\CameraLiveStreamService;
use Tests\TestCase;

class RecordingBinaryTest extends TestCase
{
    public function test_it_resolves_an_executable_from_the_configured_path(): void
    {
        config()->set('ffmpeg.ffmpeg.binaries', ['  '.PHP_BINARY.'  ']);

        $this->assertSame(PHP_BINARY, app(CameraLiveStreamService::class)->ffmpegBinary());
    }

    public function test_it_ignores_missing_or_non_executable_files(): void
    {
        config()->set('ffmpeg.ffmpeg.binaries', [__FILE__, storage_path('missing-ffmpeg')]);

        $this->assertNull(app(CameraLiveStreamService::class)->ffmpegBinary());
    }

    public function test_it_falls_back_to_the_next_binary_on_the_search_path(): void
    {
        config()->set('ffmpeg.ffmpeg.binaries', [null, '', 'not-a-real-ffmpeg', 'php']);

        $this->assertSame(PHP_BINARY, realpath(app(CameraLiveStreamService::class)->ffmpegBinary()));
    }
}
