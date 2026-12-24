#!/usr/bin/env php
<?php

declare(strict_types=1);

// SandAdmin 1.x 核心纯净度门禁（S11）。
//   php tools/check-core-purity.php [--root=DIR] [--mode=strict|audit] [--json] [--schema-dump=FILE]
// strict：有违例即 exit 1，用作 1.0 发行门禁；audit：如实报告但 exit 0，供剥离过渡期盘点。

/** D01 冻结的 0015–0040 旧 AI 迁移文件名；只允许原样占位，禁止复号另写宿主表。 */
const FROZEN_AI_MIGRATIONS = [
    '0015_create_ai_usage.sql',
    '0016_add_ai_usage_org_time_index.sql',
    '0017_add_ai_usage_scene_time_index.sql',
    '0018_create_ai_tool_audit.sql',
    '0019_add_ai_tool_audit_org_time_index.sql',
    '0020_add_ai_tool_audit_actor_time_index.sql',
    '0021_create_ai_confirmation.sql',
    '0022_add_ai_confirmation_expire_time_index.sql',
    '0023_create_ai_org_config.sql',
    '0024_create_ai_quota.sql',
    '0025_create_ai_quota_lease.sql',
    '0026_add_ai_quota_lease_org_period_index.sql',
    '0027_add_ai_quota_lease_expire_time_index.sql',
    '0028_create_ai_provider.sql',
    '0029_add_ai_provider_org_status_index.sql',
    '0030_create_ai_conversation.sql',
    '0031_add_ai_conversation_actor_id_index.sql',
    '0032_create_ai_message.sql',
    '0033_add_ai_message_conversation_id_index.sql',
    '0034_add_ai_message_org_time_index.sql',
    '0035_create_ai_knowledge_collection.sql',
    '0036_add_ai_knowledge_collection_org_scope_index.sql',
    '0037_create_ai_knowledge_document.sql',
    '0038_add_ai_knowledge_document_org_collection_index.sql',
    '0039_create_ai_knowledge_chunk.sql',
    '0040_add_ai_knowledge_chunk_org_collection_index.sql',
];

