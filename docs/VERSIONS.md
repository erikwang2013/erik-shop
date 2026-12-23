# Erik Shop — 跨境电商平台
基于 webman 全家桶构建的全栈跨境电商平台，覆盖 B2C/B2B 场景和第三方卖家入驻。

> 历史版本记录。已移除的功能不再作为当前能力宣传，当前功能以 README.md 为准。

Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz

---

## 版本概览

| | 简化版 (Lite) | 标准版 (Standard) | 完整版 (Full) |
|---|:---:|:---:|:---:|
| **定位** | 个人开发者 / 小型电商 | 成长型跨境商家 | 企业级全栈平台 |
| **许可证** | MIT 开源 | 商业授权 | 商业授权 |
| **获取方式** | GitHub 公开下载 | 联系 erik@erik.xyz | 联系 erik@erik.xyz |
| **分支** | `lite` | `standard` | `full` |
| **当前** | — | — | ✅ |

---

## 2026-12-23 v1.5.8 并发与一致性修复轮

- **Snowflake 分布式 ID**：service/admin 改用 Redis 共享序列号（`RedisSequenceResolver`），同 worker/datacenter 的多 worker 进程与多实例共用毫秒计数器，修复同毫秒主键冲突；admin 模型 Base 修复每次建模型 `new Snowflake()` 参数错位与序列重置、改为进程内单例；admin `support\Redis` 改为直接 phpredis（不再依赖缺失的 illuminate/redis）
- **定时任务多实例互斥**：`DistributedLock::once()` 非阻塞抢锁，12 个 cron 进程全部加 `lock:cron:*`，负载均衡多副本仅一个实例执行
- **支付中断与回滚**：Stripe `Idempotency-Key` / PayPal `PayPal-Request-Id` 绑定本地支付单；网关超时/断连/5xx 保留待支付单与幂等键重试（不再误标失败）；`PaymentSuccessService` 允许失败单因延迟回调/对账补单转为已支付（订单状态门闩兜底）；`shop_payments.transaction_no` 改可空（允许多条待支付单），附迁移 SQL `scripts/migrations/2026-12-23-payments-transaction-no-nullable.sql`
- **待支付订单释放**：网关接口新增 `cancelPayment()`；新增 `PendingPaymentGuard`，用户取消与 `UnpaidOrderCron` 在 `lock:payment:{orderId}` 内先撤销网关交易再取消订单/恢复库存优惠券（PayPal 保留 `paypal_pending_hold_minutes` 窗口）；`PaymentReconcileCron` 取消超时 Stripe PaymentIntent、处理 PayPal 作废/过期/超窗口单
- **负载均衡共享状态**：service/admin session 改为 Redis（db1，`shop_session:`）；admin Dockerfile 补 phpredis；compose 补 `REDIS_PASS`、Feed/隐私导出共享卷与环境变量（`FEED_OUTPUT_PATH` / `PRIVACY_EXPORTS_PATH`）；单据 PDF/Feed/隐私导出写入失败不再静默标记成功
- **杂项**：`CartController::update` 加 用户+SKU 分布式锁；`docs/api.md` 同步取消订单行为；新增 `PaymentSuccessServiceTest` 失败单延迟入账用例

---

## 2026-10-30 v1.5.7 订单/支付/安全修复轮

