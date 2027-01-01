<?php

namespace App\Support;

use Throwable;

/**
 * A lock between PHP processes on this server, kept on an open file (flock).
 *
 * The operating system frees it when the process ends, also after a crash or a kill, so a lock is
 * never left behind and needs no expiry time. That is why the cron runner and the marketplace token
 * refresh use this and not a cache lock.
 *
 * It is best effort: when lock files cannot be used here (folder not writable, flock unsupported or
 * disabled) the result is "unavailable" and the caller carries on without a lock, as it did before.
 */
final class ProcessFileLock
{
    private const STATE_HELD = 'held';

    private const STATE_BUSY = 'busy';

    private const STATE_UNAVAILABLE = 'unavailable';

    private static ?string $directory = null;

    /**
     * @param  resource|null  $handle
     */
    private function __construct(private $handle, private string $state) {}

    /**
     * Tests point this at a folder of their own, so parallel test processes do not block each other.
     */
    public static function useDirectory(?string $directory): void
    {
        self::$directory = $directory;
    }

    public static function directory(): string
    {
        return self::$directory ?? storage_path('framework/cache/process-locks');
    }

    public static function pathFor(string $name): string
    {
        return self::directory().DIRECTORY_SEPARATOR.trim((string) preg_replace('/[^A-Za-z0-9_.-]+/', '-', $name), '-').'.lock';
    }

    /**
     * @param  float  $waitSeconds  0 = do not wait when another process holds the lock
     */
    public static function acquire(string $name, float $waitSeconds = 0.0): self
    {
        $handle = null;

        try {
            $directory = self::directory();
            if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
                return new self(null, self::STATE_UNAVAILABLE);
            }

            // 'c' creates the file; a file made by another system user can still be opened to read,
            // and that is enough for flock.
            $path = self::pathFor($name);
            $handle = @fopen($path, 'c');
            if ($handle === false) {
                $handle = @fopen($path, 'r');
            }
            if ($handle === false) {
                return new self(null, self::STATE_UNAVAILABLE);
            }

            $deadline = microtime(true) + max(0.0, $waitSeconds);

            while (true) {
                $wouldBlock = 0;
                if (@flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
                    // The file's modification time tells other processes since when it is held.
                    @touch($path);

                    return new self($handle, self::STATE_HELD);
                }

                if ($wouldBlock !== 1) {
                    // Not "held by someone else": flock does not work on this file system.
                    @fclose($handle);

                    return new self(null, self::STATE_UNAVAILABLE);
                }

                if (microtime(true) >= $deadline) {
                    @fclose($handle);

                    return new self(null, self::STATE_BUSY);
                }

                usleep(100_000);
            }
        } catch (Throwable) {
            if (is_resource($handle)) {
                @fclose($handle);
            }

            return new self(null, self::STATE_UNAVAILABLE);
        }
    }

    /**
     * Seconds since the lock was last taken; null when that cannot be read. Only meaningful while
     * the lock is busy: it is how long the holder has been at work.
     */
    public static function secondsSinceAcquired(string $name): ?int
    {
        $path = self::pathFor($name);
        clearstatcache(true, $path);
        $modified = @filemtime($path);

        return $modified === false ? null : max(0, time() - $modified);
    }

    /** This process holds the lock. */
    public function held(): bool
    {
        return $this->state === self::STATE_HELD;
    }

    /** Another process holds the lock (and still did after the wait). */
    public function busy(): bool
    {
        return $this->state === self::STATE_BUSY;
    }

    public function release(): void
    {
        if (! is_resource($this->handle)) {
            return;
        }

        try {
            @flock($this->handle, LOCK_UN);
            @fclose($this->handle);
        } catch (Throwable) {
            // The operating system frees the lock when the process ends.
        }

        $this->handle = null;
        $this->state = self::STATE_UNAVAILABLE;
    }

    public function __destruct()
    {
        $this->release();
    }
}