/** D01 冻结迁移的权威 sha256；独立硬编码，避免重生成 schema-contract 后把改写误当新基线。 */
const FROZEN_AI_MIGRATION_SHA256 = [
    'PostgreSQL' => [
        '0015' => [
            'up' => '7b519b34c8019adf00d2ad7c59ddd45cec9dd85193d0279558ecd48046a26434',
            'down' => '3836dd6b2f369ac354d53df5dcd401a9b843cca7adddbc138873d36f647c641b',
        ],
        '0016' => [
            'up' => '6ef3c77f4811e1b1c7b0bc28795417d6294ea9895af6dc1f8d04c69b998f32d1',
            'down' => '787a3090a06942878c45bedbf14eb21d488a544df0521709417c81993f9d0092',
        ],
        '0017' => [
            'up' => '5d6a6668e0c318b787be5010722dd79640a660676ae0d07e5edfac134a70230e',
            'down' => '3b1ba5a9ad2034df24d29c1eae313fd8221b8e31a67d2a2494700e5b144ee111',
        ],
        '0018' => [
            'up' => '5e806cc0aba8b6aead4fe2490d6defa486dc18e2f1f77570e2cbf7a0f27f8bcf',
            'down' => 'ed9e620eb1287b8f8dbf4e55565cb550714db5f41f71d50df7086675dfc7a6be',
        ],
        '0019' => [
            'up' => '4ab156137bdf3db467dec698d5fc5ece30ae6d593bb8e4a5869be6730245b1b0',
            'down' => 'b36243ba47998bbd2b5fb028e077d0dcc5edd16c28915c5480bcccc62f5c1867',
        ],
        '0020' => [
            'up' => '2421c7473c42b123055a658ad2afaca8c4c6ad3f440cae8906492a6389de6d36',
            'down' => '7bf4c3ac9accdc32f0ce5ffab3ee396035a086472aa96e34d9ac1e59a99b7126',
        ],
        '0021' => [
            'up' => 'cee4c2073d8a6268e88b30d754d71a7f129d3871bfa6f73a8edac75d5219be23',
            'down' => 'ef118b119c0df7a488acca07d6ab520fbcbc57ce1457c18f466834768a5b220a',
        ],
        '0022' => [
            'up' => '5c26a52126036900575e02302e5394aff732875244ff80a755c7896190d9d1a8',
            'down' => '11d309669c9651a47a01ebba2dddc44c42817714b0e0a2f27a505f2f528fbab5',
        ],
        '0023' => [
            'up' => '70c4b55103d0d379011a0c3469e3eea15ba3f67cea977230e0a7a691a622e347',
            'down' => '1625e8362a7a50e506ba4487f82280d4f1df3ee92db18872df0395621c2a844b',
        ],
        '0024' => [
            'up' => '7dc43b3aeb2055f43c39b661dbbaf963c8e0218d10e7cac682ab76f7d3f87520',
            'down' => 'dd694ebaa618305c5dc0f7c121939060ed7538db89d65dd5437f2aca97555b3a',
        ],
        '0025' => [
            'up' => 'c5679794d65081b225054ecb3fe8f8b2224f3a5456e710e0c091a61727e9a3e8',
            'down' => '100ad4c1840fe27513836cf8670a6f417fdb5f564d91eba9fc219c4efd53bb4c',
        ],
        '0026' => [
            'up' => 'a04f857bf6ecee5c77405ed0a102ec2dba7757735d9ca906e6283befe914b6c5',
            'down' => '8863aa6e6fda817d4541262f8cb5ea951caf4e795439fc7c93e81cb17ce21fc8',
        ],
        '0027' => [
            'up' => '73ee56e35437c29a068b1cb2803d0c8b94eaebf87712d655f0eb46a572a8f555',
            'down' => 'a216b61c3807a3deddc1145a6c272915f01e33b47f71428a8b7dfd4db359615d',
        ],
        '0028' => [
            'up' => 'c3bad69c6f93ed0093e08c912f1718961a89a33735d917d6c1f73c050ae97eff',
            'down' => 'b9050f38810fd01accb43f86375423d483c039be4796ac213bb766f3a4908d98',
        ],
        '0029' => [
            'up' => 'e4a4dfdbd1686d94cf2c218ed575160f972ce2f10e03322092129d15f503b61e',
            'down' => 'b3fe2c14865c3cc2beadd79935d8a7faa10b1e08bbb07e66ddbdae40b85fe253',
        ],
        '0030' => [
            'up' => '5987ed5dc0ccf5cd06d28de367576ce53dc30dcd3cfd7a5d0028e1aeeca02db1',
            'down' => 'd40c4b685684ecde8a848bfb36c37818d236646619fe0e7da137a2567c757979',
        ],
        '0031' => [
            'up' => 'c4cf6ca91745d774cdf53ab24af58badc593c24ce500093a26e47ff3163c5f86',
            'down' => '14f13fd4a25b5c8499efdd3db84bbb019fbf7fa36d30b8c2ff9cbe3f5b5c1043',
        ],
        '0032' => [
            'up' => '917dab9c2f38804a8cd66c085965a22917b4e6deaac229fa95e6b288f70f9ff9',
            'down' => '673385fa795db912a20c1167162538b332833f48e74e97e260094fb6ad3000c7',
        ],
        '0033' => [
            'up' => '4516faab65123f2c4c9919c0b2efedfcda9c3e0ae7d55e7b0794c09e490a34e5',
            'down' => '08d9a94dbaf9d0b35c151917efdf44c14997624886d2d356197e7ad17bd490a4',
        ],
        '0034' => [
            'up' => '0af4747a5afd2f86bcbaadaa487042c778c5952f311113138102a97eaf348308',
            'down' => '00bd8811422ef0bf6b4d955a06e66a5074a34bc4c1a32056f81f7cca1f350449',
        ],
        '0035' => [
            'up' => '81d24f78858cec270cb52981f4566ef59573d120fc22d62a0d1ba1c3d8bb09d2',
            'down' => 'a23c81f762c88e5f3563b0814c4a8bcac4a9486e0cb1d61833357418d7ec3b54',
        ],
        '0036' => [
            'up' => 'd63e8e2cc29230ca7e91843e4c7632d73a6267bc636b7c36cef790041df3f78c',
            'down' => 'ef445825ef724d98154c684bd65cd26f474196e0b7df1c18a70dde00d70a796b',
        ],
        '0037' => [
            'up' => '3a2d117b864f6a1a6e2abd8447430f0b0f48b936ebc11923454d957de7af0c77',
            'down' => 'b55d6f896db0b0217a73c9dd7e5b369ef4e421306ce1753334f4d941edc35171',
        ],
        '0038' => [
            'up' => '99aec17c1d7bc01ac2fa258ec2acb0268ce27324af0856c6fac3e4b2e60694f9',
            'down' => '9516cce587f63be752c21e7ef52df2af97d50d14156a69fccf53fc79a8a8877c',
        ],
        '0039' => [
            'up' => '977fbd39a8d02c6cf437b36b1a9b6f0fdb78889c63cdc1b001b5584c2e6fab08',
            'down' => '5d3a3f6907e7a0be88ff0929a177f10ba23a33f8ca59d4a595b892087402c569',
        ],
        '0040' => [
            'up' => '59dd54ed618cd1b1fb130b1533f348c7152280781a265ab0e92c4cef096de5d6',
            'down' => '287ea8713eaf3f04a92b3d49c5e95b973578f7a51523f7f4722a37998bccf8ea',
        ],
    ],
    'MySQL' => [
        '0015' => [
            'up' => '308eb9801bba3f19c63ef90c808a48bbd81ae6644be8160f1265795aab609b36',
            'down' => 'd297b21c5fc5d17ab31f79b82b62f3f15d4cf679e12b800e770ee7892f407c81',
        ],
        '0016' => [
            'up' => '0b62ad74bcc28b2d239c1354bb926f7f3de1a6fa9030527ed8a31d76ddf7dde8',
            'down' => '21f7c9c511ecceb030d9f2132ac6f6625fd6c13122e41ff8d02bc9e6c914dfe8',
        ],
        '0017' => [
            'up' => 'bf97a1de102c2fd7011968a032ab6e1fc31433dafd7700ef885303514800d4d9',
            'down' => '9404d032f56915539d5ad54c7ad901a0bcfa2f96e44bafbbf3e8e2b4b1d6d468',
        ],
        '0018' => [
            'up' => 'f47dbcb4c2c2f448b191ce0f758d0e694185f336d6915c537bfcada6cad9132d',
            'down' => '83ddbd7f7b2ef5d6b4ec21359b1e87590c4485514d8ee714ca625432c6086da2',
        ],
        '0019' => [
            'up' => '5827cabfb4a8e4be9a1cdf96ead3010e9765492d36804bf0dde5f90420bb71fa',
            'down' => 'fb299fd565a7f58ac9063cbd6475dc7de8baff577120f907e66a21be89b898e1',
        ],
        '0020' => [
            'up' => '3eec01bab030424690a75da93e11c1cb9d6c2e8bc1f0bcbb27f664a0504db8eb',
            'down' => '31f1ecca68c1ce66015bf5e92027ac3dc7bfa4ac580416111b6405098f65ac05',
        ],
        '0021' => [
            'up' => '8506dffc81d2debb64d68bebffafd588fa7244dceb82a7c863ee7f804d7f5d91',
            'down' => 'a9c9bfa109855eab2910be607dadccb635fbc1d1b1dea885c1996d81ae084942',
        ],
        '0022' => [
            'up' => '771755eb57bc021af56097892834a883165eeb0ac6dd323f6023fbbaa93c5629',
            'down' => 'bb0c78c988be67890be9c2368ba93a8564c306cbe46937834867bdecb08c150e',
        ],
        '0023' => [
            'up' => 'd9f5fac780e16b3a4e4737e19b24cf1be5eaa16f2a0bca25eda0f0876fe71af4',
            'down' => '7ffac1f5bf3205db88bcd1f741adee8be6afc9c0b9c7449dbc26a91167b47aea',
        ],
        '0024' => [
            'up' => 'a9951acf8045f0a068fde40dfd14af3bcc4840c9185c7b5e58ae3a44d841fd9f',
            'down' => 'b515102f2e4f335cacd56f85ea9f7d1dec96bc8909dfe6f8be868843c3e56133',
        ],
        '0025' => [
            'up' => 'e1c1c9ee5b98c42766cae9fd43e3c5145dd856021f828c80f127d9c806d01a9d',
            'down' => '900930a812656e9065bf6db8d539774d82f495b8a219536ad00a7d6a18dd8c76',
        ],
        '0026' => [
            'up' => 'd5a0cd580130ef68a62a91342060df1f6acbd164fda1f3214dbb5921986be84f',
            'down' => 'cb29cfe8e1dcbda0e1ed57c7fb3308fcf2b69b35583f30dbdb01a75db5e7be95',
        ],
        '0027' => [
            'up' => 'a617f1529407798dc8dda77062cfb3a3bd172674d02206d39df9d5470af4a288',
            'down' => '3671766fbcf1842f8ab473aadb06441997201def319c957954b645e9c89fd355',
        ],
        '0028' => [
            'up' => 'ec61f910fd58213b4c082e0f291bd8b9e501c544752c67848cbe0be9b50ef896',
            'down' => '9a6318e3538f4c896ba65a1edab60726f05361844adc1d591cb2bfeb26086b7b',
        ],
        '0029' => [
            'up' => '6b052836803c0432719acaa2c4aa7dcd52b4ec38b5aaeaf40f16be146a678006',
            'down' => '6fc731c0f44950f11115c5600f3f530331e18e14c52fe523fe444622828e7172',
        ],
        '0030' => [
            'up' => '0ba869e80f1c450cfbe9ac48d19a9efe7246b7e64d4eb88e4c5f04c60ef7135d',
            'down' => '7ef950e4b2050f5a9fe02eee3922b96867162f92ba590ad1197e162462ca30e4',
        ],
        '0031' => [
            'up' => '295009eb8e24ef4a03903bdd66202755770f368d70f2545a1f4a26aae0dbc94e',
            'down' => '9903866f1fd1082f66c57f2f0a4915577b6c8967506958f85717c77bf46fe93b',
        ],
        '0032' => [
            'up' => 'cd8d6779bb88fe5bb8e5708c44d25606320d7434512d56778dc3a94772eb808d',
            'down' => '7764ed6a174a3586f9c9534313c6cc390821cfd7f4d4ef4199c686c020210567',
        ],
        '0033' => [
            'up' => 'f93f81a133c9402a116dcd166dccba101803ed6f3620047463b93c6c6853e504',
            'down' => 'f76827aa10b4b9f6d35cb52e46e4bc221612b3a98ebd22360e1a542ea4c200f3',
        ],
        '0034' => [
            'up' => '18d01c2218a9ddec63a6c34d5ac1ee6afffd45d692a0d719f93c62375f75c004',
            'down' => '624af58f13f53ad7729136a7ca6bd4d18daeb39a9ab1e62ea098e65a9675761f',
        ],
        '0035' => [
            'up' => '044aed8bde75b9f0bd73879a50df121983e7aa8135e21dfcef27184043c73d29',
            'down' => '9834a46733be4ab5d216efade1732b00aef0c8d4f970a94181f223e84a9a2842',
        ],
        '0036' => [
            'up' => '53975438aee9f395d3f52c66a017953988058aebe93264856adcfae727c48c6c',
            'down' => '7ebb6a53bfae7b0887ae79b1699e1abacaea907e4afe90274d99d96bcd363184',
        ],
        '0037' => [
            'up' => '3e87cc6ce7ff3008001bfa55872fdd76d7f99a9b094729e64ec37cc63d4a69f5',
            'down' => '7ce6e729ec61a431c1de1e122ea53ea0a1891a819243a06922a2a1e34e774ef0',
        ],
        '0038' => [
            'up' => 'd5240d7ac4cf2e74bce368d048e6c6b9fb83443828cbc4635fd8aa03e1024d58',
            'down' => '9f70f83596ca785fef942e29b7226070bdd5288e77f903c3b76a72b5cb093996',
        ],
        '0039' => [
            'up' => 'fc8d23172eef4d6e867245a83a38f3d5ec9c8635924b525081d493a0d7e8b834',
            'down' => 'cf1fb4fb920eeab9db9e7a0102870cfefa520c84d72dcd56b09cebc7dcd43f38',
        ],
        '0040' => [
            'up' => 'dad7993d85fa9059ea5f645ce4b9447e01254a9ba27531973339c08ccaa9ca6a',
            'down' => 'f5a9bf3bd1ce8c992c697bff99bb98214f14b1f511c08f09fdc45165d4a542cd',
        ],
    ],
];