- **未付款超时取消**：新增 `UnpaidOrderCron`（每 5 分钟），未付款订单 30 分钟后自动取消（`config/cron.php` → `unpaid_cancel_minutes=30`），恢复库存、退回优惠券、写库存流水/订单日志；已有进行中网关支付的订单跳过，避免取消后仍扣款
- **取消统一**：用户取消、超时取消、风控驳回共用 `OrderCancellation` 原子状态门闩；用户取消仅允许 `status=0`，风控驳回允许 `status=8`
- **风控默认旁路**：`risk.mode=bypass` 只打分写日志，不再置 `status=8`；仅 `mode=block` 且结果为 review 时进入待审核，等待 `/api/admin/orders/{id}/review`（approve→0，reject→取消并恢复库存/券）
- **下单计费**：运费按 `product.weight × quantity` 服务端求和（克，向上取整），仅商品未维护重量时回退 `weight_grams`；下单事务内 `lockForUpdate()` 读取购物车行并只删除本次行；校验 SKU `status=1` + 商品 `status=2`；每个 SKU 必须有请求币种报价（缺失 422）
- **优惠券**：校验目的国 `countries` 与 `scope_type=all/category/product` + `scope_ids`，折扣与 `min_amount` 均按适用商品小计；取消/超时/驳回恢复 `UserCoupons` 并回退 `Coupons.used_qty`
- **税费**：关税/VAT 免税阈值改为整单/整包裹判断（duty 用整单价值判断一次，VAT 基数=整单价值+duty），下单与订阅统一 `OrderPricing`
- **订阅周期购**：`POST /api/subscriptions` 新增必填 `address_id`；首期与续费统一 `SubscriptionOrderService`（USD 报价、上下架校验、原子扣库存+流水、重量/运费/税费、地址快照）；续费复用最近地址快照，缺地址/下架/库存不足暂停并写日志；取消与续费订阅行锁互斥
- **支付入账**：`PaymentSuccessService` 统一 webhook 与 `PaymentReconcileCron`（订单 0→1、支付 0→1、`PlatformSettlements`、商品/SKU 销量），重复回调幂等；支付创建把 `client_secret`/状态/交易号存入 `gateway_data`，重试复用待支付单；锁 TTL 120s/等待 5s，锁超时 429、系统异常 500
- **结算**：`SettlementCron` 改为 `whereNotExists` + `chunkById(500)` 扫描全部未结算已付款订单，取消 500 单/天上限；每单事务内锁订单行并复查分账记录
- **安全**：所有 API 响应 `Cache-Control: no-store, no-cache, must-revalidate`；密码重置 300s/5 次，确认接口累计失败 5 次作废验证码（重新申请清零）；限流共 7 条端点规则；有效平台 8 个、语言 5 个，UA 识别优先 iPad/iPhone/Android/HarmonyOS，`Accept-Language` 支持 `ja-JP`/`en-US`/`zh-CN`/`zh-TW` 映射
- **管理端退款**：删除不调用网关的 `/api/admin/refunds/{id}/approve`，真实退款统一走 `/execute`，`/reject` 保留
- **密钥/安装**：示例 `.env` 的 `ENCRYPTION_KEY` 改为无效占位符；安装器为 service/admin 生成同一把随机 32 字符密钥，admin/.env 同时写入 `ENCRYPTION_KEY` + `ENCRYPTION_CIPHER`；修正 service 模板路径。历史部署若使用过仓库示例密钥，必须轮换并重加密已有加密字段
- **测试/版本**：新增 49 个单元测试 / 110 断言（本地通过），3 组集成测试（OrderCancellation/PaymentSuccessService/OrderPricing）需 MySQL schema 由 CI 运行；StatsController 版本元数据更新为 `1.5.7`

---

## 2026-09-26 项目宠物「雪球 Snowy」+ 文档全量同步

