<?php

namespace App\Services\Concerns;

use Symfony\Component\Process\Process;

trait ReadsProcessArguments
{
    private function readProcessArgs(int $pid): ?string
    {
        if ($pid < 1) {
            return null;
        }

        $procPath = '/proc/'.$pid.'/cmdline';

        if (is_file($procPath) && is_readable($procPath)) {
            $contents = file_get_contents($procPath);

            if (is_string($contents) && $contents !== '') {
                return str_replace("\0", ' ', trim($contents));
            }
        }

        $process = new Process(['ps', '-p', (string) $pid, '-o', 'args=']);
        $process->setTimeout(2);
        $process->run();

        if (! $process->isSuccessful()) {
            return null;
        }

        $args = trim($process->getOutput());

        return $args !== '' ? $args : null;
    }
}
