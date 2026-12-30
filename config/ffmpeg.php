<?php

$binaryCandidates = static function (string $name): array {
    $configured = env(strtoupper($name).'_BINARIES');
    if (is_string($configured)) {
        $candidates = array_values(array_filter(array_map('trim', explode(',', $configured))));
        if ($candidates !== []) {
            return $candidates;
        }
    }

    return array_values(array_filter([
        is_executable('/usr/bin/'.$name) ? '/usr/bin/'.$name : null,
        is_executable('/usr/local/bin/'.$name) ? '/usr/local/bin/'.$name : null,
        $name,
    ]));
};

$cameraIds = static fn (string $key): array => array_values(array_unique(array_filter(array_map(
    static fn (string $value): int|false => filter_var(trim($value), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]),
    explode(',', (string) env($key, '')),
))));

return [
    'temporary_directory' => env('FFMPEG_TEMPORARY_DIRECTORY', storage_path('app/private/ffmpeg-temp')),

    'ffmpeg' => [
        'binaries' => $binaryCandidates('ffmpeg'),
        'threads' => max(1, (int) env('FFMPEG_THREADS', 2)),
    ],

    'ffprobe' => [
        'binaries' => $binaryCandidates('ffprobe'),
    ],

    'streaming' => [
        'rw_timeout' => max(1000000, (int) env('FFMPEG_STREAM_RW_TIMEOUT', 10000000)),
        'input_probe_size' => max(1024, (int) env('FFMPEG_STREAM_PROBE_SIZE', 131072)),
        'input_analyze_duration' => max(0, (int) env('FFMPEG_STREAM_ANALYZE_DURATION', 1000000)),
    ],

    'recording' => [
        'rw_timeout' => max(1000000, (int) env('FFMPEG_RECORDING_RW_TIMEOUT', env('FFMPEG_STREAM_RW_TIMEOUT', 20000000))),
        'thread_queue_size' => max(8, (int) env('FFMPEG_RECORDING_THREAD_QUEUE_SIZE', 1024)),
        'rtbufsize' => (string) env('FFMPEG_RECORDING_RTBUF_SIZE', '128M'),
        'input_probe_size' => max(1024, (int) env('FFMPEG_RECORDING_PROBE_SIZE', 262144)),
        'input_analyze_duration' => max(0, (int) env('FFMPEG_RECORDING_ANALYZE_DURATION', 1000000)),
        'input_fflags' => trim((string) env('FFMPEG_RECORDING_INPUT_FFLAGS', '+genpts+discardcorrupt')),
        'use_wallclock_timestamps' => filter_var(env('FFMPEG_RECORDING_USE_WALLCLOCK_TIMESTAMPS', true), FILTER_VALIDATE_BOOL),
        'fps_mode' => trim((string) env('FFMPEG_RECORDING_FPS_MODE', 'passthrough')),
        'avoid_negative_ts' => trim((string) env('FFMPEG_RECORDING_AVOID_NEGATIVE_TS', 'make_zero')),
        'max_muxing_queue_size' => max(32, (int) env('FFMPEG_RECORDING_MAX_MUXING_QUEUE_SIZE', 1024)),
    ],

    'live' => [
        'rw_timeout' => max(1000000, (int) env('FFMPEG_LIVE_RW_TIMEOUT', env('FFMPEG_STREAM_RW_TIMEOUT', 10000000))),
        'thread_queue_size' => max(8, (int) env('FFMPEG_LIVE_THREAD_QUEUE_SIZE', 1024)),
        'rtbufsize' => (string) env('FFMPEG_LIVE_RTBUF_SIZE', '64M'),
        'input_probe_size' => max(1024, (int) env('FFMPEG_LIVE_PROBE_SIZE', 131072)),
        'input_analyze_duration' => max(0, (int) env('FFMPEG_LIVE_ANALYZE_DURATION', 1000000)),
        'input_fflags' => trim((string) env('FFMPEG_LIVE_INPUT_FFLAGS', '+genpts+discardcorrupt')),
        // Preserve RTP timing; local packet arrival can be bursty even for a
        // perfectly paced source. Wall-clock repair is an explicit override.
        'use_wallclock_timestamps' => filter_var(env('FFMPEG_LIVE_USE_WALLCLOCK_TIMESTAMPS', false), FILTER_VALIDATE_BOOL),
        'fps_mode' => trim((string) env('FFMPEG_LIVE_FPS_MODE', 'passthrough')),
        'avoid_negative_ts' => trim((string) env('FFMPEG_LIVE_AVOID_NEGATIVE_TS', 'make_zero')),
        'max_muxing_queue_size' => max(32, (int) env('FFMPEG_LIVE_MAX_MUXING_QUEUE_SIZE', 1024)),
        // A positive bound is essential: zero allows unlimited interleaving waits.
        'max_interleave_delta' => max(1, (int) env('FFMPEG_LIVE_MAX_INTERLEAVE_DELTA', 100000)),
        'audio_resample' => trim((string) env('FFMPEG_LIVE_AUDIO_RESAMPLE', 'aresample=async=1000:min_hard_comp=0.100:first_pts=0')),
        'wall_fps' => max(1, (int) env('FFMPEG_LIVE_WALL_FPS', 4)),
        'wall_mjpeg_quality' => min(31, max(2, (int) env('FFMPEG_LIVE_WALL_MJPEG_QUALITY', 7))),
        'relay_fragment_duration' => max(100000, (int) env('FFMPEG_LIVE_RELAY_FRAGMENT_DURATION', 500000)),
    ],

    'relay_source' => [
        'max_interleave_delta' => max(1, (int) env('FFMPEG_RELAY_SOURCE_MAX_INTERLEAVE_DELTA', 100000)),
        // RTP audio packetization has its own buffer in addition to muxer
        // interleaving. FFmpeg otherwise batches quiet AAC for up to 0.7s.
        'mux_delay' => max(0, (float) env('FFMPEG_RELAY_SOURCE_MUX_DELAY', 0.1)),
        'use_wallclock_timestamps' => filter_var(env('FFMPEG_RELAY_SOURCE_USE_WALLCLOCK_TIMESTAMPS', false), FILTER_VALIDATE_BOOL),
        'wallclock_camera_ids' => $cameraIds('FFMPEG_RELAY_SOURCE_WALLCLOCK_CAMERA_IDS'),
        'clock_repair_camera_ids' => $cameraIds('FFMPEG_RELAY_SOURCE_CLOCK_REPAIR_CAMERA_IDS'),
    ],

    'playback' => [
        'audio_bitrate' => (string) env('FFMPEG_PLAYBACK_AUDIO_BITRATE', '96k'),
        'fragment_duration' => max(100000, (int) env('FFMPEG_PLAYBACK_FRAGMENT_DURATION', env('FFMPEG_LIVE_RELAY_FRAGMENT_DURATION', 500000))),
        'input_fflags' => trim((string) env('FFMPEG_PLAYBACK_INPUT_FFLAGS', '+genpts+discardcorrupt')),
        'audio_resample' => trim((string) env('FFMPEG_PLAYBACK_AUDIO_RESAMPLE', 'aresample=async=1000:min_hard_comp=0.100:first_pts=0,asetpts=N/SR/TB')),
        'fps_mode' => trim((string) env('FFMPEG_PLAYBACK_FPS_MODE', 'passthrough')),
        'avoid_negative_ts' => trim((string) env('FFMPEG_PLAYBACK_AVOID_NEGATIVE_TS', 'make_zero')),
        'max_muxing_queue_size' => max(32, (int) env('FFMPEG_PLAYBACK_MAX_MUXING_QUEUE_SIZE', 1024)),
    ],
];
