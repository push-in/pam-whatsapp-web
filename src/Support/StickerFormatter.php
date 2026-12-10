<?php

declare(strict_types=1);

namespace Pam\WhatsApp\Support;

use Pam\WhatsApp\MessageMedia;

final readonly class StickerFormatter
{
    /** The end of FFmpeg's error output an exception carries, at most. */
    public const ERROR_TAIL_BYTES = 4096;

    /**
     * FFmpeg is stopped once its error log passes this size. A crafted video makes it write
     * about 31 times its own size in errors, even with -loglevel error, into a temporary
     * directory that is often RAM (tmpfs); a real one writes a few lines.
     */
    public const ERROR_LOG_MAX_BYTES = 1_048_576;

    /**
     * @param float $timeoutSeconds how long one conversion may run before FFmpeg is killed
     */
    public function __construct(private string $ffmpegPath, private float $timeoutSeconds = 60.0)
    {
        if ($ffmpegPath === '' || str_contains($ffmpegPath, "\0")) {
            throw new \InvalidArgumentException('FFmpeg path is invalid.');
        }
        if (!($timeoutSeconds > 0.0) || $timeoutSeconds > 3600.0) {
            throw new \InvalidArgumentException('FFmpeg timeout must be between 0 and 3600 seconds.');
        }
    }

    public function formatVideo(MessageMedia $media): MessageMedia
    {
        if (!str_starts_with($media->mimetype, 'video/')) {
            throw new \InvalidArgumentException('Sticker media is not a video.');
        }
        $binary = base64_decode($media->data, true);
        if (!is_string($binary)) {
            throw new \InvalidArgumentException('Sticker video data is invalid.');
        }
        // Input and output live in a directory only this process can enter, created under a
        // random name that must not exist yet: a predictable output name in the shared temp
        // directory let another local user plant a symlink there for FFmpeg (-y) to overwrite.
        $directory = self::privateDirectory();
        $input = $directory.DIRECTORY_SEPARATOR.'input';
        $output = $directory.DIRECTORY_SEPARATOR.'output.webp';
        $log = $directory.DIRECTORY_SEPARATOR.'ffmpeg.log';
        try {
            if (file_put_contents($input, $binary, LOCK_EX) !== strlen($binary)) {
                throw new \RuntimeException('Unable to write temporary sticker input.');
            }
            $pipes = [];
            $process = @proc_open([
                $this->ffmpegPath,
                '-y',
                '-loglevel', 'error',
                '-i', $input,
                '-vcodec', 'libwebp',
                '-vf', "scale='iw*min(300/iw\\,300/ih)':'ih*min(300/iw\\,300/ih)',format=rgba,pad=300:300:'(300-iw)/2':'(300-ih)/2':'#00000000',setsar=1,fps=10",
                '-loop', '0',
                '-ss', '00:00:00.0',
                '-t', '00:00:05.0',
                '-preset', 'default',
                '-an',
                '-vsync', '0',
                '-s', '512:512',
                $output,
            ], [
                // No pipes: nothing reads them while FFmpeg runs, and a crafted video that makes it
                // write more than a pipe holds (64 KiB) to stderr blocked it, and this process with
                // it, for good. Its errors go to a file in the private directory instead.
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', '/dev/null', 'w'],
                2 => ['file', $log, 'w'],
            ], $pipes, options: ['bypass_shell' => true]);
            if (!is_resource($process)) {
                throw new \RuntimeException('Unable to start FFmpeg sticker conversion.');
            }
            $exitCode = $this->await($process, $log);
            if ($exitCode === self::TIMED_OUT) {
                throw new \RuntimeException(sprintf(
                    'FFmpeg sticker conversion did not finish within %s seconds%s',
                    rtrim(rtrim(sprintf('%.3F', $this->timeoutSeconds), '0'), '.'),
                    self::details($log),
                ));
            }
            if ($exitCode === self::TOO_MANY_ERRORS) {
                throw new \RuntimeException(sprintf(
                    'FFmpeg sticker conversion stopped after more than %d bytes of errors%s',
                    self::ERROR_LOG_MAX_BYTES,
                    self::details($log),
                ));
            }
            if ($exitCode !== 0 || !is_file($output)) {
                throw new \RuntimeException('FFmpeg sticker conversion failed'.self::details($log));
            }
            $webp = file_get_contents($output);
            if (!is_string($webp) || $webp === '') {
                throw new \RuntimeException('FFmpeg produced an empty sticker.');
            }

            return new MessageMedia('image/webp', base64_encode($webp), $media->filename, strlen($webp));
        } finally {
            foreach ([$input, $output, $log] as $file) {
                if (is_file($file) || is_link($file)) unlink($file);
            }
            @rmdir($directory);
        }
    }

    private const TIMED_OUT = 'timed out';

    private const TOO_MANY_ERRORS = 'too many errors';

    /**
     * Waits for FFmpeg: its exit code, or why it was killed (it ran past the timeout, or its
     * error log passed ERROR_LOG_MAX_BYTES).
     *
     * @param resource $process
     * @return int|self::TIMED_OUT|self::TOO_MANY_ERRORS
     */
    private function await($process, string $log): int|string
    {
        $deadline = microtime(true) + $this->timeoutSeconds;
        $pause = 0.005;
        while (true) {
            $status = proc_get_status($process);
            if (!$status['running']) {
                proc_close($process);

                // A death by signal reads as -1: a failure either way.
                return $status['exitcode'];
            }
            clearstatcache(true, $log);
            $reason = microtime(true) >= $deadline ? self::TIMED_OUT
                : ((int) @filesize($log) > self::ERROR_LOG_MAX_BYTES ? self::TOO_MANY_ERRORS : null);
            if ($reason !== null) {
                proc_terminate($process, 9);
                proc_close($process); // reaps it: no process is left behind

                return $reason;
            }
            self::delay(min($pause, max(0.0, $deadline - microtime(true))));
            $pause = min($pause * 2, 0.1);
        }
    }

    private static function delay(float $seconds): void
    {
        if (function_exists('Pam\\Async\\delay')) {
            \Pam\Async\delay($seconds);

            return;
        }
        usleep((int) ($seconds * 1_000_000));
    }

    /** ": " and the end of FFmpeg's error output, without control characters; "" without any. */
    private static function details(string $log): string
    {
        clearstatcache(true, $log); // await() stat()ed it while FFmpeg was still writing
        $size = @filesize($log);
        $handle = $size === false || $size === 0 ? false : @fopen($log, 'rb');
        if ($handle === false) {
            return '';
        }
        try {
            $offset = max(0, $size - self::ERROR_TAIL_BYTES);
            fseek($handle, $offset);
            $tail = (string) stream_get_contents($handle, self::ERROR_TAIL_BYTES);
        } finally {
            fclose($handle);
        }
        if ($offset > 0) {
            // Started inside a line, perhaps inside a character: keep whole lines.
            $newline = strpos($tail, "\n");
            $tail = $newline === false ? '' : substr($tail, $newline + 1);
        }
        $tail = (string) preg_replace('/\x1B\[[0-?]*[ -\/]*[@-~]/', '', $tail);
        $tail = (string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/', '', str_replace(["\r\n", "\r", "\t"], ["\n", "\n", ' '], $tail));
        if (preg_match('//u', $tail) !== 1) {
            $tail = (string) preg_replace('/[^\x0A\x20-\x7E]/', '?', $tail);
        }
        $tail = trim($tail);

        return $tail === '' ? '' : ': '.$tail;
    }

    private static function privateDirectory(): string
    {
        $base = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR);
        for ($attempt = 0; $attempt < 8; $attempt++) {
            $directory = $base.DIRECTORY_SEPARATOR.'pam-sticker-'.bin2hex(random_bytes(16));
            // mkdir() fails when the name exists, as a directory, a file or a symlink.
            if (@mkdir($directory, 0700)) {
                // mkdir() applies the umask, which may leave the owner without write access.
                if (!chmod($directory, 0700)) {
                    @rmdir($directory);
                    break;
                }

                return $directory;
            }
        }

        throw new \RuntimeException('Unable to create temporary sticker directory.');
    }
}