const TEXT_EXTENSIONS = [
    'php', 'phtml', 'ts', 'tsx', 'js', 'jsx', 'vue', 'json', 'yaml', 'yml', 'xml', 'sql', 'md', 'txt', 'env', 'ini', 'css', 'html', 'dist', 'example', 'gitignore',
];

/** 已登记的脚本文本文件；脚本必须逐个登记，新增未登记脚本直接 fail-closed。 */
const REGISTERED_SCRIPT_FILES = [
    'server/plugin/sandadmin/tests/Support/tls/make-certs.sh',
    'server/plugin/sandadmin/tests/Support/tls/proxy.py',
];

/** 已登记的二进制格式；这些文件不做文本扫描，未登记格式一律 fail-closed。 */
const REGISTERED_BINARY_EXTENSIONS = [
    'png', 'jpg', 'jpeg', 'gif', 'webp', 'ico', 'svgz', 'woff', 'woff2', 'ttf', 'otf', 'eot', 'pdf', 'zip', 'gz', 'tgz', 'mp4', 'mov',
];

/** @return array{code:string,check:string,message:string,file:?string,line:?int} */
function purityViolation(string $code, string $check, string $message, ?string $file = null, ?int $line = null): array
{
    return [
        'code' => $code,
        'check' => $check,
        'message' => $message,
        'file' => $file,
        'line' => $line,
    ];
}

/** @param list<array<string,mixed>> $violations */
function purityAdd(array &$violations, string $code, string $check, string $message, ?string $file = null, ?int $line = null): void
{
    $violations[] = purityViolation($code, $check, $message, $file, $line);
}

/** @return list<string> 相对 root 的正斜杠文件路径；git 仓库只按 tracked 文件判定提交纯净度。 */
function purityListFiles(string $root): array
{
    $files = [];
    if (is_dir($root . '/.git')) {
        $raw = shell_exec('git -C ' . escapeshellarg($root) . ' ls-files -z 2>/dev/null');
        if (is_string($raw) && $raw !== '') {
            foreach (explode("\0", $raw) as $file) {
                if ($file !== '' && is_file($root . '/' . $file)) {
                    $files[] = str_replace('\\', '/', $file);
                }
            }
            sort($files);
            return $files;
        }
    }

    if (!is_dir($root)) {
        return [];
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    );
    foreach ($iterator as $item) {
        if (!$item instanceof SplFileInfo || !$item->isFile()) {
            continue;
        }
        $path = str_replace('\\', '/', $item->getPathname());
        $rel = substr($path, strlen(str_replace('\\', '/', $root)) + 1);
        if (str_starts_with($rel, '.git/')) {
            continue;
        }
        $files[] = $rel;
    }
    sort($files);
    return $files;
}