- **项目宠物**：新增 `docs/pet.svg`（256×256，单文件 SVG，无脚本 / 无外部依赖 / 无位图）。形象释义 —— 雪花冠 = Snowflake 分布式 ID、地球身体 + 经纬线 = 跨境电商与多语言多币种、怀抱包裹 = 国际物流、主色 `#2d8cf0` = 管理端 Pear Admin 主题色；内置 `bob`/`blink`/`spin` 三段 CSS 动画并适配 `prefers-reduced-motion`
- **整合进代码**：`service/public/favicon.ico` 与 `admin/public/favicon.ico` 替换为雪球（多尺寸 64/48/32/16，浏览器自动发现，**零 HTML 改动**，两站同时生效）；管理端登录页 `admin/plugin/admin/app/view/account/login.html` 顶部渲染雪球（CSS 内联于该文件，避免插件升级被覆盖）
- **静态资源副本**：`service/public/pet.svg`、`admin/public/pet.svg`（`docs/pet.svg` 的副本，favicon 再生成命令见 README）
- **README**：新增「项目宠物 — 雪球 Snowy」章节（形象释义表 / 资源清单 / 代码整合点 / 复用与再生成）；顶部主视觉；内联「订单生命周期图」（此前仅在 `docs/diagrams.md` 索引中，README 未展示）
- **i18n 同步**：12 个语言 README 增加宠物主视觉 + 本地化简介段落（中文原版为第 13 份）
- **项目结构校正**（README / `docs/README-EN.md` / `docs/architecture.md` 三处对齐实测值）：service 控制器 39→44、工具类 8→19、PHP 文件 251→308；admin 控制器 83→85、模型 76→78、PHP 文件 239→259；Flutter 11→13 页面；HarmonyOS 9→10 页面；`docs/` 5→15 篇
- **文档**：`docs/diagrams.md` 增加宠物附录；`docs/README-EN.md` 同步英文内容
- StatsController 版本元数据 1.4.0 → 1.5.0

---

## 2026-08-27 全量测试轮次（5 人测试团队）

- 结果：service 单元/集成 211 tests / 1000 assertions ✅、admin 2/7 ✅、API 自动化 4 套件 213 项断言 ✅、UI E2E 26 PASS / 21 FAIL / 1 WARN ⚠️（Go/Rust 无代码库 N/A）
- 完整报告：[docs/test-reports/QA-REPORT-2026-08-27.md](test-reports/QA-REPORT-2026-08-27.md)（截图 `docs/test-reports/screenshots/`、E2E 明细 `scripts/e2e/results.json`）
- 本轮测试发现并修复的产品缺陷：
  | # | 问题 | 修复 |
  |---|------|------|
  | 1 | 购物车软删后重加购撞 `uk_user_sku` 唯一键（1062）→ 429 | `CartController::store()` 改用 withTrashed + restore + 本次数量 |
  | 2 | 优惠券过期仍可领取（claim 缺窗口校验） | 对齐 applyCoupon 校验，过期视为不存在 → 404 |
  | 3 | 订单详情缺 `status_text`（与列表不一致） | `OrderController::show()` 补齐状态文本映射 |
- 已知缺口：19 个 admin 页面视图缺失（控制器已就绪，`view/shop/*/index.html` 未实现 → 500）、ShopExport 数据导出 404（控制器/路由缺失），见报告 §4.2

## 2026-08-28 缺口实现（20 页）

- 补齐全部 19 个 admin 页面视图（SKU/评价/退货/HS Code/关税/VAT/物流商/分区/费率/海外仓/发货/轮播/秒杀/拼团/分销/供应商/采购单/质检/库存流水）：按标准 CRUD 模板实现 `view/shop/{控制器小写}/index.html`，字段严格对照 install.sql 表结构
- 修复 ShopExport 404：补 `index()` 方法 + 导出表单视图（日期/状态筛选 → Excel 导出）
- E2E 重跑验证：**47 PASS / 0 FAIL / 1 WARN（100%）**，报告见 §8

---

## 2026-08-29 CDN 支持

