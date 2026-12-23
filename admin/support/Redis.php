<?php
/**
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */

namespace support;

/**
 * Admin Redis 门面（直接使用 phpredis；admin 未引入 illuminate/redis）
 * 配置来自 env REDIS_HOST / REDIS_PORT / REDIS_PASS，db0 前缀 shop:
 *
 * 用法：
 *   support\Redis::get('key')
 *   support\Redis::incr('key')
 */
class Redis
{
    private static ?\Redis $client = null;

    public static function connection(?string $name = null): \Redis
    {
        if (self::$client === null) {
            $redis = new \Redis();
            $redis->connect(getenv('REDIS_HOST') ?: '127.0.0.1', (int) (getenv('REDIS_PORT') ?: 6379), 2.0);
            $pass = getenv('REDIS_PASS');
            if ($pass !== false && $pass !== '') {
                $redis->auth($pass);
            }
            $redis->select(0);
            $redis->setOption(\Redis::OPT_PREFIX, 'shop:');
            self::$client = $redis;
        }
        return self::$client;
    }

    public static function __callStatic(string $method, array $args)
    {
        return self::connection()->{$method}(...$args);
    }
}