function purityIsTextFile(string $path): bool
{
    $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    return in_array($extension, TEXT_EXTENSIONS, true) || in_array(str_replace('\\', '/', $path), REGISTERED_SCRIPT_FILES, true);
}

function purityIsBinaryFile(string $path): bool
{
    $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    return in_array($extension, REGISTERED_BINARY_EXTENSIONS, true);
}

function purityIsScriptFile(string $path): bool
{
    $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    return in_array($extension, ['sh', 'bash', 'zsh', 'py', 'rb', 'pl'], true)
        && in_array(str_replace('\\', '/', $path), REGISTERED_SCRIPT_FILES, true);
}

/** 契约文档与 D01 冻结迁移是显式历史材料，不按业务残留计。 */
function purityIsAiWhitelist(string $rel): bool
{
    if (str_starts_with($rel, 'server/plugin/sandadmin/database/migrations/')) {
        return true;
    }
    if (str_starts_with($rel, 'server/plugin/sandadmin/docs/')) {
        return true;
    }
    if (str_starts_with($rel, 'server/plugin/sandadmin/contract/')) {
        return true;
    }
    return in_array($rel, ['contract/openapi.yaml', 'contract/api-conventions.md'], true);
}

/** 回归测试里的历史标识只是断言证据，不进入运行载荷，不按业务残留计。 */
function purityIsRegressionTestFile(string $rel): bool
{
    $name = basename($rel);
    return preg_match('/\.(?:test|spec)\.[tj]sx?$/', $name) === 1
        || str_contains($rel, '/tests/');
}

/**
 * 扫描 SandAI 业务态残留与前端硬编码插件入口。
 *
 * @param list<string> $files
 * @param list<array<string,mixed>> $violations
 */
function purityScanAiResidue(string $root, array $files, array &$violations): int
{
    $scanPrefixes = [
        'server/plugin/sandadmin/',
        'admin-web/src/',
        'server/config/',
        'config/',
    ];
    $scanned = 0;
    foreach ($files as $rel) {
        $inScope = false;
        foreach ($scanPrefixes as $prefix) {
            if (str_starts_with($rel, $prefix)) {
                $inScope = true;
                break;
            }
        }
        if (!$inScope || purityIsAiWhitelist($rel)) {
            continue;
        }
        if (!purityIsTextFile($rel)) {
            if (purityIsBinaryFile($rel) || purityIsScriptFile($rel)) {
                continue;
            }
            purityAdd($violations, 'CORE_UNREGISTERED_FILE_TYPE', 'scan_fail_closed', '扫描范围内出现未知扩展名或未登记的二进制/脚本文件，禁止静默跳过', $rel);
            continue;
        }
        $full = $root . '/' . $rel;
        if (!is_file($full)) {
            purityAdd($violations, 'CORE_FILE_UNREADABLE', 'scan_fail_closed', '纯净度扫描目标不可读或不是普通文件', $rel);
            continue;
        }
        $size = filesize($full);
        if ($size === false) {
            purityAdd($violations, 'CORE_FILE_UNREADABLE', 'scan_fail_closed', '纯净度扫描目标大小读取失败', $rel);
            continue;
        }
        if ($size > 2_000_000) {
            purityAdd($violations, 'CORE_FILE_SCAN_LIMIT_EXCEEDED', 'scan_fail_closed', '纯净度扫描目标超过 2MB，严格禁止静默跳过', $rel);
            continue;
        }
        $scanned++;
        $regressionTestFile = purityIsRegressionTestFile($rel);
        if (!$regressionTestFile && preg_match('#/(?:Domain|Module|Infra)/Ai(?:/|$)#', $rel) === 1) {
            purityAdd($violations, 'AI_PATH_RESIDUE', 'sandai_zero_residue', '核心目录仍含 Domain/Module/Infra 的 Ai 业务代码路径', $rel);
        }
        $content = file_get_contents($full);
        if (!is_string($content)) {
            purityAdd($violations, 'CORE_FILE_UNREADABLE', 'scan_fail_closed', '纯净度扫描目标读取失败', $rel);
            continue;
        }
        $lines = explode("\n", $content);
        foreach ($lines as $index => $line) {
            $lineNumber = $index + 1;
            if (!$regressionTestFile && preg_match('/\b(?:Domain|Module|Infra)\\\\Ai(?:\\\\|;)/', $line) === 1) {
                purityAdd($violations, 'AI_NAMESPACE_RESIDUE', 'sandai_zero_residue', '仍引用内核 Ai 分层命名空间', $rel, $lineNumber);
            }
            if (!$regressionTestFile && preg_match('/\bsand_ai_[a-z0-9_]+\b/', $line) === 1) {
                purityAdd($violations, 'AI_TABLE_REFERENCE', 'sandai_zero_residue', '核心业务文件仍直接引用 sand_ai_* 表', $rel, $lineNumber);
            }
            if (!$regressionTestFile && preg_match('/\bsand_ai\.[a-z0-9_.-]+/', $line) === 1) {
                purityAdd($violations, 'AI_EXTENSION_RESIDUE', 'frontend_menu_purity', '默认扩展槽或配置仍引用 sand_ai 扩展点', $rel, $lineNumber);
            }
            if (!$regressionTestFile && preg_match('/\bai:[a-z0-9_*:-]+/', $line) === 1) {
                purityAdd($violations, 'AI_PERMISSION_RESIDUE', 'sandai_zero_residue', '权限、菜单或配置仍保留 ai:* 域', $rel, $lineNumber);
            }
            $quotedAiRoute = preg_match('#["\'`]/api/admin/v1/ai(?:/|["\'`])#', $line) === 1
                || preg_match('#["\'`]/ai(?:/|["\'`])#', $line) === 1
                || preg_match('/\bpath\s*:\s*["\']ai(?:\/|["\'])/', $line) === 1
                || preg_match('#(?:^|[\s:=(\["\'])/(?:api/admin/v1/)?ai(?:/|$)#', $line) === 1;
            if (!$regressionTestFile && $quotedAiRoute) {
                purityAdd($violations, 'AI_ROUTE_RESIDUE', 'sandai_zero_residue', '路由或前端页面仍保留 AI 入口', $rel, $lineNumber);
            }
            if (!$regressionTestFile && preg_match('/\b(?:menu|name|key|label|path)\b[^\n]*["\']ai["\']/i', $line) === 1) {
                purityAdd($violations, 'AI_MENU_RESIDUE', 'frontend_menu_purity', '默认菜单或前端导航仍保留 AI 菜单项', $rel, $lineNumber);
            }
            $pluginDeadlinkExempt = str_starts_with($rel, 'admin-web/src/plugins/') || str_starts_with($rel, 'admin-web/src/' . 'mocks/');
            $frontendTestFile = preg_match('/\.(?:test|spec)\.[tj]sx?$/', basename($rel)) === 1;
            $commentLine = preg_match('/^\s*(?:\/\/|\*|\/\*)/', $line) === 1;
            $concretePluginPath = preg_match('~["\'`]/plugin/(?!:pluginCode)[a-z0-9][a-z0-9-]*(?:[/"\'`?#]|$)~', $line) === 1;
            if (str_starts_with($rel, 'admin-web/src/') && !$pluginDeadlinkExempt && !$frontendTestFile && !$commentLine && $concretePluginPath) {
                purityAdd($violations, 'FRONTEND_PLUGIN_DEADLINK', 'frontend_menu_purity', '宿主前端硬编码插件页面路径，零插件安装会产生死链', $rel, $lineNumber);
            }
        }
    }
    return $scanned;
}