- **Origin-Pull 回源模型**：上传文件仍保存在 admin 源站本地磁盘，数据库只存相对路径（零迁移）；仅在输出边界通过 `Cdn::url()` 重写为 `https://{CDN_DOMAIN}{path}`；CDN 域名 CNAME 回源到 admin 域名
- **统一 Provider 抽象**：`CdnProviderInterface`（purge / purgeByTag / preload），已实现 Cloudflare、AWS CloudFront、阿里云、腾讯云 4 家（Fastly/Akamai 预留）；能力矩阵：purge 4/4、preload 2/4（阿里云/腾讯云）、purgeByTag 1/4（Cloudflare）
- **管理端可配置**：CDN 管理页（Layui 3-tab：配置/刷新/日志）— 提供商启用开关、凭据（config JSON 经 encryptable 整体加密入库）、连通性测试、手动刷新/预热、刷新日志（`wa_cdn_providers` / `wa_cdn_purge_logs` 表）；DB 配置覆盖 .env；全局开关经共享 Redis（prefix `shop:`，60s TTL）传播到 service
- **自动刷新（fail-open）**：商品与轮播图 CRUD 自动触发 purge；CDN 故障绝不阻断管理 CRUD（`Log::error` + purge log 记录）
- **边缘缓存**：nginx `location /app/admin/upload/` `expires 7d; Cache-Control public, max-age=604800, immutable`；上传目录改为持久化 docker volume（`admin_uploads`:/app/plugin/admin/public/upload、`service_public`:/app/public/documents）
- **配置**：`config/cdn.php`（admin + service 各一份）+ .env 13 个 `CDN_*` 变量（CDN_ENABLED / CDN_DEFAULT_PROVIDER / CDN_DOMAIN / 各厂商凭据）

---

## 2026-08-27 熔断与降级

- 新增 Redis 熔断器 `CircuitBreaker`（`service/app/common/CircuitBreaker.php`）: 支付网关(Stripe/PayPal/Klarna/Adyen)与社交登录外部调用统一熔断 — 连续5次失败→熔断30s, TTL过期半开探测自动恢复
- 业务异常白名单: 无效卡/无效token不计入熔断失败（防恶意请求打挂依赖服务）
- Redis 故障自动降级放行; 熔断期间接口返回 503「服务暂不可用」
- 参数: `config/concurrency.php` → `circuit_breaker` (fail_threshold=5, open_seconds=30)

---

## 2026-08-07 修复记录

| # | 问题 | 严重度 | 修复 |
|---|------|--------|------|
| 1 | API 响应加密未接入中间件 | Medium | 新建 EncryptionMiddleware（X-Encrypt-Response header 驱动），注册为 service 管线第 10 级 |
| 2 | 类名 Encryption / 文件名 EncryptionHelper.php 不匹配 | Medium | 重命名为 Encryption.php，修复 PSR-4 自动加载 |
| 3 | JWT_SECRET_KEY 为空 | Low | 生成 32 字节密钥，同时设置 JWT_SECRET 和 JWT_SECRET_KEY |
| 4 | config/middleware.php 为索引数组导致 "Bad middleware config" 全 worker 崩溃 | Critical | 改为 `'' => [...]` 标准结构（webman 要求 appName => 列表） |
| 5 | security-php 插件配置缺 enable 键被 Config::loadFromDir 静默跳过 | Critical | service/admin 的插件 app.php 补 `'enable' => true` |
| 6 | config/bootstrap.php 引用不存在的 support\bootstrap\Db/Redis | Critical | 移除；Eloquent 初始化改由 support/bootstrap.php require vendor/webman/database 的 Db.php |
| 7 | 全局 redis() 函数不存在（webman 2.x 无此函数），限流/风控静默失效 | High | 新建 support\Redis 门面（illuminate/redis + phpredis），app/functions.php 注册 redis() 辅助函数 |
| 8 | RedisManager 构造参数缺失（需 3 参：app容器/driver/config） | High | 传 stdClass 容器占位 + phpredis 驱动 + 连接配置 |
| 9 | 模型引用 Erik\Encryptable\Encryptable trait 不存在（包内是 Maize\Encryptable 命名空间的 CastsAttributes） | Critical | 新建 service/Erik/Encryptable/Encryptable.php 经典 trait 兼容层（底层复用包的 Encryption::php） |
| 10 | composer 插件 Installer.php 顶层函数重复声明 fatal | Medium | function_exists 幂等守卫（service/admin 两个 vendor 均已修复） |
| 11 | HashidsEncode getHeader() 返回 string 导致 implode 报错 | High | (array) 强制转换 |
| 12 | docker-compose/.env.example 硬编码真实 JWT/加密密钥 | Critical | 替换为 change_me 占位符，安装向导生成随机密钥 |
| 13 | 订单创建无事务、库存扣减非原子（并发超卖） | Critical | Db::transaction + 条件 decrement 原子扣减 |
| 14 | 优惠券领取并发超发/超领 | High | 事务 + 行锁 lockForUpdate + received_qty 原子门闩 |
| 15 | PayPal Webhook 验签字段恒为空（verify-webhook-signature 必失败） | High | 五个验签字段从请求 header 透传 |
| 16 | 安装向导 SQL 注入（数据库名/密码拼接） | High | quote + 反引号转义 + var_export 写配置 |
| 17 | 加密/哈希密钥缺失时静默降级 | High | Encryption/HashidsHelper 空值或长度非法抛异常 |
| 18 | 订单导出固定文件名并发覆盖 | Medium | uniqid 文件名 + shutdown 清理 + try/catch |
| 19 | Hashids 解码不写回请求参数（路由参数/GET/POST） | High | setParams/setGet/setPost 写回 |
| 20 | composer.lock 被 gitignore（构建不可复现） | Medium | 移除忽略纳入版本控制 |
| 21 | 容器无健康检查、无启动依赖 | Medium | 全服务 healthcheck + depends_on condition |
| 22 | admin Dockerfile 不可运行 | High | 补 COPY + composer install + EXPOSE + CMD |
| 23 | Flutter 编译错误（intl 冲突/构造器泛型/多余括号）+ 测试 pending Timer | High | intl ^0.20.2、静态工厂、pump 推进时钟 |
| 24 | HarmonyOS 27 个 ArkTS 编译错误无法出包 | High | 显式接口、保留字改名、单根 build、@kit 导入、hvigor 配置 |

