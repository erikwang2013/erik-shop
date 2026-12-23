<?php
/**
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */

namespace plugin\admin\app\common;

use Erikwang2013\Snowflake\Contracts\SequenceResolver;
use support\Redis;

/**
 * Admin 侧 Redis 共享序列号：同 worker/datacenter 的多进程/多实例共用毫秒计数器
 * fail-closed：Redis 异常直接抛出。
 */
class RedisSequenceResolver implements SequenceResolver
{
    public function __construct(private int $workerId, private int $datacenterId)
    {
    }

    public function next(int $timestamp, int $maxSequence): ?int
    {
        $key = "snowflake:seq:{$this->datacenterId}:{$this->workerId}:{$timestamp}";
        $redis = Redis::connection();
        $n = (int) $redis->incr($key);
        if ($n === 1) {
            $redis->expire($key, 5);
        }
        if ($n < 1 || $n > $maxSequence + 1) {
            return null;
        }
        return $n - 1;
    }
}