/** @return list<string> */
function purityFrozenNames(): array
{
    return FROZEN_AI_MIGRATIONS;
}

/**
 * 检查一个方言迁移目录。
 *
 * @param list<string> $files
 * @param list<array<string,mixed>> $violations
 * @return array<string,string> 数字号到相对路径
 */
function purityScanMigrationDir(string $root, array $files, string $dir, string $dialect, array &$violations): array
{
    $byNumber = [];
    $frozen = purityFrozenNames();
    foreach ($files as $rel) {
        if (!str_starts_with($rel, $dir . '/')) {
            continue;
        }
        if ($dialect === 'PostgreSQL' && str_starts_with($rel, $dir . '/mysql/')) {
            continue;
        }
        $base = basename($rel);
        if (!preg_match('/^(\d{4})_.+\.sql$/', $base, $match) || str_ends_with($base, '.down.sql')) {
            continue;
        }
        $number = $match[1];
        if (isset($byNumber[$number])) {
            purityAdd($violations, 'DB_DUPLICATE_MIGRATION_NUMBER', 'database_object_inventory', "{$dialect} 迁移号 {$number} 被多份迁移复用", $rel);
        }
        $byNumber[$number] = $rel;
        $serial = (int) $number;
        if ($serial >= 15 && $serial <= 40 && !in_array($base, $frozen, true)) {
            purityAdd($violations, 'DB_FROZEN_RANGE_REUSED', 'database_object_inventory', "D01 冻结号段 {$number} 出现非冻结白名单迁移 {$base}", $rel);
        }

        $full = $root . '/' . $rel;
        if (!is_file($full)) {
            purityAdd($violations, 'DB_MIGRATION_FILE_UNREADABLE', 'scan_fail_closed', '迁移文件不可读或不是普通文件', $rel);
            continue;
        }
        $content = file_get_contents($full);
        if (!is_string($content)) {
            purityAdd($violations, 'DB_MIGRATION_FILE_UNREADABLE', 'scan_fail_closed', '迁移文件读取失败', $rel);
            continue;
        }
        foreach (explode("\n", $content) as $index => $line) {
            if (preg_match('/\bCREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?(?:[a-zA-Z0-9_]+\.)?([a-zA-Z0-9_]+)/i', $line, $tableMatch) === 1) {
                $table = strtolower($tableMatch[1]);
                if ($serial >= 15 && $serial <= 40 && !str_starts_with($table, 'sand_ai_')) {
                    purityAdd($violations, 'DB_FROZEN_RANGE_HOST_TABLE', 'database_object_inventory', "D01 冻结号段 {$number} 创建或复写宿主表 {$table}", $rel, $index + 1);
                    continue;
                }
                if (str_starts_with($table, 'sand_ai_')) {
                    if (!in_array($base, $frozen, true)) {
                        purityAdd($violations, 'DB_AI_TABLE_IN_CORE', 'database_object_inventory', "非冻结迁移创建 AI 表 {$table}", $rel, $index + 1);
                    }
                    continue;
                }
                if (!str_starts_with($table, 'sand_system_')) {
                    purityAdd($violations, 'DB_UNREGISTERED_PLUGIN_TABLE', 'database_object_inventory', "宿主迁移创建未登记核心表 {$table}，疑似插件表混入", $rel, $index + 1);
                }
                continue;
            }
            if ($serial >= 15 && $serial <= 40 && preg_match('/\bALTER\s+TABLE\s+(?:IF\s+EXISTS\s+)?(?:[a-zA-Z0-9_]+\.)?(sand_system_[a-zA-Z0-9_]+)/i', $line, $alterMatch) === 1) {
                purityAdd($violations, 'DB_FROZEN_RANGE_HOST_TABLE', 'database_object_inventory', "D01 冻结号段 {$number} 复写宿主表 " . strtolower($alterMatch[1]), $rel, $index + 1);
            }
        }
    }
    return $byNumber;
}

/** @return array<string,string> 冻结迁移号到规范 up 文件名 */
function purityFrozenNameMap(): array
{
    $result = [];
    foreach (FROZEN_AI_MIGRATIONS as $name) {
        $number = substr($name, 0, 4);
        $result[$number] = $name;
    }
    return $result;
}

/**
 * 冻结迁移不仅文件名不能复用，字节内容也不许复写；按门禁内硬编码的 D01 权威摘要核验。
 *
 * @param list<string> $files
 * @param list<array<string,mixed>> $violations
 */