---

## 功能对比

> 注：◐ = 表结构已建，业务待实现（当前仅有数据表与模型，无 API/业务代码或仅部分实现）

### 用户系统

| 功能 | Lite | Standard | Full |
|------|:---:|:---:|:---:|
| 邮箱注册/登录 (JWT) | ✅ | ✅ | ✅ |
| 社交登录 (Google/Apple/Facebook) | — | ✅ | ✅ |
| 地址管理 | ✅ | ✅ | ✅ |
| 会员等级 + 积分 | — | — | ◐ |
| KYC实名认证 | — | — | ✅ |

### 商品系统

| 功能 | Lite | Standard | Full |
|------|:---:|:---:|:---:|
| 分类管理 (树形) | ✅ | ✅ | ✅ |
| SKU + 属性 | ✅ | ✅ | ✅ |
| 商品图片 | ✅ | ✅ | ✅ |
| 多语言内容 | — | ✅ | ✅ |
| 多币种独立定价 | — | ✅ | ✅ |
| 商品评价 | ✅ | ✅ | ✅ |
| 合规标签 (FDA/CE/RoHS) | — | ✅ | ✅ |
| ES多语言搜索 | — | ✅ | ✅ |
| 商品Feed同步 (Google/Meta) | — | — | ✅ |
| 尺码对照表 | — | — | ✅ |

### 交易系统

| 功能 | Lite | Standard | Full |
|------|:---:|:---:|:---:|
| 购物车 | ✅ | ✅ | ✅ |
| 订单管理 | ✅ | ✅ | ✅ |
| 支付 (Stripe) | ✅ | ✅ | ✅ |
| 支付 (PayPal) | ✅ | ✅ | ✅ |
| 支付 (Klarna/Adyen) | — | 占位 | 占位 |
| BNPL先买后付 | — | 占位 | 占位 |
| 退款 | ✅ | ✅ | ✅ |
| 退货管理 | — | ✅ | ✅ |
| 商业发票/装箱单 | — | ✅ | ✅ |
| 物流保险 | — | — | ◐ |

