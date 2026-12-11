<?php

namespace App\Services\DatabaseBackup;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Thin, memory safe wrapper around Symfony Process.
 *
 * Commands are always executed as argument arrays (never through a shell) so
 * user supplied values can never be interpreted as shell syntax. Standard
 * output can be streamed straight to a file, which keeps large dumps out of
 * PHP memory.
 */
class ProcessRunner
{
    /**
     * Execute a command and optionally stream its output to a file.
     *
     * @param  list<string>  $command
     * @param  array<string, string>  $environment
     */
    public function run(
        array $command,
        array $environment = [],
        ?string $stdinPath = null,
        ?string $stdoutPath = null,
        ?int $timeout = null,
    ): ProcessResult {
        $timeout ??= (int) config('database-backup.timeouts.backup', 3600);

        if ($stdoutPath !== null) {
            $this->ensureDirectoryExists(dirname($stdoutPath));
        }

        $this->useWritableProcessTempDirectory();

        $process = new Process($command, base_path(), $environment, null, $timeout);
        $process->setTimeout($timeout);

        $stdinHandle = null;
        $stdoutHandle = null;

        if ($stdinPath !== null) {
            $stdinHandle = @fopen($stdinPath, 'rb');

            if ($stdinHandle === false) {
                throw new BackupException('The SQL file could not be opened for reading.');
            }

            $process->setInput($stdinHandle);
        }

        if ($stdoutPath !== null) {
            $stdoutHandle = @fopen($stdoutPath, 'wb');

            if ($stdoutHandle === false) {
                throw new BackupException('The backup file could not be opened for writing.');
            }
        }

        $output = '';
        $errorOutput = '';

        try {
            $process->start(function (string $type, string $buffer) use ($stdoutHandle, &$output, &$errorOutput): void {
                if ($type === Process::OUT) {
                    if ($stdoutHandle !== null) {
                        if (fwrite($stdoutHandle, $buffer) === false) {
                            throw new BackupException('Writing the backup file failed. Check the available disk space.');
                        }
                    } elseif (strlen($output) < 65536) {
                        $output .= $buffer;
                    }

                    return;
                }

                if (strlen($errorOutput) < 65536) {
                    $errorOutput .= $buffer;
                }
            });

            $process->wait();
        } catch (ProcessTimedOutException) {
            $process->stop(1);

            throw new BackupException("The database process exceeded the {$timeout} second timeout and was stopped.");
        } catch (BackupException $exception) {
            $process->stop(1);

            throw $exception;
        } catch (Throwable $exception) {
            $process->stop(1);

            throw new BackupException('The database process could not be executed: '.$exception->getMessage());
        } finally {
            if (is_resource($stdoutHandle)) {
                fclose($stdoutHandle);
            }

            if (is_resource($stdinHandle)) {
                fclose($stdinHandle);
            }
        }

        return new ProcessResult(
            exitCode: (int) $process->getExitCode(),
            output: $output,
            errorOutput: $errorOutput,
        );
    }

    private function ensureDirectoryExists(string $directory): void
    {
        if ($directory === '' || is_dir($directory)) {
            return;
        }

        if (! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new BackupException('The backup directory could not be created.');
        }
    }

    /**
     * Point the PHP process temp directory at a guaranteed-writable location
     * before spawning a process.
     *
     * On Windows, Symfony's WindowsPipes creates `sf_proc_XX.lock` files in
     * `sys_get_temp_dir()`. When the serving PHP process (Herd/service/web
     * server) has no writable TMP/TEMP, that resolves to C:\WINDOWS and the
     * dump/restore dies with "A temporary file could not be opened...". PHP
     * resolves `sys_get_temp_dir()` from the TMP/TEMP environment variables at
     * call time, so repointing them here fixes every later process spawn.
     */
    private function useWritableProcessTempDirectory(): void
    {
        $candidates = array_values(array_filter([
            (string) config('database-backup.process_temp_dir', ''),
            storage_path('framework/cache/db-processes'),
            (string) sys_get_temp_dir(),
        ]));

        foreach ($candidates as $candidate) {
            try {
                $this->ensureDirectoryExists($candidate);
            } catch (BackupException) {
                continue;
            }

            if (! $this->isUsableTempDirectory($candidate)) {
                continue;
            }

            $normalized = rtrim($candidate, '\\/');

            if ($normalized === rtrim((string) sys_get_temp_dir(), '\\/')) {
                return; // Already writable; nothing to repoint.
            }

            // sys_get_temp_dir() honours the sys_temp_dir ini first, then the
            // TMP/TEMP environment variables — cover both so the Symfony pipes
            // always resolve to the writable directory.
            @ini_set('sys_temp_dir', $normalized);
            putenv('TMP='.$normalized);
            putenv('TEMP='.$normalized);
            $_ENV['TMP'] = $normalized;
            $_ENV['TEMP'] = $normalized;
            $_SERVER['TMP'] = $normalized;
            $_SERVER['TEMP'] = $normalized;

            return;
        }
    }

    /**
     * A real write probe: Windows is_writable() can report true for
     * ACL-restricted directories such as C:\WINDOWS.
     */
    private function isUsableTempDirectory(string $directory): bool
    {
        if (! is_dir($directory)) {
            return false;
        }

        $probe = @tempnam($directory, 'sf_probe');

        if ($probe === false || ! str_starts_with($probe, rtrim($directory, '\\/'))) {
            return false;
        }

        @unlink($probe);

        return true;
    }
}