function purityCheckFrozenHashes(string $root, array $files, string $dir, string $dialect, array &$violations): void
{
    $upNames = purityFrozenNameMap();
    foreach ($files as $rel) {
        if (!str_starts_with($rel, $dir . '/')) {
            continue;
        }
        if ($dialect === 'PostgreSQL' && str_starts_with($rel, $dir . '/mysql/')) {
            continue;
        }
        $base = basename($rel);
        if (!preg_match('/^(\d{4})_.+\.sql$/', $base, $match)) {
            continue;
        }
        $number = $match[1];
        $serial = (int) $number;
        if ($serial < 15 || $serial > 40 || !isset($upNames[$number])) {
            continue;
        }
        $upName = $upNames[$number];
        $downName = preg_replace('/\.sql$/', '.down.sql', $upName);
        $kind = str_ends_with($base, '.down.sql') ? 'down' : 'up';
        $expectedName = $kind === 'down' ? $downName : $upName;
        if ($base !== $expectedName) {
            continue; // 非冻结文件名已由 DB_FROZEN_RANGE_REUSED 报告
        }
        $expectedHash = FROZEN_AI_MIGRATION_SHA256[$dialect][$number][$kind] ?? null;
        if (!is_string($expectedHash) || $expectedHash === '') {
            purityAdd($violations, 'DB_FROZEN_HASH_UNVERIFIABLE', 'database_object_inventory', "{$dialect} 冻结迁移 {$base} 缺少门禁内置 D01 权威摘要", $rel);
            continue;
        }
        $fileHash = hash_file('sha256', $root . '/' . $rel);
        if (!is_string($fileHash) || strtolower($fileHash) !== $expectedHash) {
            purityAdd($violations, 'DB_FROZEN_MIGRATION_REWRITTEN', 'database_object_inventory', "{$dialect} 冻结迁移 {$base} 内容摘要与 D01 冻结摘要不一致", $rel);
        }
    }
}


/** @param array<string,string> $migrations @return array<string,string> 迁移号到 up 文件 sha256 */
function purityMigrationSha256Map(string $root, array $migrations): array
{
    $hashes = [];
    foreach ($migrations as $number => $rel) {
        $hash = hash_file('sha256', $root . '/' . $rel);
        if (is_string($hash)) {
            $hashes[$number] = strtolower($hash);
        }
    }
    ksort($hashes, SORT_STRING);
    return $hashes;
}

/** @return list<string> 空安装末端终态核心表名（仅 table 对象，去掉类型与 schema 前缀） */
function purityTerminalCoreTables(string $file, string $check, array &$violations): array
{
    $relFile = str_replace('\\', '/', $file);
    if (!is_file($file)) {
        purityAdd($violations, 'DB_SCHEMA_CONTRACT_MISSING', $check, '缺少迁移 schema-contract.json：' . $file);
        return [];
    }
    $raw = file_get_contents($file);
    if (!is_string($raw) || trim($raw) === '') {
        purityAdd($violations, 'DB_SCHEMA_CONTRACT_INVALID', $check, 'schema-contract.json 不可读或为空', $relFile);
        return [];
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        purityAdd($violations, 'DB_SCHEMA_CONTRACT_INVALID', $check, 'schema-contract.json 不是合法 JSON', $relFile);
        return [];
    }
    $host = $decoded['namespaces']['host'] ?? null;
    $objects = is_array($host) ? ($host['managed_objects'] ?? null) : null;
    if (!is_array($objects)) {
        purityAdd($violations, 'DB_SCHEMA_CONTRACT_SHAPE_INVALID', $check, 'schema-contract.json 缺少 namespaces.host.managed_objects 数组', $relFile);
        return [];
    }
    if ($objects === []) {
        purityAdd($violations, 'DB_SCHEMA_CONTRACT_EMPTY', $check, 'schema-contract.json 核心对象清单为空', $relFile);
        return [];
    }
    foreach ($objects as $object) {
        if (!is_string($object)) {
            purityAdd($violations, 'DB_SCHEMA_CONTRACT_SHAPE_INVALID', $check, 'schema-contract.json managed_objects 含非字符串条目', $relFile);
        }
    }

    // managed_objects 是历史受管全集，已 drop 的对象也会保留；纯净度判断必须用
    // 最新已审定版本的 objects 终态，否则 N10 删除 AI 表后仍会被历史登记误拦。
    $versions = is_array($host) ? ($host['versions'] ?? null) : null;
    if (!is_array($versions)) {
        purityAdd($violations, 'DB_SCHEMA_CONTRACT_SHAPE_INVALID', $check, 'schema-contract.json 缺少 namespaces.host.versions 对象', $relFile);
        return [];
    }
    $terminalVersion = null;
    $terminalObjects = null;
    foreach ($versions as $version => $entry) {
        if (!is_string($version) || preg_match('/^\d{4}$/', $version) !== 1 || !is_array($entry)) {
            continue;
        }
        $entryObjects = $entry['objects'] ?? null;
        if (($entry['complete'] ?? null) !== true || !is_array($entryObjects)) {
            continue;
        }
        if ($terminalVersion === null || strcmp($version, $terminalVersion) > 0) {
            $terminalVersion = $version;
            $terminalObjects = $entryObjects;
        }
    }
    if (!is_array($terminalObjects)) {
        purityAdd($violations, 'DB_SCHEMA_CONTRACT_SHAPE_INVALID', $check, 'schema-contract.json 缺少已审定版本的终态 objects', $relFile);
        return [];
    }

    $tables = [];
    foreach (array_keys($terminalObjects) as $object) {
        $object = (string) $object;
        if (!str_starts_with($object, 'table:')) {
            continue;
        }
        $name = substr($object, strlen('table:'));
        $parts = explode('.', $name);
        $table = end($parts);
        if ($table !== '') {
            $tables[] = strtolower($table);
        }
    }
    sort($tables);
    $tables = array_values(array_unique($tables));
    if ($tables === []) {
        purityAdd($violations, 'DB_SCHEMA_CONTRACT_EMPTY', $check, 'schema-contract.json 最新终态未登记任何核心表对象', $relFile);
    }
    return $tables;
}

/**
 * 校验 D01、核心表登记与 PG/MySQL 空安装结构一致性。
 *
 * @param list<string> $files
 * @param list<array<string,mixed>> $violations
 */
