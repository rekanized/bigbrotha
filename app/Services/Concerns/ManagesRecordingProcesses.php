<?php

namespace App\Services\Concerns;

use App\Models\Camera;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;
use Throwable;

trait ManagesRecordingProcesses
{
    use ReadsProcessArguments, ResolvesConfiguredBinaries;

    private function pidPath(Camera $camera): string
    {
        return $this->runtimeDirectory().'/camera-'.(int) $camera->getKey().'.pid';
    }

    private function metaPath(Camera $camera): string
    {
        return $this->runtimeDirectory().'/camera-'.(int) $camera->getKey().'.json';
    }

    private function logPath(Camera $camera): string
    {
        return $this->runtimeDirectory().'/camera-'.(int) $camera->getKey().'.log';
    }

    public function stop(Camera $camera): bool
    {
        $pids = array_values(array_unique(array_filter([
            $this->pid($camera),
            ...$this->matchingPids($camera),
        ])));

        foreach ($pids as $pid) {
            $this->stopProcess($camera, $pid);
        }

        File::delete([
            $this->pidPath($camera),
            $this->metaPath($camera),
        ]);

        return $pids !== [];
    }

    /**
     * @param  array{index: int|null, profile: array<string, string|null>, authenticated_uri: string, transport: string}|null  $source
     */
    public function isRunning(Camera $camera, ?array $source = null): bool
    {
        $pid = $this->pid($camera);

        if ($pid === null) {
            return false;
        }

        if (! $this->processMatchesExpectedInstance($camera, $pid)) {
            File::delete($this->pidPath($camera));

            return false;
        }

        if ($source === null) {
            return true;
        }

        $meta = $this->meta($camera);

        return is_array($meta)
            && hash_equals((string) ($meta['source_signature'] ?? ''), $this->sourceSignature($source));
    }

    private function pid(Camera $camera): ?int
    {
        $pidPath = $this->pidPath($camera);

        if (is_file($pidPath)) {
            $pid = (int) trim((string) file_get_contents($pidPath));

            if ($pid > 0 && $this->processMatchesExpectedInstance($camera, $pid)) {
                return $pid;
            }
        }

        $matchingPids = $this->matchingPids($camera);

        if ($matchingPids === []) {
            File::delete($pidPath);

            return null;
        }

        $pid = $matchingPids[0];
        File::ensureDirectoryExists($this->runtimeDirectory());
        File::put($pidPath, (string) $pid);

        return $pid > 0 ? $pid : null;
    }

    private function meta(Camera $camera): ?array
    {
        $metaPath = $this->metaPath($camera);

        if (! is_file($metaPath)) {
            return null;
        }

        $contents = file_get_contents($metaPath);

        if (! is_string($contents) || trim($contents) === '') {
            return null;
        }

        $decoded = json_decode($contents, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function processMatchesExpectedInstance(Camera $camera, int $pid): bool
    {
        $args = $this->readProcessArgs($pid);

        if ($args === null) {
            return false;
        }

        return $this->processArgsMatchExpectedInstance($camera, $args)
            && $this->processIsRunning($pid);
    }

    private function processArgsMatchExpectedInstance(Camera $camera, string $args): bool
    {
        return str_contains($args, (string) ($this->ffmpegBinary() ?? 'ffmpeg'))
            && str_contains($args, $this->outputPattern($camera));
    }

    /**
     * @return array<int>
     */
    private function matchingPids(Camera $camera): array
    {
        $process = new Process(['ps', '-eo', 'pid=,args=']);
        $process->setTimeout(3);
        $process->run();

        if (! $process->isSuccessful()) {
            return [];
        }

        $pids = [];

        foreach (preg_split('/\R/', trim($process->getOutput())) as $line) {
            if (! is_string($line) || trim($line) === '') {
                continue;
            }

            [$pid, $args] = array_pad(preg_split('/\s+/', trim($line), 2), 2, null);
            $resolvedPid = (int) ($pid ?? 0);

            if ($resolvedPid < 1 || ! is_string($args)) {
                continue;
            }

            if (! $this->processArgsMatchExpectedInstance($camera, $args)
                || ! $this->processIsRunning($resolvedPid)) {
                continue;
            }

            $pids[] = $resolvedPid;
        }

        sort($pids);

        return array_values(array_unique($pids));
    }

    private function collapseDuplicateProcesses(Camera $camera): void
    {
        $matchingPids = $this->matchingPids($camera);

        if ($matchingPids === []) {
            File::delete($this->pidPath($camera));

            return;
        }

        $primaryPid = $matchingPids[0];
        $pidFromFile = is_file($this->pidPath($camera)) ? (int) trim((string) file_get_contents($this->pidPath($camera))) : 0;

        if ($pidFromFile > 0 && in_array($pidFromFile, $matchingPids, true)) {
            $primaryPid = $pidFromFile;
        }

        foreach ($matchingPids as $pid) {
            if ($pid === $primaryPid) {
                continue;
            }

            $this->stopProcess($camera, $pid);
        }

        File::ensureDirectoryExists($this->runtimeDirectory());
        File::put($this->pidPath($camera), (string) $primaryPid);
    }

    /**
     * @return array<int>
     */
    private function runningCameraIds(): array
    {
        $process = new Process(['ps', '-eo', 'args=']);
        $process->setTimeout(3);
        $process->run();

        if (! $process->isSuccessful()) {
            return [];
        }

        $cameraIds = [];

        foreach (preg_split('/\R/', trim($process->getOutput())) as $args) {
            if (! is_string($args) || trim($args) === '') {
                continue;
            }

            if (! preg_match(self::PROCESS_PATTERN, $args, $matches)) {
                continue;
            }

            $cameraIds[] = (int) $matches[1];
        }

        sort($cameraIds);

        return array_values(array_unique($cameraIds));
    }

    private function processIsRunning(int $pid): bool
    {
        if ($pid < 1) {
            return false;
        }

        if (function_exists('posix_kill')) {
            return @posix_kill($pid, 0) || posix_get_last_error() === 1;
        }

        return is_dir('/proc/'.$pid);
    }

    private function syncLockKey(Camera $camera): string
    {
        return 'camera-recordings:'.self::MODE.'-segmenter:'.(int) $camera->getKey();
    }

    private function syncLockSeconds(): int
    {
        return max(15, min(180, (int) config('recording.lock_seconds', 180)));
    }

    /**
     * @param  array<int, string>  $command
     */
    private function shellJoin(array $command): string
    {
        return implode(' ', array_map(static fn (string $argument): string => escapeshellarg($argument), $command));
    }

    private function segmentFormat(): string
    {
        return match (strtolower(trim((string) config('recording.extension', 'mkv')))) {
            'mkv' => 'matroska',
            'mp4' => 'mp4',
            default => 'matroska',
        };
    }

    private function ffmpegBinary(): ?string
    {
        return $this->resolveBinary(config('ffmpeg.ffmpeg.binaries', []));
    }

    private function stopProcess(Camera $camera, int $pid): void
    {
        try {
            $process = new Process(['sh', '-lc', 'kill '.(int) $pid.' >/dev/null 2>&1 || true']);
            $process->setTimeout(10);
            $process->run();
        } catch (Throwable $exception) {
            Log::warning('Unable to stop a '.self::MODE.' recording segmenter process.', [
                'camera_id' => $camera->getKey(),
                'pid' => $pid,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
