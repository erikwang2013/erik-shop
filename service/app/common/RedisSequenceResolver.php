<?php
/**
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */

namespace app\common;

use Erikwang2013\Snowflake\Contracts\SequenceResolver;
use support\Redis;

/**
 * Redis 共享序列号：同 worker/datacenter 的多进程、多实例共用同一毫秒计数器
 *
 * 解决单机多 worker 进程、负载均衡多实例同用 worker_id 时的 ID 冲突：
 * 原进程内序列号各自从 0 计数，同毫秒会生成相同主键。
 * fail-closed：Redis 异常直接抛出，宁可写失败也不生成可能重复的主键。
 */
class RedisSequenceResolver implements SequenceResolver
{
    public function __construct(private int $workerId, private int $datacenterId)
    {
    }

    public function next(int $timestamp, int $maxSequence): ?int
    {
        $key = "snowflake:seq:{$this->datacenterId}:{$this->workerId}:{$timestamp}";
        $n = (int) Redis::incr($key);
        if ($n === 1) {
            Redis::expire($key, 5);
        }
        // INCR 从 1 开始，序列号从 0 开始；超过本毫秒上限返回 null 由 SDK 等到下一毫秒
        if ($n < 1 || $n > $maxSequence + 1) {
            return null;
        }
        return $n - 1;
    }
}
