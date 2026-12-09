<?php
declare(strict_types=1);

namespace Sokna\PublicEdge\Backup;

use RuntimeException;

/** Isolated QA candidate. The owner owns marker creation, durability and removal. */
final class PublicDatabaseWriteGate
{
    public function __construct(private string $lockPath, private string $markerPath)
    {
        if (dirname($lockPath) !== dirname($markerPath) || $lockPath === $markerPath)
            throw new RuntimeException('write_gate_bad_request');
    }

    private function open()
    {
        clearstatcache(true, $this->lockPath);
        $before = @lstat($this->lockPath);
        if ($before && ($before['mode'] & 0170000) !== 0100000)
            throw new RuntimeException('write_gate_unavailable');
        $fp = @fopen($this->lockPath, 'c+b');
        if ($fp === false) throw new RuntimeException('write_gate_unavailable');
        clearstatcache(true, $this->lockPath);
        $disk = @lstat($this->lockPath);
        $file = fstat($fp);
        if (!$disk || !$file || ($disk['mode'] & 0170000) !== 0100000
            || $disk['dev'] !== $file['dev'] || $disk['ino'] !== $file['ino']) {
            fclose($fp);
            throw new RuntimeException('write_gate_unavailable');
        }
        return $fp;
    }

    private function guardMarker(string $transaction): void
    {
        clearstatcache(true, $this->markerPath);
        $st = @lstat($this->markerPath);
        if (!$st || ($st['mode'] & 0170000) !== 0100000 || $st['size'] > 4096)
            throw new RuntimeException('write_gate_marker_invalid');
        $raw = @file_get_contents($this->markerPath, false, null, 0, 4097);
        $d = is_string($raw) && strlen($raw) <= 4096 ? json_decode($raw, true) : null;
        if (!is_array($d) || !is_string($d['transaction_id'] ?? null) || !hash_equals($transaction, $d['transaction_id']))
            throw new RuntimeException('write_gate_marker_invalid');
    }

    /** Hold for the entire managed write request; release only after its work returns. */
    public function withWriter(callable $work): mixed
    {
        $fp = $this->open();
        try {
            if (!flock($fp, LOCK_SH | LOCK_NB)) throw new RuntimeException('write_gate_maintenance');
            clearstatcache(true, $this->markerPath);
            if (@lstat($this->markerPath) !== false) throw new RuntimeException('write_gate_maintenance');
            return $work();
        } finally {
            fclose($fp);
        }
    }

    /** Requires exclusive lifecycle ownership and a durable marker already on disk. */
    public function withDrainedWriters(string $transaction, callable $work, int $timeoutMs = 2500): mixed
    {
        if (!preg_match('/\A[0-9]{8}-[0-9]{6}-[a-f0-9]{10}\z/', $transaction) || $timeoutMs < 0 || $timeoutMs > 30000)
            throw new RuntimeException('write_gate_bad_request');
        $this->guardMarker($transaction);
        $fp = $this->open();
        try {
            $deadline = hrtime(true) + $timeoutMs * 1000000;
            while (!flock($fp, LOCK_EX | LOCK_NB)) {
                if (hrtime(true) >= $deadline) throw new RuntimeException('write_gate_drain_timeout');
                usleep(10000);
            }
            $this->guardMarker($transaction);
            return $work();
        } finally {
            fclose($fp);
        }
    }
}
