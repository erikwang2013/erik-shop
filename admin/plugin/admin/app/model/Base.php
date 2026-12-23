<?php
/**
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */

namespace plugin\admin\app\model;

use DateTimeInterface;
use Erikwang2013\Snowflake\Snowflake;
use plugin\admin\app\common\RedisSequenceResolver;
use support\Model;

class Base extends Model
{
    protected $connection = 'plugin.admin.mysql';
    public $incrementing = false;
    protected $keyType = 'string';
    private static ?Snowflake $snowflake = null;

    protected function serializeDate(DateTimeInterface $date): string
    {
        return $date->format('Y-m-d H:i:s');
    }

    protected static function boot(): void
    {
        parent::boot();
        static::creating(function (self $model) {
            if (!$model->getKey()) {
                $model->setAttribute($model->getKeyName(), (string) self::nextId());
            }
        });
    }

    /**
     * 进程内单例 + Redis 共享序列号：多 worker/多实例不产生重复主键
     */
    private static function nextId(): int
    {
        if (self::$snowflake === null) {
            $workerId = (int) getenv('SNOWFLAKE_WORKER_ID') ?: 2;
            $datacenterId = (int) getenv('SNOWFLAKE_DATACENTER_ID') ?: 1;
            $startTimestamp = (int) getenv('SNOWFLAKE_START_TIMESTAMP') ?: 1700000000000;
            self::$snowflake = new Snowflake(
                $workerId,
                $datacenterId,
                Snowflake::DEFAULT_WORKER_BITS,
                Snowflake::DEFAULT_DATACENTER_BITS,
                Snowflake::DEFAULT_SEQUENCE_BITS,
                $startTimestamp,
                new RedisSequenceResolver($workerId, $datacenterId)
            );
        }
        return self::$snowflake->id();
    }
}
