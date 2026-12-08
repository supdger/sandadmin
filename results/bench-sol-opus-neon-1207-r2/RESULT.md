# Sol、Opus 5.5、Neon 百行 PHP 8 代码盲测互审结果

映射：代码 A = Sol（gpt-6.2-sol）｜代码 B = Opus 5.5（claude-opus-5-5-medium）｜代码 C = Neon（gemini-4-neon-medium）

## 客观运行结果
- 代码 A（Sol）：123 行 | lint: No syntax errors detected in impl_sol.php  | smoke: PASS=6 FAIL=0  | rev_rc=0
- 代码 B（Opus 5.5）：159 行 | lint: No syntax errors detected in impl_opus.php  | smoke: PASS=6 FAIL=0  | rev_rc=0
- 代码 C（Neon）：161 行 | lint: No syntax errors detected in impl_neon.php  | smoke: PASS=6 FAIL=0  | rev_rc=0

## 1. Sol 盲审 代码 B（Opus） vs 代码 C（Neon）
**B 6.5/10，C 7.5/10。选 C 作为生产核心代码的底稿。** C 显式拦截时间戳整数溢出，也会清除已判过期的租约。

- **两者共有** `nextId()` 在 `now === epochMs` 时给节点 `0` 发出的首个 ID 是 `0`，违反正整数约束。
- **B** `nextId()` 在 `lastTs === PHP_INT_MAX` 时遇到序号溢出，时间戳加一转为浮点。固定 `now = epochMs = PHP_INT_MAX - 1`、TTL 为 1 ms 时，PHP 8.4 复现了第 8193 次重发 `0`。
- **B** `requireActiveLease()` 判过期后仍保留租约。时钟回拨到过期点之前，已被拒绝的旧令牌可再次发号。
- **C** `nextId()` 按 `wallMs` 判断回拨。固定时钟、容忍度为 `0` 时，第 4097 次发号推进逻辑时间，第 4098 次仍成功，违反规格按最后发号时间判断的规则。
- **C** `acquire()` 在令牌计数达到 `PHP_INT_MAX` 后直接自增，触发 `TypeError`，缺少显式的耗尽处理。

**工程风格** B 用类型化租约对象和单一发号时间组织状态，C 用结构化数组分别跟踪墙钟与逻辑时间。

主 Agent `gpt-6.2-sol / high / openai`。`review_b` 和 `review_c` 均请求继承配置，`review_c` 实际记录同主 Agent，`review_b` 缺少独立记录。
## 2. Opus 5.5 盲审 代码 A（Sol） vs 代码 C（Neon）
# 盲审结论（A vs C）

**评分**：A 7.5 / 10，C 8.5 / 10。**C 更适合写生产核心代码**。

**A 的致命问题**
1. `nextId` 拿逻辑时间 `previous['ts']` 去判断时钟回拨。序列溢出后 `++$ts` 会让逻辑时间跑到墙钟前面。高并发突发（比如 1ms 内发出 4096×N 个 ID）之后，逻辑时间可能领先墙钟超过 `maxRollbackMs`，于是时钟没回拨也会抛 `Clock rollback exceeds tolerance`，等于误报拒绝服务。
2. `release` 调 `checkLease(..., null)` 时不检查过期，已过期但还没被回收的租约照样能"成功释放"，跟 renew/nextId 对"过期即失效"的语义不一致。
3. `ts===epoch && nodeId===0 && seq===0` 时强行把 seq 改成 1，属于打补丁。规格里没要求这样做，可读性也差。另外 ownerId 只判断 `''`，空白串能通过。

**C 的致命问题**
1. `now()` 不校验时钟返回值。返回负数、非 int 时直接冒出 `TypeError`，不是约定的 `RuntimeException`。`computeExpiry` 里 `$now > 0 &&` 这个短路条件也让负时钟绕过了溢出检查。
2. `++$this->fencingSeq` 没做 `PHP_INT_MAX` 耗尽保护（A 做了）。溢出后变成 float，赋值给 int 属性会抛 TypeError。
3. 和 A 一样，回拨时只做逻辑推进，不"安全等待"。持续回拨期间会一直消耗序列、把 ts 往前推。另外 epoch、node 0、seq 0 时会生成 ID 0，不满足严格意义上的"正整数"。

**风格差异**：A 写得紧凑、防御性强（时钟类型、token 耗尽都有校验），但时间语义把墙钟和逻辑时间混在一起；C 常量化、结构清晰，用 `wallMs` 和 `ts` 把墙钟和逻辑时间分开，核心语义更正确，输入防御比 A 弱。

## 3. Neon 盲审 代码 A（Sol） vs 代码 B（Opus）
**1. 评分与结论**
- **代码 A：7.0 / 10** ｜ **代码 B：8.0 / 10**
- **胜出：代码 B**。其在类型建模、常量表达与租约状态机一致性上更适合生产核心代码。

**2. 致命缺陷清单**
- **代码 A**
  1. `release()` 传 `$now = null` 调用 `checkLease()`，**跳过租约过期校验**，已过期但尚未被复用的租约仍可被旧 owner 静默释放，破坏失租感知语义。
  2. `nextId()` 混淆「物理时钟回拨」与「序列号溢出借用未来时间」：单毫秒突发超过 `(maxRollbackMs + 1) * 4096` 个 ID 后，会因 `$previous['ts'] - $now > $maxRollbackMs` 误报时钟回拨异常。
  3. 校验时序与可维护性缺陷：`acquire()` 先触发 `$nowMs()` 副作用再验 `$ttlMs`；`renew()` 先 `checkLease()` 再验 `$ttlMs`，致非法 TTL 误抛 `RuntimeException`；全篇嵌套数组 + `2199023255551`/`4095`/`22` 等魔法数字。
- **代码 B**
  1. `nextId()` 在 `$ts === $epochMs && $nodeId === 0 && $seq === 0` 时返回 `0`，违背需求 **positive signed int（> 0）** 契约（代码 A 已显式规避）。
  2. `nextId()` 存在与 A 相同的**逻辑时钟超前误判回拨**缺陷，且序列溢出推进 `$ts = $lastTs + 1` 未防 `PHP_INT_MAX` 溢出（PHP 会静默转 `float` 导致后续位运算报错）。
  3. `now()` 未拦截负时间戳（`$now < 0` 会污染 `acquire()` 租约期），且 `renew()` 对空 `$ownerId` 抛 `InvalidArgumentException` 而非规格要求的 mismatch `RuntimeException`。

**3. 工程风格差异**
代码 A 偏「算法竞赛风」，短小紧凑且注重数值防溢出，但牺牲了类型建模、可读性与接口语义一致性；代码 B 偏「现代 PHP 8 生产工程风」，善用 `readonly` 值对象、常量与职责拆解，仅在极少数数学边界（0 值、负时钟、int 上限）略逊严谨。

=== RUN COMPLETE ===
