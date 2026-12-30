<?php

namespace App\Services\Concerns;

use Symfony\Component\Process\Process;
use Throwable;

trait BuildsPlaybackVideo
{
    /**
     * @return array<int, string>
     */
    private function playbackVideoArguments(string $inputPath, int $gop): array
    {
        if ($this->canCopyPlaybackVideo($inputPath)) {
            return [
                '-c:v',
                'copy',
                '-copyinkf',
            ];
        }

        $outputFps = max(10, (int) config('recording.review_assets.playback_fps', 20));
        $gop = max($gop, $outputFps * 2);

        return [
            '-vf',
            'fps='.$outputFps.',setsar=1',
            '-fps_mode',
            'cfr',
            '-c:v',
            'libx264',
            '-preset',
            (string) config('recording.review_assets.playback_preset', 'medium'),
            '-profile:v',
            'main',
            '-level:v',
            '4.0',
            '-pix_fmt',
            'yuv420p',
            '-crf',
            (string) max(18, (int) config('recording.review_assets.playback_video_crf', 26)),
            '-maxrate',
            (string) config('recording.review_assets.playback_video_max_bitrate', '1500k'),
            '-bufsize',
            (string) config('recording.review_assets.playback_video_buffer_size', '3000k'),
            '-x264-params',
            'nal-hrd=vbr:force-cfr=1',
            '-g',
            (string) $gop,
            '-keyint_min',
            (string) $gop,
            '-sc_threshold',
            '0',
        ];
    }

    private function recordingVideoDtsAreStrictlyIncreasing(string $absolutePath): bool
    {
        $ffprobeBinary = $this->resolveBinary(config('ffmpeg.ffprobe.binaries', []));

        if ($ffprobeBinary === null || ! is_file($absolutePath)) {
            return false;
        }

        try {
            $process = new Process([
                $ffprobeBinary,
                '-v',
                'error',
                '-select_streams',
                'v:0',
                '-show_entries',
                'packet=dts',
                '-of',
                'csv=p=0',
                $absolutePath,
            ]);
            $process->setTimeout(10);
            $process->run();

            if (! $process->isSuccessful()) {
                return false;
            }

            $previousDts = null;
            $packetCount = 0;

            foreach (preg_split('/\R/', trim($process->getOutput())) ?: [] as $value) {
                $value = trim($value);

                if ($value === '' || preg_match('/^-?\d+$/', $value) !== 1) {
                    return false;
                }

                $dts = (int) $value;

                if ($previousDts !== null && $dts <= $previousDts) {
                    return false;
                }

                $previousDts = $dts;
                $packetCount++;
            }

            return $packetCount >= 2;
        } catch (Throwable) {
            return false;
        }
    }

    private function recordingStreamCodec(string $absolutePath, string $streamSelector): ?string
    {
        $ffprobeBinary = $this->resolveBinary(config('ffmpeg.ffprobe.binaries', []));

        if ($ffprobeBinary === null || ! is_file($absolutePath)) {
            return null;
        }

        try {
            $process = new Process([
                $ffprobeBinary,
                '-v',
                'error',
                '-select_streams',
                $streamSelector,
                '-show_entries',
                'stream=codec_name',
                '-of',
                'default=noprint_wrappers=1:nokey=1',
                $absolutePath,
            ]);
            $process->setTimeout(5);
            $process->run();

            if (! $process->isSuccessful()) {
                return null;
            }

            $codec = strtolower(trim($process->getOutput()));

            return $codec !== '' ? $codec : null;
        } catch (Throwable) {
            return null;
        }
    }
}