### 跨境物流

| 功能 | Lite | Standard | Full |
|------|:---:|:---:|:---:|
| 国际物流商管理 | — | ✅ | ✅ |
| 物流分区 + 阶梯费率 | — | ✅ | ✅ |
| 海外仓 (发货+退货) | — | ✅ | ✅ |
| HS申报 | — | 规划中 | 规划中 |
| 物流轨迹追踪 | — | ✅ | ✅ |
| 多仓库库存管理 | — | — | ✅ |

### 海关税务

| 功能 | Lite | Standard | Full |
|------|:---:|:---:|:---:|
| HS Code编码库 | — | ✅ | ✅ |
| 关税规则配置 | — | ✅ | ✅ |
| VAT/IOSS设置 | — | ✅ | ✅ |
| 各国合规限制 | — | ✅ | ✅ |
| 价格展示合规 (含/不含税) | — | ✅ | ✅ |

### 营销工具

| 功能 | Lite | Standard | Full |
|------|:---:|:---:|:---:|
| 优惠券 | ✅ | ✅ | ✅ |
| 轮播图 | ✅ | ✅ | ✅ |
| 区域促销 | — | ✅ | ✅ |

### 供应链

| 功能 | Lite | Standard | Full |
|------|:---:|:---:|:---:|
| 供应商管理 | — | — | ✅ |
| 采购单 | — | — | ◐ |
| 质检 (入库+出库门禁) | — | — | ◐ |
| 库存流水 (不可变账本) | — | — | ✅ |
| 库存调拨 | — | — | ◐ |

### 平台扩展

| 功能 | Lite | Standard | Full |
|------|:---:|:---:|:---:|
| 多店铺管理 | — | — | ✅ |
| 多商家入驻 (第三方卖家) | — | — | ✅ |
| B2B批发 (阶梯定价/询价) | — | — | ✅ |

### 风控合规

| 功能 | Lite | Standard | Full |
|------|:---:|:---:|:---:|
| 基础攻击检测 (XSS/SQLi) | ✅ | ✅ | ✅ |
| 扩展攻击检测 (XXE/SSRF等) | — | — | ✅ |
| PosterVerify人机验证 | — | ✅ | ✅ |
| 风控规则引擎 | — | — | ✅ |
| GDPR/CCPA数据请求 | — | — | ✅ |
| Cookie Consent管理 | — | — | ✅ |
| 平台来源追踪 | — | ✅ | ✅ |
| 平台来源追踪 (8平台，含 HarmonyOS) | — | ✅ | ✅ |

### 高并发

| 功能 | Lite | Standard | Full |
|------|:---:|:---:|:---:|
| OPCache | ✅ | ✅ | ✅ |
| DB连接池 | ✅ | ✅ | ✅ |
| 令牌桶限流 | — | — | ✅ |
| DB读写分离 | — | — | ✅ |
| CDN 内容分发 (Cloudflare/CloudFront/阿里云/腾讯云) | — | — | ✅ |
| Cron 定时任务 (11个) | — | — | ✅ |

### 内容与增长

| 功能 | Lite | Standard | Full |
|------|:---:|:---:|:---:|
| 系统通知 | ✅ | ✅ | ✅ |
| CMS多语言页面 | — | — | ✅ |
| FAQ | — | — | ◐ |
| 订阅周期购 | — | — | ✅ |

### 客户端

| 功能 | Lite | Standard | Full |
|------|:---:|:---:|:---:|
| Flutter (iOS/Android) | ✅ | ✅ | ✅ |
| Flutter (macOS/Windows/Linux) | ✅ | ✅ | ✅ |
| Flutter iPadOS | ✅ | ✅ | ✅ |
| 国际化 (5语言翻译) | ✅ | ✅ | ✅ |
| API文档 (hg/apidoc) | ✅ | ✅ | ✅ |
| Web Admin | ✅ | ✅ | ✅ |
| Admin ECharts仪表盘 | ✅ | ✅ | ✅ |
| Admin Excel/PDF导出 | ✅ | ✅ | ✅ |
| 多语言界面 (5语言) | ✅ | ✅ | ✅ |

