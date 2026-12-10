<?php

declare(strict_types=1);

namespace Pam\WhatsApp\Tests\Unit;

use Pam\WhatsApp\ClientOptions;
use Pam\WhatsApp\MessageMedia;
use Pam\WhatsApp\Support\StickerFormatter;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;

/**
 * StickerFormatter runs FFmpeg on videos any contact can send: fake FFmpeg binaries (shell
 * scripts) check that its output cannot block the conversion and that a conversion that
 * never ends is killed in time, leaving no process and no temporary directory behind.
 */
#[RequiresOperatingSystemFamily('Linux')]
final class StickerFormatterProcessTest extends TestCase
{
    private string $directory;

    /** @var list<string> */
    private array $stickerDirectoriesBefore;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pam-wa-fake-ffmpeg-'.bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->directory, 0700));
        $this->stickerDirectoriesBefore = self::stickerDirectories();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    public function testErrorOutputBeyondAPipeDoesNotBlockTheConversion(): void
    {
        // Writes 512 KiB to stderr first, eight times what a pipe holds (1.3.0 blocked here: a
        // full stderr pipe that nothing read), then the sticker, to the last argument, and
        // exits with 0.
        $ffmpeg = $this->fake(<<<'SH'
            head -c 524288 /dev/zero | tr '\000' e >&2
            for output; do :; done
            printf 'RIFF\004\000\000\000WEBP' > "$output"
            SH);

        $started = microtime(true);
        $sticker = (new StickerFormatter($ffmpeg, 10.0))->formatVideo(self::video());

        self::assertLessThan(5.0, microtime(true) - $started);
        self::assertSame('image/webp', $sticker->mimetype);
        self::assertSame("RIFF\4\0\0\0WEBP", base64_decode($sticker->data, true));
        $this->assertNothingLeft();
    }

    public function testAConversionThatNeverEndsIsKilledInTime(): void
    {
        $pidFile = $this->directory.'/pid';
        $ffmpeg = $this->fake(sprintf('echo $$ > %s; echo "still working" >&2; exec sleep 600', escapeshellarg($pidFile)));

        $started = microtime(true);
        try {
            (new StickerFormatter($ffmpeg, 1.0))->formatVideo(self::video());
            self::fail('The conversion did not time out.');
        } catch (\RuntimeException $exception) {
            self::assertSame('FFmpeg sticker conversion did not finish within 1 seconds: still working', $exception->getMessage());
        }

        self::assertLessThanOrEqual(1.0 + 2.0, microtime(true) - $started);
        $pid = (int) file_get_contents($pidFile);
        self::assertGreaterThan(0, $pid);
        self::assertFalse(file_exists('/proc/'.$pid), 'FFmpeg is still alive (or a zombie).');
        $this->assertNothingLeft();
    }

    public function testAnEndlessErrorOutputIsStoppedAt1MiB(): void
    {
        $pidFile = $this->directory.'/pid';
        $ffmpeg = $this->fake(sprintf(
            'echo $$ > %s; yes "[h264 @ 0x55d0] non-existing PPS 0 referenced" | head -c 50000000 >&2; exec sleep 600',
            escapeshellarg($pidFile),
        ));

        $started = microtime(true);
        try {
            (new StickerFormatter($ffmpeg, 60.0))->formatVideo(self::video());
            self::fail('The conversion did not stop.');
        } catch (\RuntimeException $exception) {
            $message = $exception->getMessage();
        }

        self::assertLessThan(2.0, microtime(true) - $started);
        self::assertStringStartsWith('FFmpeg sticker conversion stopped after more than 1048576 bytes of errors: ', $message);
        self::assertStringContainsString("\n[h264 @ 0x55d0] non-existing PPS 0 referenced\n", $message);
        self::assertLessThanOrEqual(StickerFormatter::ERROR_TAIL_BYTES, strlen($message) - strlen('FFmpeg sticker conversion stopped after more than 1048576 bytes of errors: '));
        $pid = (int) file_get_contents($pidFile);
        self::assertFalse(file_exists('/proc/'.$pid), 'FFmpeg is still alive (or a zombie).');
        $this->assertNothingLeft();
    }

    public function testAFailureCarriesOnlyTheLast4KiBOfTheErrorOutput(): void
    {
        // ~880 KB of distinct lines, as the crafted video makes FFmpeg 8 write, then a failure.
        $ffmpeg = $this->fake(<<<'SH'
            i=0
            while [ $i -lt 20000 ]; do
                printf '[h264 @ 0x55d0] non-existing PPS %d referenced\n' $i
                i=$((i + 1))
            done >&2
            printf 'Conversion failed!\033[0m\n' >&2
            exit 1
            SH);

        try {
            (new StickerFormatter($ffmpeg, 30.0))->formatVideo(self::video());
            self::fail('The conversion did not fail.');
        } catch (\RuntimeException $exception) {
            $message = $exception->getMessage();
        }

        $prefix = 'FFmpeg sticker conversion failed: ';
        self::assertStringStartsWith($prefix, $message);
        $tail = substr($message, strlen($prefix));
        self::assertLessThanOrEqual(StickerFormatter::ERROR_TAIL_BYTES, strlen($tail));
        self::assertStringEndsWith("non-existing PPS 19999 referenced\nConversion failed!", $tail);
        self::assertStringStartsWith('[h264 @ 0x55d0] non-existing PPS ', $tail, 'whole lines only');
        self::assertStringNotContainsString("\033", $tail);
        $this->assertNothingLeft();
    }

    public function testTheTimeoutComesFromTheClientOptions(): void
    {
        self::assertSame(60.0, (new ClientOptions())->ffmpegTimeoutSeconds);
        self::assertSame(5.0, (new ClientOptions(ffmpegTimeoutSeconds: 5.0))->ffmpegTimeoutSeconds);

        $this->expectException(\InvalidArgumentException::class);
        new ClientOptions(ffmpegTimeoutSeconds: 0.0);
    }

    public function testTheFormatterRefusesAnInvalidTimeout(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new StickerFormatter('ffmpeg', -1.0);
    }

    private function fake(string $body): string
    {
        $path = $this->directory.'/ffmpeg-'.bin2hex(random_bytes(4));
        self::assertNotFalse(file_put_contents($path, "#!/bin/sh\n".$body."\n"));
        chmod($path, 0700);

        return $path;
    }

    private static function video(): MessageMedia
    {
        return new MessageMedia('video/mp4', base64_encode(str_repeat("\0", 181_000)), 'crafted.mp4');
    }

    private function assertNothingLeft(): void
    {
        clearstatcache();
        self::assertSame([], array_values(array_diff(self::stickerDirectories(), $this->stickerDirectoriesBefore)));
    }

    /** @return list<string> */
    private static function stickerDirectories(): array
    {
        return glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'pam-sticker-*') ?: [];
    }
}