function purityScanDatabase(string $root, array $files, ?string $schemaDump, bool $requireSchemaDump, array &$violations): int
{
    $base = 'server/plugin/sandadmin/database/migrations';
    $pg = purityScanMigrationDir($root, $files, $base, 'PostgreSQL', $violations);
    $mysql = purityScanMigrationDir($root, $files, $base . '/mysql', 'MySQL', $violations);
    foreach ($pg as $number => $rel) {
        if (!isset($mysql[$number])) {
            purityAdd($violations, 'DB_MIGRATION_DIALECT_UNPAIRED', 'database_object_inventory', "PostgreSQL 迁移 {$number} 缺 MySQL 配对", $rel);
        }
    }
    foreach ($mysql as $number => $rel) {
        if (!isset($pg[$number])) {
            purityAdd($violations, 'DB_MIGRATION_DIALECT_UNPAIRED', 'database_object_inventory', "MySQL 迁移 {$number} 缺 PostgreSQL 配对", $rel);
        }
    }

    $pgContract = $root . '/' . $base . '/schema-contract.json';
    $mysqlContract = $root . '/' . $base . '/mysql/schema-contract.json';
    purityCheckFrozenHashes($root, $files, $base, 'PostgreSQL', $violations);
    purityCheckFrozenHashes($root, $files, $base . '/mysql', 'MySQL', $violations);
    $pgTables = purityTerminalCoreTables($pgContract, 'database_object_inventory', $violations);
    $mysqlTables = purityTerminalCoreTables($mysqlContract, 'database_object_inventory', $violations);
    foreach (['pgsql' => $pgTables, 'mysql' => $mysqlTables] as $driver => $tables) {
        foreach ($tables as $table) {
            if (str_starts_with($table, 'sand_ai_')) {
                purityAdd($violations, 'DB_AI_TABLE_IN_SCHEMA', 'database_object_inventory', "{$driver} 核心 schema-contract 仍登记 AI 表 {$table}", str_replace($root . '/', '', $driver === 'pgsql' ? $pgContract : $mysqlContract));
            }
        }
    }
    $pgCore = array_values(array_filter($pgTables, static fn (string $table): bool => !str_starts_with($table, 'sand_ai_')));
    $mysqlCore = array_values(array_filter($mysqlTables, static fn (string $table): bool => !str_starts_with($table, 'sand_ai_')));
    $onlyPg = array_values(array_diff($pgCore, $mysqlCore));
    $onlyMysql = array_values(array_diff($mysqlCore, $pgCore));
    if ($onlyPg !== [] || $onlyMysql !== []) {
        purityAdd(
            $violations,
            'DB_CORE_TABLE_MISMATCH',
            'dual_database_empty_install',
            'PG/MySQL 核心基础表不一致；仅 PG：' . implode(',', $onlyPg) . '；仅 MySQL：' . implode(',', $onlyMysql),
            $base . '/schema-contract.json',
        );
    }

    if ($requireSchemaDump && $schemaDump === null) {
        purityAdd($violations, 'DB_SCHEMA_DUMP_MISSING', 'dual_database_empty_install', 'strict 模式必须提供 PG/MySQL 双库空安装证据 --schema-dump', null);
    }
    if ($schemaDump !== null) {
        $rawDump = file_get_contents($schemaDump);
        if (!is_string($rawDump) || trim($rawDump) === '') {
            purityAdd($violations, 'DB_SCHEMA_DUMP_INVALID', 'dual_database_empty_install', '--schema-dump 不可读或为空', $schemaDump);
            $decoded = null;
        } else {
            $decoded = json_decode($rawDump, true);
        }
        if (!is_array($decoded)) {
            purityAdd($violations, 'DB_SCHEMA_DUMP_INVALID', 'dual_database_empty_install', '--schema-dump 不是合法 JSON', $schemaDump);
        } else {
            $expected = array_values(array_unique(array_merge($pgCore, $mysqlCore)));
            sort($expected);
            foreach (['pgsql', 'mysql'] as $driver) {
                $driverEvidence = $decoded[$driver] ?? $decoded['tables'][$driver] ?? null;
                $dumpTableSource = $driverEvidence;
                if (is_array($dumpTableSource) && is_array($dumpTableSource['tables'] ?? null)) {
                    $dumpTableSource = $dumpTableSource['tables'];
                }
                if (!is_array($dumpTableSource)) {
                    purityAdd($violations, 'DB_SCHEMA_DUMP_DRIVER_MISSING', 'dual_database_empty_install', "schema dump 缺少 {$driver} 表清单", $schemaDump);
                    continue;
                }
                if ($requireSchemaDump) {
                    $evidenceKind = is_array($driverEvidence) ? ($driverEvidence['evidence'] ?? null) : null;
                    $migrationFiles = is_array($driverEvidence) ? ($driverEvidence['migration_files'] ?? null) : null;
                    $migrationHashes = is_array($driverEvidence) ? ($driverEvidence['migration_sha256'] ?? null) : null;
                    if (is_array($migrationHashes)) {
                        ksort($migrationHashes, SORT_STRING);
                    }
                    $expectedMigrationFiles = $driver === 'pgsql' ? count($pg) : count($mysql);
                    $expectedMigrationHashes = purityMigrationSha256Map($root, $driver === 'pgsql' ? $pg : $mysql);
                    if ($evidenceKind !== 'actual-empty-install-migration-probe'
                        || !is_int($migrationFiles)
                        || $migrationFiles !== $expectedMigrationFiles
                        || $migrationHashes !== $expectedMigrationHashes) {
                        purityAdd($violations, 'DB_SCHEMA_DUMP_EVIDENCE_INVALID', 'dual_database_empty_install', "strict 模式 {$driver} 证据必须来自同一候选真实空库迁移现场探针，手写表名数组或跨候选证据无效", $schemaDump);
                    }
                }
                if ($requireSchemaDump && $dumpTableSource === []) {
                    purityAdd($violations, 'DB_SCHEMA_DUMP_DRIVER_EMPTY', 'dual_database_empty_install', "strict 模式空安装证据缺少 {$driver} 实表清单", $schemaDump);
                    continue;
                }
                $installedTables = [];
                foreach ($dumpTableSource as $item) {
                    if (is_string($item) || is_int($item)) {
                        $installedTables[] = strtolower((string) $item);
                    }
                }
                $installedTables = array_values(array_unique($installedTables));
                sort($installedTables);
                $missing = array_values(array_diff($expected, $installedTables));
                $unexpected = array_values(array_diff($installedTables, $expected));
                if ($missing !== [] || $unexpected !== []) {
                    purityAdd(
                        $violations,
                        'DB_EMPTY_INSTALL_TABLE_MISMATCH',
                        'dual_database_empty_install',
                        "{$driver} 空安装表结构与契约不一致；缺少：" . implode(',', $missing) . '；多出：' . implode(',', $unexpected),
                        $schemaDump,
                    );
                }
            }
        }
    }
    return count($pg) + count($mysql);
}

/**
 * 检查 vendor 未发包代码、生成物和临时垃圾。
 *
 * @param list<string> $files
 * @param list<array<string,mixed>> $violations
 */
