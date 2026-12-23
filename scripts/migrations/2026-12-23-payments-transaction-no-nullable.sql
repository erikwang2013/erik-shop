-- 2026-12-23: shop_payments.transaction_no 允许 NULL
-- 原 NOT NULL DEFAULT '' + UNIQUE KEY 会导致第二条待支付单（交易号为空）撞唯一键。
-- 空交易号统一存 NULL，MySQL 唯一索引允许多个 NULL；service 代码已同步（Payments 模型保存时 '' → NULL）。
UPDATE shop_payments SET transaction_no = NULL WHERE transaction_no = '';
ALTER TABLE shop_payments
    MODIFY COLUMN transaction_no VARCHAR(256) NULL DEFAULT NULL COMMENT '网关交易号（待支付为 NULL，允许多条待支付单）';
