<?php

namespace App\Services;

use App\Models\Camera;
use App\Services\Concerns\ManagesRecordingProcesses;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class MotionRecordingSegmenterService
{
    use ManagesRecordingProcesses;

    private const MODE = Camera::RECORDING_MODE_MOTION;

    private const PROCESS_PATTERN = '#/motion-recorders/camera-(\d+)/segments/%Y%m%d_%H%M%S-buffer\.[^\s]+#';

    public function enabled(): bool
    {
        return (bool) config('recording.motion.segmenter_enabled', true);
    }

    /**
     * @param  array{index: int|null, profile: array<string, string|null>, authenticated_uri: string, transport: string}  $source
     * @return array{started: bool, running: bool, pid: int|null}
     */
    public function syncCamera(Camera $camera, array $source): array
    {
        if (! $this->enabled()) {
            return [
                'started' => false,
                'running' => false,
                'pid' => null,
            ];
        }

        $lock = Cache::lock($this->syncLockKey($camera), $this->syncLockSeconds());

        if (! $lock->get()) {
            return [
                'started' => false,
                'running' => $this->isRunning($camera, $source),
                'pid' => $this->pid($camera),
            ];
        }

        try {
            $this->collapseDuplicateProcesses($camera);

            $started = false;

            if (! $this->isRunning($camera, $source)) {
                $previousMeta = $this->meta($camera);
                $preserveSegments = is_array($previousMeta)
                    && hash_equals((string) ($previousMeta['source_signature'] ?? ''), $this->sourceSignature($source));
                $this->stop($camera);
                $this->start($camera, $source, $preserveSegments);
                $started = true;

                $startupDelayMs = max(0, (int) config('recording.motion.startup_delay_ms', 150));

                if ($startupDelayMs > 0) {
                    usleep($startupDelayMs * 1000);
                }
            }

            return [
                'started' => $started,
                'running' => $this->isRunning($camera, $source),
                'pid' => $this->pid($camera),
            ];
        } finally {
            $lock->release();
        }
    }

    public function stopUnmanagedRecorders(): int
    {
        if (! $this->enabled()) {
            return 0;
        }

        $runtimeDirectory = $this->runtimeDirectory();

        if (! is_dir($runtimeDirectory)) {
            return 0;
        }

        $stopped = 0;

        $cameraIds = [];

        foreach (File::glob($runtimeDirectory.'/camera-*.json') as $metaPath) {
            if (preg_match('/camera-(\d+)\.json$/', $metaPath, $matches)) {
                $cameraIds[] = (int) $matches[1];
            }
        }

        $cameraIds = array_values(array_unique(array_merge($cameraIds, $this->runningCameraIds())));

        foreach ($cameraIds as $cameraId) {
            $camera = Camera::query()->find($cameraId);

            if ($camera instanceof Camera
                && $camera->is_enabled
                && $camera->supports_rtsp
                && $camera->recording_mode === self::MODE) {
                continue;
            }

            $legacyCamera = new Camera;
            $legacyCamera->id = $cameraId;
            $legacyCamera->exists = true;

            if ($this->stop($legacyCamera)) {
                $stopped++;
            }
        }

        return $stopped;
    }

    /**
     * @return array<int, array{path: string, started_at: Carbon, ended_at: Carbon}>
     */
    public function closedSegmentsSince(Camera $camera, ?Carbon $after = null, bool $recorderRunning = true, ?int $limit = null): array
    {
        return $this->segmentRows($camera, $recorderRunning, $after, $limit);
    }

    /**
     * @return array<int, array{path: string, started_at: Carbon, ended_at: Carbon}>
     */
    public function segmentsForWindow(Camera $camera, Carbon $windowStart, Carbon $windowEnd, bool $recorderRunning = true): array
    {
        return array_values(array_filter(
            $this->segmentRows($camera, $recorderRunning),
            static fn (array $segment): bool => $segment['ended_at']->greaterThan($windowStart)
                && $segment['started_at']->lessThan($windowEnd),
        ));
    }

    public function pruneSegments(Camera $camera, ?Carbon $keepFrom = null, bool $recorderRunning = true): int
    {
        $segments = $this->segmentRows($camera, $recorderRunning);

        if ($segments === []) {
            return 0;
        }

        $keepFrom = ($keepFrom ?? now()->utc()->subSeconds($this->idleBufferSeconds()))->copy()->utc();
        $deleted = 0;

        foreach ($segments as $segment) {
            if ($segment['ended_at']->greaterThan($keepFrom)) {
                continue;
            }

            if (@unlink($segment['path'])) {
                $deleted++;
            }
        }

        return $deleted;
    }

    private function runtimeDirectory(): string
    {
        return rtrim((string) config('recording.motion.runtime_dir', storage_path('app/private/motion-recorders')), '/');
    }

    private function cameraDirectory(Camera $camera): string
    {
        return $this->runtimeDirectory().'/camera-'.(int) $camera->getKey();
    }

    private function segmentDirectory(Camera $camera): string
    {
        return $this->cameraDirectory($camera).'/segments';
    }

    private function outputPattern(Camera $camera): string
    {
        return $this->segmentDirectory($camera).'/%Y%m%d_%H%M%S-buffer.'.trim((string) config('recording.extension', 'mkv'));
    }

    /**
     * @param  array{index: int|null, profile: array<string, string|null>, authenticated_uri: string, transport: string}  $source
     */
    private function start(Camera $camera, array $source, bool $preserveSegments = false): void
    {
        $ffmpegBinary = $this->ffmpegBinary();
        $fpsMode = trim((string) config('ffmpeg.recording.fps_mode', 'passthrough'));
        $avoidNegativeTs = trim((string) config('ffmpeg.recording.avoid_negative_ts', 'make_zero'));

        if ($ffmpegBinary === null) {
            throw new RuntimeException('ffmpeg is not available on this host. Check the recorder stack configuration first.');
        }

        File::ensureDirectoryExists($this->runtimeDirectory());
        File::ensureDirectoryExists($this->cameraDirectory($camera));
        @chmod($this->runtimeDirectory(), 02775);
        @chmod($this->cameraDirectory($camera), 02775);
        // A process/container restart must not erase unexamined footage. Clear
        // the old buffer when its capture source or segmentation settings changed.
        if (! $preserveSegments) {
            File::deleteDirectory($this->segmentDirectory($camera));
        }
        File::ensureDirectoryExists($this->segmentDirectory($camera));
        @chmod($this->segmentDirectory($camera), 02775);
        File::append($this->logPath($camera), '');
        @chmod($this->logPath($camera), 0664);

        $command = [
            $ffmpegBinary,
            '-nostdin',
            '-hide_banner',
            '-loglevel',
            'error',
            '-rtsp_transport',
            $source['transport'],
            '-thread_queue_size',
            (string) config('ffmpeg.recording.thread_queue_size', 1024),
            '-timeout',
            (string) config('ffmpeg.recording.rw_timeout', 20000000),
            '-rtbufsize',
            (string) config('ffmpeg.recording.rtbufsize', '128M'),
            '-fflags',
            (string) config('ffmpeg.recording.input_fflags', '+genpts+discardcorrupt'),
            '-use_wallclock_as_timestamps',
            config('ffmpeg.recording.use_wallclock_timestamps', true) ? '1' : '0',
            '-probesize',
            (string) config('ffmpeg.recording.input_probe_size', 262144),
            '-analyzeduration',
            (string) config('ffmpeg.recording.input_analyze_duration', 1000000),
            '-i',
            $source['authenticated_uri'],
            '-map',
            '0:v:0',
            '-map',
            '0:a:0?',
            '-sn',
            '-dn',
            '-fps_mode',
            $fpsMode !== '' ? $fpsMode : 'passthrough',
            '-avoid_negative_ts',
            $avoidNegativeTs !== '' ? $avoidNegativeTs : 'make_zero',
            '-c',
            'copy',
            '-copyinkf',
            '-max_muxing_queue_size',
            (string) config('ffmpeg.recording.max_muxing_queue_size', 1024),
            '-flush_packets',
            '1',
            '-f',
            'segment',
            '-segment_time',
            (string) $this->segmentSeconds(),
            '-segment_atclocktime',
            '1',
            '-segment_time_delta',
            $this->segmentTimeDelta(),
            '-reset_timestamps',
            '1',
            '-strftime',
            '1',
            '-segment_format',
            $this->segmentFormat(),
            '-segment_format_options',
            $this->segmentFormat() === 'matroska' ? 'flush_packets=1:cluster_time_limit=250' : 'flush_packets=1',
            $this->outputPattern($camera),
        ];

        $shellCommand = sprintf(
            'export TZ=UTC; export FFMPEG_FAKE_NOW_UTC=%s; nohup %s >> %s 2>&1 & echo $!',
            escapeshellarg(now()->utc()->format('Ymd_His')),
            $this->shellJoin($command),
            escapeshellarg($this->logPath($camera)),
        );

        $process = new Process(['sh', '-lc', $shellCommand]);
        $process->setTimeout(15);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException('Unable to start the motion recording segmenter: '.trim($process->getErrorOutput() ?: $process->getOutput()));
        }

        $pid = (int) trim($process->getOutput());

        if ($pid > 0) {
            File::put($this->pidPath($camera), (string) $pid);
            @chmod($this->pidPath($camera), 0664);
        }

        File::put($this->metaPath($camera), json_encode([
            'camera_id' => (int) $camera->getKey(),
            'source_index' => $source['index'],
            'source_signature' => $this->sourceSignature($source),
            'output_pattern' => $this->outputPattern($camera),
            'started_at' => now()->utc()->toIso8601String(),
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        @chmod($this->metaPath($camera), 0664);
    }

    /**
     * @param  array{index: int|null, profile: array<string, string|null>, authenticated_uri: string, transport: string}  $source
     */
    private function sourceSignature(array $source): string
    {
        return hash('sha256', json_encode([
            'index' => $source['index'],
            'uri' => $source['authenticated_uri'],
            'transport' => $source['transport'],
            'segment_seconds' => $this->segmentSeconds(),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<int, string>
     */
    private function segmentFiles(Camera $camera): array
    {
        $directory = $this->segmentDirectory($camera);

        if (! is_dir($directory)) {
            return [];
        }

        $files = File::glob($directory.'/*.'.trim((string) config('recording.extension', 'mkv')));
        sort($files);

        return $files;
    }

    /**
     * @return array<int, array{path: string, started_at: Carbon, ended_at: Carbon}>
     */
    private function segmentRows(Camera $camera, bool $recorderRunning, ?Carbon $after = null, ?int $limit = null): array
    {
        $files = $this->segmentFiles($camera);

        if ($files === []) {
            return [];
        }

        $rows = [];
        $afterStamp = $after?->copy()->utc()->format('Ymd_His');

        foreach ($files as $index => $path) {
            $isLast = $index === array_key_last($files);

            if ($recorderRunning && $isLast) {
                continue;
            }

            // Segment names sort chronologically. Avoid constructing timestamp
            // objects for the already examined portion of a large buffer.
            if ($afterStamp !== null && strcmp(substr(basename($path), 0, 15), $afterStamp) <= 0) {
                continue;
            }

            $startedAt = $this->timestampFromSegmentPath($path);

            if (! $startedAt instanceof Carbon) {
                continue;
            }

            $nextStartedAt = isset($files[$index + 1]) ? $this->timestampFromSegmentPath($files[$index + 1]) : null;
            $endedAt = $nextStartedAt instanceof Carbon
                ? $nextStartedAt->copy()->utc()->startOfSecond()
                : $startedAt->copy()->addSeconds($this->segmentSeconds());

            $rows[] = [
                'path' => $path,
                'started_at' => $startedAt,
                'ended_at' => $endedAt,
            ];

            if ($limit !== null && count($rows) >= max(1, $limit)) {
                break;
            }
        }

        return $rows;
    }

    private function timestampFromSegmentPath(string $path): ?Carbon
    {
        if (! preg_match('/(\d{8}_\d{6})-buffer\.[^.]+$/', basename($path), $matches)) {
            return null;
        }

        try {
            return Carbon::createFromFormat('Ymd_His', $matches[1], 'UTC')->utc()->startOfSecond();
        } catch (Throwable) {
            return null;
        }
    }

    private function segmentSeconds(): int
    {
        return max(1, (int) config('recording.motion.segment_seconds', 1));
    }

    private function idleBufferSeconds(): int
    {
        return max(30, (int) config('recording.motion.idle_buffer_seconds', 180));
    }

    private function segmentTimeDelta(): string
    {
        $value = max(0, (float) config('recording.motion.segment_time_delta', config('recording.continuous.segment_time_delta', 0.05)));

        return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
    }
}