function purityScanVendorArtifacts(string $root, array $files, array &$violations): int
{
    $scanned = 0;
    foreach ($files as $rel) {
        $scanned++;
        if (preg_match('#(^|/)output(/|$)#', $rel) === 1) {
            purityAdd($violations, 'GENERATED_OUTPUT_RESIDUE', 'generated_tree_purity', '仓库含 output/ 临时产物', $rel);
        }
        if (preg_match('#(^|/)(node_modules|admin-web/dist|web/dist|server/runtime)(/|$)#', $rel) === 1) {
            purityAdd($violations, 'GENERATED_BUILD_ARTIFACT_COMMITTED', 'generated_tree_purity', '受管构建或运行生成物被提交', $rel);
        }
        if (preg_match('/\.(?:log|tmp)$/i', $rel) === 1 || in_array(basename($rel), ['.phpunit.result.cache', '.eslintcache'], true)) {
            purityAdd($violations, 'TEMP_ARTIFACT_COMMITTED', 'generated_tree_purity', '日志、临时文件或测试缓存被提交', $rel);
        }
        if (preg_match('/\.(?:png|jpg|jpeg|webp|mp4|mov)$/i', $rel) === 1
            && preg_match('#(^|/)(output|tmp|temp)(/|$)#', $rel) === 1) {
            purityAdd($violations, 'TEMP_SCREENSHOT_COMMITTED', 'generated_tree_purity', '临时截图或录屏产物被提交', $rel);
        }
    }

    $vendorPrefix = 'server/vendor/';
    $vendorFiles = array_values(array_filter($files, static fn (string $rel): bool => str_starts_with($rel, $vendorPrefix)));
    if ($vendorFiles === []) {
        return $scanned;
    }
    $lockFile = $root . '/server/composer.lock';
    $lock = is_file($lockFile) ? json_decode((string) file_get_contents($lockFile), true) : null;
    if (!is_array($lock)) {
        purityAdd($violations, 'VENDOR_LOCK_MISSING', 'generated_tree_purity', 'server/vendor 存在但 composer.lock 缺失或非法，无法证明来源', 'server/composer.lock');
        return $scanned;
    }
    $packageNames = [];
    foreach (['packages', 'packages-dev'] as $section) {
        foreach (($lock[$section] ?? []) as $package) {
            if (is_array($package) && is_string($package['name'] ?? null)) {
                $packageNames[$package['name']] = true;
            }
        }
    }
    $packageDirs = [];
    foreach ($vendorFiles as $rel) {
        $tail = substr($rel, strlen($vendorPrefix));
        $parts = explode('/', $tail);
        if (count($parts) < 2 || in_array($parts[0], ['composer', 'bin'], true)) {
            continue;
        }
        $packageDirs[$parts[0] . '/' . $parts[1]] = true;
    }
    foreach (array_keys($packageDirs) as $package) {
        if (in_array($package, ['supdger/sand-core', 'supdger/sand-package'], true)) {
            purityAdd($violations, 'VENDOR_UNPUBLISHED_COMPONENT', 'generated_tree_purity', "未发包自有组件 {$package} 混入 server/vendor", 'server/vendor/' . $package);
            continue;
        }
        if (!isset($packageNames[$package])) {
            purityAdd($violations, 'VENDOR_UNPUBLISHED_COMPONENT', 'generated_tree_purity', "server/vendor/{$package} 不在 composer.lock 登记，疑似未发包代码", 'server/vendor/' . $package);
        }
    }
    return $scanned;
}

/** @param list<array<string,mixed>> $violations @return array<string,mixed> */
function purityReport(string $root, string $mode, array $violations, array $stats): array
{
    $byCode = [];
    $byCheck = [];
    foreach ($violations as $violation) {
        $code = (string) $violation['code'];
        $check = (string) $violation['check'];
        $byCode[$code] = ($byCode[$code] ?? 0) + 1;
        $byCheck[$check] = ($byCheck[$check] ?? 0) + 1;
    }
    ksort($byCode);
    ksort($byCheck);
    return [
        'tool' => 'check-core-purity',
        'mode' => $mode,
        'root' => $root,
        'passed' => $violations === [],
        'summary' => [
            'violations' => count($violations),
            'by_code' => $byCode,
            'by_check' => $byCheck,
        ],
        'stats' => $stats,
        'violations' => $violations,
    ];
}

$root = dirname(__DIR__);
$mode = 'strict';
$json = false;
$schemaDump = null;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--root=')) {
        $root = substr($arg, strlen('--root='));
    } elseif (str_starts_with($arg, '--mode=')) {
        $mode = substr($arg, strlen('--mode='));
    } elseif (str_starts_with($arg, '--schema-dump=')) {
        $schemaDump = substr($arg, strlen('--schema-dump='));
    } elseif ($arg === '--json') {
        $json = true;
    } else {
        fwrite(STDERR, "用法：php {$argv[0]} [--root=DIR] [--mode=strict|audit] [--json] [--schema-dump=FILE]\n");
        exit(2);
    }
}
if (!in_array($mode, ['strict', 'audit'], true)) {
    fwrite(STDERR, "--mode 只接受 strict 或 audit\n");
    exit(2);
}
$resolvedRoot = realpath($root);
if ($resolvedRoot === false || !is_dir($resolvedRoot)) {
    fwrite(STDERR, "root 不存在：{$root}\n");
    exit(2);
}
if ($schemaDump !== null && !is_file($schemaDump)) {
    fwrite(STDERR, "schema dump 不存在：{$schemaDump}\n");
    exit(2);
}

$files = purityListFiles($resolvedRoot);
$violations = [];
$stats = [
    'files_total' => count($files),
    'ai_frontend_files_scanned' => purityScanAiResidue($resolvedRoot, $files, $violations),
];
$stats['migration_files_scanned'] = purityScanDatabase($resolvedRoot, $files, $schemaDump, $mode === 'strict', $violations);
$stats['generated_vendor_files_scanned'] = purityScanVendorArtifacts($resolvedRoot, $files, $violations);
$report = purityReport($resolvedRoot, $mode, $violations, $stats);

if ($json) {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
} else {
    echo '核心纯净度检查（' . $mode . '）：' . ($report['passed'] ? 'PASS' : 'FAIL') . "\n";
    echo '扫描文件 ' . $stats['files_total'] . ' 个，违例 ' . count($violations) . " 条\n";
    foreach (array_slice($violations, 0, 100) as $violation) {
        $where = ($violation['file'] ?? '-') . ($violation['line'] === null ? '' : ':' . $violation['line']);
        echo '[' . $violation['code'] . '] ' . $where . ' ' . $violation['message'] . "\n";
    }
    if (count($violations) > 100) {
        echo '……其余 ' . (count($violations) - 100) . " 条请用 --json 查看\n";
    }
}

if ($mode === 'audit') {
    exit(0);
}
exit($violations === [] ? 0 : 1);
