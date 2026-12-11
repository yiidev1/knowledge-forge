<?php

declare(strict_types=1);

namespace App\Training\Infrastructure;

use DateTimeImmutable;

use function dirname;
use function fclose;
use function filesize;
use function flock;
use function fopen;
use function fread;
use function fwrite;
use function is_dir;
use function is_executable;
use function is_file;
use function is_numeric;
use function is_resource;
use function microtime;
use function mkdir;
use function preg_match;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function rename;
use function round;
use function rtrim;
use function stream_get_contents;
use function stream_set_blocking;
use function strlen;
use function trim;
use function unlink;
use function usleep;

use const LOCK_EX;
use const LOCK_UN;

/**
 * The private files of training call recordings: one WebM/Opus file per recorded call, under
 * AI_TRAINING_RECORDING_DIR (default `@runtime/ai-training-recordings`, never under public/), named
 * `<yyyy-mm>/<attempt public id>-<call>.webm`.
 *
 * The page records with MediaRecorder and sends the file in parts as it grows (every few seconds), so a long call is
 * never held in the browser and a dropped page loses at most the last part. The parts of ONE recording are one
 * continuous WebM stream: appended in order they form a valid file. Two calls are never joined — each is its own file.
 * When a call ends the file is checked (it must start as WebM) and, when ffmpeg is available (FFMPEG_BINARY, as the
 * Audio to Text module already uses), remuxed without re-encoding so players can show its length and seek in it.
 *
 * Every path comes from {@see pathFor()}, which accepts only names this class builds: a tampered database value
 * cannot address anything outside the directory.
 */
final readonly class CallRecordingStore
{
    private const NAME = '/\A\d{4}-\d{2}\/[0-9a-f]{32}-\d{1,4}\.webm\z/';
    private const EBML = "\x1A\x45\xDF\xA3";
    private const TIMEOUT_SECONDS = 30;

    public function __construct(
        private string $directory,
        private string $ffmpegBinary = '/usr/bin/ffmpeg',
        private string $ffprobeBinary = '/usr/bin/ffprobe',
    ) {}

    public static function fileNameFor(DateTimeImmutable $at, string $attemptPublicId, int $call): string
    {
        return $at->format('Y-m') . '/' . $attemptPublicId . '-' . $call . '.webm';
    }

    public function pathFor(string $fileName): ?string
    {
        return preg_match(self::NAME, $fileName) === 1 ? rtrim($this->directory, '/') . '/' . $fileName : null;
    }

    /** Adds the next part of a recording to its file (created on the first part). */
    public function append(string $fileName, string $bytes): bool
    {
        $path = $this->pathFor($fileName);

        if ($path === null || $bytes === '') {
            return false;
        }

        $dir = dirname($path);

        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            return false;
        }

        $handle = @fopen($path, 'ab');

        if ($handle === false) {
            return false;
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                return false;
            }

            $written = fwrite($handle, $bytes);
            flock($handle, LOCK_UN);

            return $written === strlen($bytes);
        } finally {
            fclose($handle);
        }
    }

    /**
     * After the call: whether the file is a usable recording, and its length. Null when it is not WebM (nothing
     * usable arrived). Otherwise the seconds ffprobe measured (0 when it could not tell); the file is remuxed first,
     * when ffmpeg is available, so it carries its duration and seek index. A failed remux keeps the original.
     */
    public function finalise(string $fileName): ?int
    {
        $path = $this->pathFor($fileName);

        if ($path === null || !is_file($path) || (int) @filesize($path) < 4) {
            return null;
        }

        $handle = @fopen($path, 'rb');
        $head = $handle === false ? '' : (string) fread($handle, 4);

        if ($handle !== false) {
            fclose($handle);
        }

        if ($head !== self::EBML) {
            return null;
        }

        if (is_file($this->ffmpegBinary) && is_executable($this->ffmpegBinary)) {
            $tmp = $path . '.remux.webm';
            $ok = $this->run([$this->ffmpegBinary, '-hide_banner', '-loglevel', 'error', '-y', '-i', $path, '-c', 'copy', '-f', 'webm', $tmp]) !== null;

            if ($ok && is_file($tmp) && (int) @filesize($tmp) > 0) {
                @rename($tmp, $path);
            } else {
                @unlink($tmp);
            }
        }

        if (!is_file($this->ffprobeBinary) || !is_executable($this->ffprobeBinary)) {
            return 0;
        }

        $out = $this->run([$this->ffprobeBinary, '-v', 'error', '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', $path]);
        $value = $out === null ? '' : trim($out);

        return is_numeric($value) ? (int) round((float) $value) : 0;
    }

    public function delete(string $fileName): bool
    {
        $path = $this->pathFor($fileName);

        return $path !== null && (!is_file($path) || @unlink($path));
    }

    /**
     * Runs a binary (argument list — no shell) and returns its standard output, or null on failure or timeout.
     *
     * @param non-empty-list<string> $command
     */
    private function run(array $command): ?string
    {
        $pipes = [];
        $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        if (!is_resource($process)) {
            return null;
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = '';
        $deadline = microtime(true) + self::TIMEOUT_SECONDS;
        $exit = -1;

        while (true) {
            $out .= (string) stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            $status = proc_get_status($process);

            if (!$status['running']) {
                $exit = $status['exitcode'];
                break;
            }

            if (microtime(true) > $deadline) {
                proc_terminate($process, 9);
                break;
            }

            usleep(20000);
        }

        $out .= (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return $exit === 0 ? $out : null;
    }
}