---

## 设计对比

### 数据库

| | Lite | Standard | Full |
|---|:---:|:---:|:---:|
| 数据表 | **23** | **62** | **110** |
| 用户相关 | 3 | 5 | 7 |
| 商品相关 | 6 | 15 | 19 |
| 交易相关 | 6 | 9 | 9 |
| 物流相关 | 0 | 7 | 9 |
| 海关相关 | 0 | 5 | 5 |
| 营销相关 | 4 | 8 | 8 |
| 供应链 | 0 | 0 | 5 |
| 风控合规 | 0 | 0 | 5 |
| 多商家 | 0 | 0 | 5 |
| 内容增长 | 0 | 1 | 14 |
| 客服/AB/API | 0 | 0 | 5 |

### 中间件管道

```
Lite:      Cors → Security(4类) → Locale → HashidsDecode
          → VersionRoute → (JwtAuth) → HashidsEncode

Standard:  Cors → Security(4类) → Platform → GeoIp → Locale
          → HashidsDecode → VersionRoute
          → (PosterVerify) → (JwtAuth) → HashidsEncode

Full:       Cors → Security(31类) → RateLimit(令牌桶) → Platform → GeoIp
          → Locale → HashidsDecode → VersionRoute
          → (PosterVerify) → (JwtAuth) → HashidsEncode → Encryption(接口加密)
```

### 代码规模

| | Lite | Standard | Full |
|---|:---:|:---:|:---:|
| Service 模型 | 26 | 55 | 111 |
| Service 控制器 | 15 | 24 | 39 |
| Service 中间件 | 7 | 9+2 | 12+2 |
| Service 工具类 | 5 | 5 | 15 |
| Admin 模型 | 15 | 34 | 76 |
| Admin 控制器 | 15 | 27 | 82 |
| Flutter 页面 | 11 | 11 | 11 |

### 技术栈

| 组件 | Lite | Standard | Full |
|------|:---:|:---:|:---:|
| snowflake-php | ✅ | ✅ | ✅ |
| hashids | ✅ | ✅ | ✅ |
| jwt-webman | ✅ | ✅ | ✅ |
| encryption | ✅ | ✅ | ✅ |
| encryptable | ✅ | ✅ | ✅ |
| season | — | ✅ | ✅ |
| poster-php | — | ✅ | ✅ |
| webman-scout | — | ✅ | ✅ |
| phpspreadsheet | ✅ | ✅ | ✅ |
| dompdf | ✅ | ✅ | ✅ |
| stripe/stripe-php | — | ✅ | ✅ |
| maxmind/GeoIP2 | — | ✅ | ✅ |
| guzzlehttp/guzzle | — | ✅ | ✅ |

---

## 升级路径

```
Lite (开源) ──→ Standard (商业) ──→ Full (商业)

升级方式:
  1. 联系 erik@erik.xyz 获取对应版本代码
  2. 导入增量 schema (lite→standard 增加~40表, standard→Full 增加~48表)
  3. 复制对应版本控制器/模型/中间件
  4. composer require 新增依赖包
```

---

## 获取方式

| 版本 | 方式 |
|------|------|
| **简化版 (Lite)** | GitHub 开源 [github.com/erikwang2013/shop-php](https://github.com/erikwang2013/shop-php) `lite` 分支 |
| **标准版 (Standard)** | 商业授权 — 联系 **erik@erik.xyz** |
| **完整版 (Full)** | 商业授权 — 联系 **erik@erik.xyz** |

商业授权包含: 完整源代码 / 部署支持 / 优先更新 / 技术咨询
