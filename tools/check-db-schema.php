#!/usr/bin/env php
<?php

declare(strict_types=1);

// 双库迁移静态门禁：连续序号、双库配对、冻结字节、Expand-Contract、外键同型。
// 用法：php tools/check-db-schema.php [--pg-dir DIR] [--mysql-dir DIR] [--format=text|json]
// 退出码：0 通过；1 有违规；2 用法/环境错误。只读文件，不连接数据库。

const DBGATE_FROZEN_HASHES = [
    'pgsql' => [
        '0001_baseline_1_0_0.sql' => 'd2dc35f04f9f50494ac5250379ded6dd03f642ba70a18d60bc4f27bb529fe232',
        '0002_add_dict_type_extension_key.sql' => '34e94ce2e19cc67e01cd190f29ccfcf125070fc9c4414734b5bc4edaecc2dac8',
        '0003_add_lifecycle_request_stage_key.sql' => '0e33062d870a5242709857bfb4922a8bb442e6a6cbc0872727a45ca3f07c6616',
        '0004_widen_announcement_level.down.sql' => '68c5051c1eefbd231b08c27759cf1495e5a2f52ca2aacd87a054e85085ce38bd',
        '0004_widen_announcement_level.sql' => 'baf74e09757e4623b37dac9634fa1ae68365857dc46f9e5887bc9d9ba62bcad9',
        '0005_add_dict_item_ref.down.sql' => 'd88803f02460ac73592102afd4876d53bd59e40d85d89120b050195574c1adaa',
        '0005_add_dict_item_ref.sql' => '0d3ee728f430e2bbb6bfd5966cf1738903e8d6f81f5f6e1a418655cc66b34b95',
        '0006_suspend_plugin_override.down.sql' => '27a9a91059f2ea8e0ef6f698430c157bc22a77c6bea48e8123bc984b5765ac61',
        '0006_suspend_plugin_override.sql' => 'cd0f6a4b241eaace09b1c27381e45e183d5c22ded07cc2f93f4c0d69735823de',
        '0007_align_metric_sample_columns.down.sql' => 'ca4908698ca1804f8272eba5ca21b52040d391a49657b918684f77e42b8b86a8',
        '0007_align_metric_sample_columns.sql' => '8414573a1d3a32f549accb9b57d8061b6a892e47e5b98479c5b21814100668a8',
    ],
    'mysql' => [
        '0001_baseline_1_0_0.sql' => '1436f225c1b264a00363acc8badc4f5daafa75a6a3afcfe3c36c40aee8cf244c',
        '0002_add_dict_type_extension_key.sql' => 'd7ccadf09bfd7f603914f56e877f491f1e0df36cd97f27b3ebb8aa016bff4c23',
        '0003_add_lifecycle_request_stage_key.sql' => '35581e3e18e8900881437a1cb61faecefc006b38f621ce10f1ff161d8c9a9420',
        '0004_widen_announcement_level.down.sql' => '440b4885e2ee9c9e992ed861d070bb768218dc7648d826fa3fcb7a7b790b2601',
        '0004_widen_announcement_level.sql' => 'efb969dea340c81ab79c05b2c1042a73708ccd0a8db306e78b0b2468ce914e12',
        '0005_add_dict_item_ref.down.sql' => '54117f5faa8013e2260ed46b3450681519a39381905ba95c5ce356dfbe51af44',
        '0005_add_dict_item_ref.sql' => '74efd06f2b5e3f026cad756cc444ab7eedd63fed8a21b83a74bf35e9eec5db00',
        '0006_suspend_plugin_override.down.sql' => '606ff21db46d1f374002dba3c08f075fa164ad1d8d0c9de7d33a6484e379cc84',
        '0006_suspend_plugin_override.sql' => '8d4aa3fb6c2bdd29e4c1eb7cdff7c615a89d87c8a5fb6754c8a905a7d8e13c57',
        '0007_align_metric_sample_columns.down.sql' => '54498cf76882c2220223ab122c268feb71fcee0e72dc1356aa73ddc52815b534',
        '0007_align_metric_sample_columns.sql' => '09fa05922c286e0d6b0f45e862cb1931d35f26da277ed6507844b5b355e9e5b0',
    ],
];

/**
 * D01 冻结锚点：SandAI 占用过的宿主编号区与双库全部 up/down 摘要（每库 52 份）。
 * 退役清单必须与此逐项相同；清单自报的范围和条目不作校验依据。
 */
const DBGATE_RETIRED_FROM = '0015';
const DBGATE_RETIRED_TO = '0040';
const DBGATE_RETIRED_NEXT = '0041';
const DBGATE_RETIRED_HASHES = [
    'pgsql' => [
        '0015_create_ai_usage.down.sql' => '3836dd6b2f369ac354d53df5dcd401a9b843cca7adddbc138873d36f647c641b',
        '0015_create_ai_usage.sql' => '7b519b34c8019adf00d2ad7c59ddd45cec9dd85193d0279558ecd48046a26434',
        '0016_add_ai_usage_org_time_index.down.sql' => '787a3090a06942878c45bedbf14eb21d488a544df0521709417c81993f9d0092',
        '0016_add_ai_usage_org_time_index.sql' => '6ef3c77f4811e1b1c7b0bc28795417d6294ea9895af6dc1f8d04c69b998f32d1',
        '0017_add_ai_usage_scene_time_index.down.sql' => '3b1ba5a9ad2034df24d29c1eae313fd8221b8e31a67d2a2494700e5b144ee111',
        '0017_add_ai_usage_scene_time_index.sql' => '5d6a6668e0c318b787be5010722dd79640a660676ae0d07e5edfac134a70230e',
        '0018_create_ai_tool_audit.down.sql' => 'ed9e620eb1287b8f8dbf4e55565cb550714db5f41f71d50df7086675dfc7a6be',
        '0018_create_ai_tool_audit.sql' => '5e806cc0aba8b6aead4fe2490d6defa486dc18e2f1f77570e2cbf7a0f27f8bcf',
        '0019_add_ai_tool_audit_org_time_index.down.sql' => 'b36243ba47998bbd2b5fb028e077d0dcc5edd16c28915c5480bcccc62f5c1867',
        '0019_add_ai_tool_audit_org_time_index.sql' => '4ab156137bdf3db467dec698d5fc5ece30ae6d593bb8e4a5869be6730245b1b0',
        '0020_add_ai_tool_audit_actor_time_index.down.sql' => '7bf4c3ac9accdc32f0ce5ffab3ee396035a086472aa96e34d9ac1e59a99b7126',
        '0020_add_ai_tool_audit_actor_time_index.sql' => '2421c7473c42b123055a658ad2afaca8c4c6ad3f440cae8906492a6389de6d36',
        '0021_create_ai_confirmation.down.sql' => 'ef118b119c0df7a488acca07d6ab520fbcbc57ce1457c18f466834768a5b220a',
        '0021_create_ai_confirmation.sql' => 'cee4c2073d8a6268e88b30d754d71a7f129d3871bfa6f73a8edac75d5219be23',
        '0022_add_ai_confirmation_expire_time_index.down.sql' => '11d309669c9651a47a01ebba2dddc44c42817714b0e0a2f27a505f2f528fbab5',
        '0022_add_ai_confirmation_expire_time_index.sql' => '5c26a52126036900575e02302e5394aff732875244ff80a755c7896190d9d1a8',
        '0023_create_ai_org_config.down.sql' => '1625e8362a7a50e506ba4487f82280d4f1df3ee92db18872df0395621c2a844b',
        '0023_create_ai_org_config.sql' => '70c4b55103d0d379011a0c3469e3eea15ba3f67cea977230e0a7a691a622e347',
        '0024_create_ai_quota.down.sql' => 'dd694ebaa618305c5dc0f7c121939060ed7538db89d65dd5437f2aca97555b3a',
        '0024_create_ai_quota.sql' => '7dc43b3aeb2055f43c39b661dbbaf963c8e0218d10e7cac682ab76f7d3f87520',
        '0025_create_ai_quota_lease.down.sql' => '100ad4c1840fe27513836cf8670a6f417fdb5f564d91eba9fc219c4efd53bb4c',
        '0025_create_ai_quota_lease.sql' => 'c5679794d65081b225054ecb3fe8f8b2224f3a5456e710e0c091a61727e9a3e8',
        '0026_add_ai_quota_lease_org_period_index.down.sql' => '8863aa6e6fda817d4541262f8cb5ea951caf4e795439fc7c93e81cb17ce21fc8',
        '0026_add_ai_quota_lease_org_period_index.sql' => 'a04f857bf6ecee5c77405ed0a102ec2dba7757735d9ca906e6283befe914b6c5',
        '0027_add_ai_quota_lease_expire_time_index.down.sql' => 'a216b61c3807a3deddc1145a6c272915f01e33b47f71428a8b7dfd4db359615d',
        '0027_add_ai_quota_lease_expire_time_index.sql' => '73ee56e35437c29a068b1cb2803d0c8b94eaebf87712d655f0eb46a572a8f555',
        '0028_create_ai_provider.down.sql' => 'b9050f38810fd01accb43f86375423d483c039be4796ac213bb766f3a4908d98',
        '0028_create_ai_provider.sql' => 'c3bad69c6f93ed0093e08c912f1718961a89a33735d917d6c1f73c050ae97eff',
        '0029_add_ai_provider_org_status_index.down.sql' => 'b3fe2c14865c3cc2beadd79935d8a7faa10b1e08bbb07e66ddbdae40b85fe253',
        '0029_add_ai_provider_org_status_index.sql' => 'e4a4dfdbd1686d94cf2c218ed575160f972ce2f10e03322092129d15f503b61e',
        '0030_create_ai_conversation.down.sql' => 'd40c4b685684ecde8a848bfb36c37818d236646619fe0e7da137a2567c757979',
        '0030_create_ai_conversation.sql' => '5987ed5dc0ccf5cd06d28de367576ce53dc30dcd3cfd7a5d0028e1aeeca02db1',
        '0031_add_ai_conversation_actor_id_index.down.sql' => '14f13fd4a25b5c8499efdd3db84bbb019fbf7fa36d30b8c2ff9cbe3f5b5c1043',
        '0031_add_ai_conversation_actor_id_index.sql' => 'c4cf6ca91745d774cdf53ab24af58badc593c24ce500093a26e47ff3163c5f86',
        '0032_create_ai_message.down.sql' => '673385fa795db912a20c1167162538b332833f48e74e97e260094fb6ad3000c7',
        '0032_create_ai_message.sql' => '917dab9c2f38804a8cd66c085965a22917b4e6deaac229fa95e6b288f70f9ff9',
        '0033_add_ai_message_conversation_id_index.down.sql' => '08d9a94dbaf9d0b35c151917efdf44c14997624886d2d356197e7ad17bd490a4',
        '0033_add_ai_message_conversation_id_index.sql' => '4516faab65123f2c4c9919c0b2efedfcda9c3e0ae7d55e7b0794c09e490a34e5',
        '0034_add_ai_message_org_time_index.down.sql' => '00bd8811422ef0bf6b4d955a06e66a5074a34bc4c1a32056f81f7cca1f350449',
        '0034_add_ai_message_org_time_index.sql' => '0af4747a5afd2f86bcbaadaa487042c778c5952f311113138102a97eaf348308',
        '0035_create_ai_knowledge_collection.down.sql' => 'a23c81f762c88e5f3563b0814c4a8bcac4a9486e0cb1d61833357418d7ec3b54',
        '0035_create_ai_knowledge_collection.sql' => '81d24f78858cec270cb52981f4566ef59573d120fc22d62a0d1ba1c3d8bb09d2',
        '0036_add_ai_knowledge_collection_org_scope_index.down.sql' => 'ef445825ef724d98154c684bd65cd26f474196e0b7df1c18a70dde00d70a796b',
        '0036_add_ai_knowledge_collection_org_scope_index.sql' => 'd63e8e2cc29230ca7e91843e4c7632d73a6267bc636b7c36cef790041df3f78c',
        '0037_create_ai_knowledge_document.down.sql' => 'b55d6f896db0b0217a73c9dd7e5b369ef4e421306ce1753334f4d941edc35171',
        '0037_create_ai_knowledge_document.sql' => '3a2d117b864f6a1a6e2abd8447430f0b0f48b936ebc11923454d957de7af0c77',
        '0038_add_ai_knowledge_document_org_collection_index.down.sql' => '9516cce587f63be752c21e7ef52df2af97d50d14156a69fccf53fc79a8a8877c',
        '0038_add_ai_knowledge_document_org_collection_index.sql' => '99aec17c1d7bc01ac2fa258ec2acb0268ce27324af0856c6fac3e4b2e60694f9',
        '0039_create_ai_knowledge_chunk.down.sql' => '5d3a3f6907e7a0be88ff0929a177f10ba23a33f8ca59d4a595b892087402c569',
        '0039_create_ai_knowledge_chunk.sql' => '977fbd39a8d02c6cf437b36b1a9b6f0fdb78889c63cdc1b001b5584c2e6fab08',
        '0040_add_ai_knowledge_chunk_org_collection_index.down.sql' => '287ea8713eaf3f04a92b3d49c5e95b973578f7a51523f7f4722a37998bccf8ea',
        '0040_add_ai_knowledge_chunk_org_collection_index.sql' => '59dd54ed618cd1b1fb130b1533f348c7152280781a265ab0e92c4cef096de5d6',
    ],
    'mysql' => [
        '0015_create_ai_usage.down.sql' => 'd297b21c5fc5d17ab31f79b82b62f3f15d4cf679e12b800e770ee7892f407c81',
        '0015_create_ai_usage.sql' => '308eb9801bba3f19c63ef90c808a48bbd81ae6644be8160f1265795aab609b36',
        '0016_add_ai_usage_org_time_index.down.sql' => '21f7c9c511ecceb030d9f2132ac6f6625fd6c13122e41ff8d02bc9e6c914dfe8',
        '0016_add_ai_usage_org_time_index.sql' => '0b62ad74bcc28b2d239c1354bb926f7f3de1a6fa9030527ed8a31d76ddf7dde8',
        '0017_add_ai_usage_scene_time_index.down.sql' => '9404d032f56915539d5ad54c7ad901a0bcfa2f96e44bafbbf3e8e2b4b1d6d468',
        '0017_add_ai_usage_scene_time_index.sql' => 'bf97a1de102c2fd7011968a032ab6e1fc31433dafd7700ef885303514800d4d9',
        '0018_create_ai_tool_audit.down.sql' => '83ddbd7f7b2ef5d6b4ec21359b1e87590c4485514d8ee714ca625432c6086da2',
        '0018_create_ai_tool_audit.sql' => 'f47dbcb4c2c2f448b191ce0f758d0e694185f336d6915c537bfcada6cad9132d',
        '0019_add_ai_tool_audit_org_time_index.down.sql' => 'fb299fd565a7f58ac9063cbd6475dc7de8baff577120f907e66a21be89b898e1',
        '0019_add_ai_tool_audit_org_time_index.sql' => '5827cabfb4a8e4be9a1cdf96ead3010e9765492d36804bf0dde5f90420bb71fa',
        '0020_add_ai_tool_audit_actor_time_index.down.sql' => '31f1ecca68c1ce66015bf5e92027ac3dc7bfa4ac580416111b6405098f65ac05',
        '0020_add_ai_tool_audit_actor_time_index.sql' => '3eec01bab030424690a75da93e11c1cb9d6c2e8bc1f0bcbb27f664a0504db8eb',
        '0021_create_ai_confirmation.down.sql' => 'a9c9bfa109855eab2910be607dadccb635fbc1d1b1dea885c1996d81ae084942',
        '0021_create_ai_confirmation.sql' => '8506dffc81d2debb64d68bebffafd588fa7244dceb82a7c863ee7f804d7f5d91',
        '0022_add_ai_confirmation_expire_time_index.down.sql' => 'bb0c78c988be67890be9c2368ba93a8564c306cbe46937834867bdecb08c150e',
        '0022_add_ai_confirmation_expire_time_index.sql' => '771755eb57bc021af56097892834a883165eeb0ac6dd323f6023fbbaa93c5629',
        '0023_create_ai_org_config.down.sql' => '7ffac1f5bf3205db88bcd1f741adee8be6afc9c0b9c7449dbc26a91167b47aea',
        '0023_create_ai_org_config.sql' => 'd9f5fac780e16b3a4e4737e19b24cf1be5eaa16f2a0bca25eda0f0876fe71af4',
        '0024_create_ai_quota.down.sql' => 'b515102f2e4f335cacd56f85ea9f7d1dec96bc8909dfe6f8be868843c3e56133',
        '0024_create_ai_quota.sql' => 'a9951acf8045f0a068fde40dfd14af3bcc4840c9185c7b5e58ae3a44d841fd9f',
        '0025_create_ai_quota_lease.down.sql' => '900930a812656e9065bf6db8d539774d82f495b8a219536ad00a7d6a18dd8c76',
        '0025_create_ai_quota_lease.sql' => 'e1c1c9ee5b98c42766cae9fd43e3c5145dd856021f828c80f127d9c806d01a9d',
        '0026_add_ai_quota_lease_org_period_index.down.sql' => 'cb29cfe8e1dcbda0e1ed57c7fb3308fcf2b69b35583f30dbdb01a75db5e7be95',
        '0026_add_ai_quota_lease_org_period_index.sql' => 'd5a0cd580130ef68a62a91342060df1f6acbd164fda1f3214dbb5921986be84f',
        '0027_add_ai_quota_lease_expire_time_index.down.sql' => '3671766fbcf1842f8ab473aadb06441997201def319c957954b645e9c89fd355',
        '0027_add_ai_quota_lease_expire_time_index.sql' => 'a617f1529407798dc8dda77062cfb3a3bd172674d02206d39df9d5470af4a288',
        '0028_create_ai_provider.down.sql' => '9a6318e3538f4c896ba65a1edab60726f05361844adc1d591cb2bfeb26086b7b',
        '0028_create_ai_provider.sql' => 'ec61f910fd58213b4c082e0f291bd8b9e501c544752c67848cbe0be9b50ef896',
        '0029_add_ai_provider_org_status_index.down.sql' => '6fc731c0f44950f11115c5600f3f530331e18e14c52fe523fe444622828e7172',
        '0029_add_ai_provider_org_status_index.sql' => '6b052836803c0432719acaa2c4aa7dcd52b4ec38b5aaeaf40f16be146a678006',
        '0030_create_ai_conversation.down.sql' => '7ef950e4b2050f5a9fe02eee3922b96867162f92ba590ad1197e162462ca30e4',
        '0030_create_ai_conversation.sql' => '0ba869e80f1c450cfbe9ac48d19a9efe7246b7e64d4eb88e4c5f04c60ef7135d',
        '0031_add_ai_conversation_actor_id_index.down.sql' => '9903866f1fd1082f66c57f2f0a4915577b6c8967506958f85717c77bf46fe93b',
        '0031_add_ai_conversation_actor_id_index.sql' => '295009eb8e24ef4a03903bdd66202755770f368d70f2545a1f4a26aae0dbc94e',
        '0032_create_ai_message.down.sql' => '7764ed6a174a3586f9c9534313c6cc390821cfd7f4d4ef4199c686c020210567',
        '0032_create_ai_message.sql' => 'cd8d6779bb88fe5bb8e5708c44d25606320d7434512d56778dc3a94772eb808d',
        '0033_add_ai_message_conversation_id_index.down.sql' => 'f76827aa10b4b9f6d35cb52e46e4bc221612b3a98ebd22360e1a542ea4c200f3',
        '0033_add_ai_message_conversation_id_index.sql' => 'f93f81a133c9402a116dcd166dccba101803ed6f3620047463b93c6c6853e504',
        '0034_add_ai_message_org_time_index.down.sql' => '624af58f13f53ad7729136a7ca6bd4d18daeb39a9ab1e62ea098e65a9675761f',
        '0034_add_ai_message_org_time_index.sql' => '18d01c2218a9ddec63a6c34d5ac1ee6afffd45d692a0d719f93c62375f75c004',
        '0035_create_ai_knowledge_collection.down.sql' => '9834a46733be4ab5d216efade1732b00aef0c8d4f970a94181f223e84a9a2842',
        '0035_create_ai_knowledge_collection.sql' => '044aed8bde75b9f0bd73879a50df121983e7aa8135e21dfcef27184043c73d29',
        '0036_add_ai_knowledge_collection_org_scope_index.down.sql' => '7ebb6a53bfae7b0887ae79b1699e1abacaea907e4afe90274d99d96bcd363184',
        '0036_add_ai_knowledge_collection_org_scope_index.sql' => '53975438aee9f395d3f52c66a017953988058aebe93264856adcfae727c48c6c',
        '0037_create_ai_knowledge_document.down.sql' => '7ce6e729ec61a431c1de1e122ea53ea0a1891a819243a06922a2a1e34e774ef0',
        '0037_create_ai_knowledge_document.sql' => '3e87cc6ce7ff3008001bfa55872fdd76d7f99a9b094729e64ec37cc63d4a69f5',
        '0038_add_ai_knowledge_document_org_collection_index.down.sql' => '9f70f83596ca785fef942e29b7226070bdd5288e77f903c3b76a72b5cb093996',
        '0038_add_ai_knowledge_document_org_collection_index.sql' => 'd5240d7ac4cf2e74bce368d048e6c6b9fb83443828cbc4635fd8aa03e1024d58',
        '0039_create_ai_knowledge_chunk.down.sql' => 'cf1fb4fb920eeab9db9e7a0102870cfefa520c84d72dcd56b09cebc7dcd43f38',
        '0039_create_ai_knowledge_chunk.sql' => 'fc8d23172eef4d6e867245a83a38f3d5ec9c8635924b525081d493a0d7e8b834',
        '0040_add_ai_knowledge_chunk_org_collection_index.down.sql' => 'f5a9bf3bd1ce8c992c697bff99bb98214f14b1f511c08f09fdc45165d4a542cd',
        '0040_add_ai_knowledge_chunk_org_collection_index.sql' => 'dad7993d85fa9059ea5f645ce4b9447e01254a9ba27531973339c08ccaa9ca6a',
    ],
];

/** @param array<string,mixed> $parts */
function dbgateIssue(string $reason, array $parts = []): array
{
    return ['reason' => $reason] + $parts;
}

/** @param list<array<string,mixed>> $issues */
function dbgateAdd(array &$issues, string $reason, array $parts = []): void
{
    $issues[] = dbgateIssue($reason, $parts);
}

function dbgateStripSql(string $sql): string
{
    $out = '';
    $state = 'normal';
    $len = strlen($sql);
    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        $next = $i + 1 < $len ? $sql[$i + 1] : '';
        if ($state === 'line') {
            if ($ch === "\n") { $state = 'normal'; $out .= "\n"; } else { $out .= ' '; }
            continue;
        }
        if ($state === 'block') {
            if ($ch === '*' && $next === '/') { $state = 'normal'; $out .= '  '; $i++; } else { $out .= $ch === "\n" ? "\n" : ' '; }
            continue;
        }
        if ($state === 'single') {
            $out .= $ch;
            if ($ch === "'" && $next === "'") { $out .= $next; $i++; } elseif ($ch === "'") { $state = 'normal'; }
            continue;
        }
        if ($state === 'double' || $state === 'backtick') {
            $out .= $ch;
            $end = $state === 'double' ? '"' : '`';
            if ($ch === $end) { $state = 'normal'; }
            continue;
        }
        if ($ch === '-' && $next === '-') { $state = 'line'; $out .= '  '; $i++; continue; }
        if ($ch === '/' && $next === '*') { $state = 'block'; $out .= '  '; $i++; continue; }
        if ($ch === "'") { $state = 'single'; }
        elseif ($ch === '"') { $state = 'double'; }
        elseif ($ch === '`') { $state = 'backtick'; }
        $out .= $ch;
    }
    return $out;
}

/** @return list<array{sql:string,line:int}> */
function dbgateSplitStatements(string $sql): array
{
    $clean = dbgateStripSql($sql);
    $items = [];
    $buf = '';
    $line = 1;
    $start = 1;
    $state = 'normal';
    $len = strlen($clean);
    for ($i = 0; $i < $len; $i++) {
        $ch = $clean[$i];
        if ($state === 'single') {
            if ($ch === "'" && ($i + 1 < $len && $clean[$i + 1] === "'")) { $buf .= $ch . $clean[$i + 1]; $i++; continue; }
            if ($ch === "'") { $state = 'normal'; }
        } elseif ($state === 'double' || $state === 'backtick') {
            $end = $state === 'double' ? '"' : '`';
            if ($ch === $end) { $state = 'normal'; }
        } elseif ($ch === "'") { $state = 'single'; }
        elseif ($ch === '"') { $state = 'double'; }
        elseif ($ch === '`') { $state = 'backtick'; }
        elseif ($ch === ';') {
            $text = trim($buf);
            if ($text !== '') { $items[] = ['sql' => $text, 'line' => $start]; }
            $buf = '';
            $start = $line + substr_count($ch, "\n") + 1;
            continue;
        }
        $buf .= $ch;
        if ($ch === "\n") { $line++; if (trim($buf) === '') { $start = $line; } }
    }
    $text = trim($buf);
    if ($text !== '') { $items[] = ['sql' => $text, 'line' => $start]; }
    return $items;
}

/** @return list<string> */
function dbgateSplitTopLevel(string $text): array
{
    $parts = [];
    $buf = '';
    $depth = 0;
    $state = 'normal';
    $len = strlen($text);
    for ($i = 0; $i < $len; $i++) {
        $ch = $text[$i];
        if ($state === 'single') {
            if ($ch === "'" && ($i + 1 < $len && $text[$i + 1] === "'")) { $buf .= $ch . $text[$i + 1]; $i++; continue; }
            if ($ch === "'") { $state = 'normal'; }
        } elseif ($state === 'double' || $state === 'backtick') {
            $end = $state === 'double' ? '"' : '`';
            if ($ch === $end) { $state = 'normal'; }
        } elseif ($ch === "'") { $state = 'single'; }
        elseif ($ch === '"') { $state = 'double'; }
        elseif ($ch === '`') { $state = 'backtick'; }
        elseif ($ch === '(') { $depth++; }
        elseif ($ch === ')') { $depth--; }
        elseif ($ch === ',' && $depth === 0) { $parts[] = trim($buf); $buf = ''; continue; }
        $buf .= $ch;
    }
    if (trim($buf) !== '') { $parts[] = trim($buf); }
    return $parts;
}

function dbgateIdent(string $raw): string
{
    $ident = trim($raw);
    if (str_contains($ident, '.')) { $ident = substr($ident, (int) strrpos($ident, '.') + 1); }
    if ((str_starts_with($ident, '`') && str_ends_with($ident, '`')) || (str_starts_with($ident, '"') && str_ends_with($ident, '"'))) {
        $ident = substr($ident, 1, -1);
    }
    return strtolower($ident);
}

/** @return list<string> */
function dbgateNames(string $inside): array
{
    return array_values(array_map('dbgateIdent', dbgateSplitTopLevel($inside)));
}

/** @param array<string,mixed> $table @param list<string> $columns */
function dbgateAddUnique(array &$table, array $columns, string $name = ''): void
{
    if ($columns === []) { return; }
    $exists = false;
    foreach ($table['uniques'] as $unique) {
        if ($unique === $columns) { $exists = true; break; }
    }
    if (!$exists) { $table['uniques'][] = $columns; }
    if ($name !== '') { $table['unique_names'][dbgateIdent($name)] = $columns; }
}

/** @param array<string,mixed> $table */
function dbgateDropUnique(array &$table, string $name): bool
{
    $key = dbgateIdent($name);
    $columns = $table['unique_names'][$key] ?? null;
    if (!is_array($columns)) { return false; }
    unset($table['unique_names'][$key]);
    $table['uniques'] = array_values(array_filter(
        $table['uniques'],
        static fn(array $unique): bool => $unique !== $columns,
    ));
    foreach ($table['unique_names'] as $otherName => $otherColumns) {
        if ($otherColumns === $columns) { unset($table['unique_names'][$otherName]); }
    }
    return true;
}

/** 列消失后，含该列的主键/唯一键/外键都不能继续充当结构事实。 @param array<string,mixed> $table */
function dbgateDropColumnRefs(array &$table, string $column): void
{
    unset($table['columns'][$column]);
    $table['primary'] = array_values(array_filter(
        $table['primary'],
        static fn(string $item): bool => $item !== $column,
    ));
    $table['uniques'] = array_values(array_filter(
        $table['uniques'],
        static fn(array $unique): bool => !in_array($column, $unique, true),
    ));
    foreach ($table['unique_names'] as $name => $columns) {
        if (in_array($column, $columns, true)) { unset($table['unique_names'][$name]); }
    }
    foreach ($table['fks'] as $name => $fk) {
        if (in_array($column, $fk['columns'], true)) { unset($table['fks'][$name]); }
    }
}

function dbgateCollation(string $text): ?string
{
    if (preg_match('/\bCOLLATE\s*=?\s*(?:"([^"]+)"|`([^`]+)`|([a-zA-Z0-9_]+))/i', $text, $cm) !== 1) { return null; }
    return strtolower($cm[1] !== '' ? $cm[1] : ($cm[2] !== '' ? $cm[2] : $cm[3]));
}

function dbgateCharset(string $text): ?string
{
    if (preg_match('/(?:CHARACTER\s+SET|CHARSET)\s*=?\s*([a-zA-Z0-9_]+)/i', $text, $cm) !== 1) { return null; }
    return strtolower($cm[1]);
}

/** @return array{family:string,width:string,length:?int,precision:?int,scale:?int,unsigned:bool,canonical:string,logical:string} */
function dbgateType(string $typeRaw): array
{
    $typeText = strtolower(trim((string) preg_replace('/\s+/', ' ', $typeRaw)));
    $typeText = str_replace(['integer'], ['int'], $typeText);
    $unsigned = preg_match('/\bunsigned\b/', $typeText) === 1;
    $typeText = trim((string) preg_replace('/\bunsigned\b/', '', $typeText));
    $base = $typeText;
    $args = null;
    if (preg_match('/^([a-z ]+?)\s*\(([^)]*)\)\s*(.*)$/', $typeText, $typeParts) === 1) {
        $base = trim($typeParts[1]); $args = trim($typeParts[2]); $tail = trim($typeParts[3]);
        if ($tail !== '') { $base = trim($base . ' ' . $tail); }
    }
    $base = str_replace(['character varying'], ['varchar'], $base);
    $base = str_replace(['double precision'], ['double'], $base);
    $base = preg_replace('/\bwith time zone\b/', 'tz', $base) ?? $base;
    $base = preg_replace('/\s+/', ' ', $base) ?? $base;
    $width = 'other'; $family = 'other';
    if (in_array($base, ['bigint', 'int', 'smallint', 'tinyint', 'mediumint'], true)) { $family = 'integer'; $width = $base; }
    elseif (in_array($base, ['bool', 'boolean'], true)) { $family = 'boolean'; $width = 'boolean'; }
    elseif (str_starts_with($base, 'varchar') || str_starts_with($base, 'char')) { $family = 'string'; $width = explode(' ', $base)[0]; }
    elseif (in_array($base, ['text', 'mediumtext', 'longtext'], true)) { $family = 'string'; $width = $base; }
    elseif (in_array($base, ['date', 'time'], true)) { $family = $base; $width = $base; }
    elseif (str_starts_with($base, 'timestamp') || str_starts_with($base, 'timestamptz') || str_starts_with($base, 'datetime')) { $family = 'time'; $width = 'timestamp'; }
    elseif (in_array($base, ['json', 'jsonb'], true)) { $family = 'json'; $width = 'json'; }
    elseif (in_array($base, ['uuid', 'inet'], true)) { $family = $base; $width = $base; }
    elseif (in_array($base, ['bytea', 'blob', 'varbinary'], true)) { $family = 'binary'; $width = $base; }
    elseif (in_array($base, ['numeric', 'decimal'], true)) { $family = 'decimal'; $width = 'decimal'; }
    $length = null; $precision = null; $scale = null;
    if ($args !== null) {
        $nums = array_map('trim', explode(',', $args));
        if ($family === 'decimal') { $precision = ctype_digit($nums[0] ?? '') ? (int) $nums[0] : null; $scale = ctype_digit($nums[1] ?? '') ? (int) $nums[1] : null; }
        else { $length = ctype_digit($nums[0] ?? '') ? (int) $nums[0] : null; }
    }
    $canonical = $family . ':' . $width . ':' . ($length === null ? '' : (string) $length) . ':' . ($precision === null ? '' : (string) $precision) . ':' . ($scale === null ? '' : (string) $scale) . ':' . ($unsigned ? 'u' : 's');
    return ['family' => $family, 'width' => $width, 'length' => $length, 'precision' => $precision, 'scale' => $scale, 'unsigned' => $unsigned, 'canonical' => $canonical, 'logical' => $canonical];
}

/** 双库已证实的历史等价只限本枚举；其余跨库类型不同即失败。 */
function dbgateLogicalType(array $type, string $dialect, ?int $length = null): string
{
    $canonical = $type['canonical'];
    if ($type['family'] === 'boolean') { return 'boolean'; }
    if ($type['family'] === 'time') {
        $precision = $length ?? $type['length'] ?? 0;
        return 'time:timestamp:' . $precision;
    }
    if ($type['family'] === 'json') { return 'json'; }
    if ($type['family'] === 'decimal') { return 'decimal:' . ($type['precision'] ?? '') . ':' . ($type['scale'] ?? ''); }
    if ($type['family'] === 'uuid') { return 'uuid'; }
    if ($type['family'] === 'inet') { return 'inet'; }
    if ($dialect === 'mysql' && $type['family'] === 'integer' && $type['width'] === 'tinyint' && $type['length'] === 1) { return 'boolean'; }
    if ($type['family'] === 'string') {
        if ($dialect === 'mysql' && $type['width'] === 'char' && $type['length'] === 36) { return 'uuid'; }
        if ($dialect === 'mysql' && $type['width'] === 'varchar' && $type['length'] === 45) { return 'inet'; }
    }
    if ($type['family'] === 'binary') {
        return $type['width'] === 'varbinary' ? 'binary:' . ($type['length'] ?? '') : 'binary:unbounded';
    }
    return $canonical;
}

/** @return array{0:string,1:string}|null */
function dbgateColumnTypeSplit(string $definition): ?array
{
    if (preg_match('/^\s*(?:`[^`]+`|"[^"]+"|[a-zA-Z_][\w]*)\s+(.+)$/s', $definition, $columnMatch) !== 1) { return null; }
    $rest = trim($columnMatch[1]);
    $patterns = [
        'timestamptz(?:\s*\(\s*\d+\s*\))?', 'timestamp(?:\s*\(\s*\d+\s*\))?(?:\s+with\s+time\s+zone)?', 'datetime(?:\s*\(\s*\d+\s*\))?',
        'numeric\s*\(\s*\d+\s*,\s*\d+\s*\)', 'decimal\s*\(\s*\d+\s*,\s*\d+\s*\)',
        'character\s+varying\s*\(\s*\d+\s*\)', 'varchar\s*\(\s*\d+\s*\)', 'char\s*\(\s*\d+\s*\)', 'varbinary\s*\(\s*\d+\s*\)',
        'bigint|mediumint|smallint|tinyint|integer|int|boolean|bool|uuid|inet|jsonb|json|bytea|blob|binary\s*\(\s*\d+\s*\)|float|double|real|text|date|time(?:\s*\(\s*\d+\s*\))?',
    ];
    foreach ($patterns as $pattern) {
        if (preg_match('/^(' . $pattern . ')(\s+unsigned)?(?=\s|$)(.*)$/is', $rest, $typeMatch) === 1) {
            return [trim($typeMatch[1] . ($typeMatch[2] ?? '')), trim($typeMatch[3])];
        }
    }
    return null;
}

/** @param array<string,mixed> $table */
function dbgateParseColumn(string $item, array &$table, string $rawSql): void
{
    if (preg_match('/^\s*(`[^`]+`|"[^"]+"|[a-zA-Z_][\w]*)\s+/', $item, $columnMatch) !== 1) { return; }
    $name = dbgateIdent($columnMatch[1]);
    $split = dbgateColumnTypeSplit($item);
    if ($split === null) {
        $table['unparsed'][] = $item;
        return;
    }
    [$typeRaw, $tail] = $split;
    $type = dbgateType($typeRaw);
    $nullable = preg_match('/\bNOT\s+NULL\b/i', $tail) !== 1;
    $collation = dbgateCollation($tail);
    $table['columns'][$name] = [
        'name' => $name, 'type' => $type, 'nullable' => $nullable, 'raw' => trim($item),
        'charset' => dbgateCharset($tail), 'collation' => $collation,
        'logical' => dbgateLogicalType($type, $table['dialect']),
    ];
    if (preg_match('/\bPRIMARY\s+KEY\b/i', $tail) === 1) {
        $table['primary'] = [$name];
        $table['primary_name'] = 'pk_' . $table['name'];
    }
    if (preg_match('/\bUNIQUE\b/i', $tail) === 1 && preg_match('/\bPRIMARY\s+KEY\b/i', $tail) !== 1) {
        dbgateAddUnique($table, [$name], $table['name'] . '_' . $name . '_key');
    }
}

/** @return array<string,mixed>|null */
function dbgateParseFk(string $text, string $table, string $version = '', string $file = '', int $line = 0): ?array
{
    $fkText = trim((string) preg_replace('/\s+/', ' ', $text));
    $name = '';
    if (preg_match('/^CONSTRAINT\s+(`[^`]+`|"[^"]+"|[a-zA-Z_][\w]*)\s+/i', $fkText, $nm) === 1) {
        $name = dbgateIdent($nm[1]);
        $fkText = trim(substr($fkText, strlen($nm[0])));
    }
    if (preg_match('/^FOREIGN\s+KEY\s*\(([^)]*)\)\s+REFERENCES\s+((?:`[^`]+`|"[^"]+"|[a-zA-Z_][\w]*)(?:\s*\.\s*(?:`[^`]+`|"[^"]+"|[a-zA-Z_][\w]*))?)\s*\(([^)]*)\)(.*)$/i', $fkText, $fkMatch) !== 1) {
        return null;
    }
    $tail = strtoupper($fkMatch[4]);
    $delete = 'NO ACTION'; $update = 'NO ACTION';
    if (preg_match('/ON\s+DELETE\s+(RESTRICT|CASCADE|SET\s+NULL|SET\s+DEFAULT|NO\s+ACTION)/i', $tail, $dm) === 1) { $delete = strtoupper($dm[1]); }
    if (preg_match('/ON\s+UPDATE\s+(RESTRICT|CASCADE|SET\s+NULL|SET\s+DEFAULT|NO\s+ACTION)/i', $tail, $um) === 1) { $update = strtoupper($um[1]); }
    return [
        'name' => $name !== '' ? $name : 'fk_' . $table . '_' . implode('_', dbgateNames($fkMatch[1])),
        'table' => $table, 'columns' => dbgateNames($fkMatch[1]), 'ref_table' => dbgateIdent($fkMatch[2]), 'ref_columns' => dbgateNames($fkMatch[3]),
        'on_delete' => $delete, 'on_update' => $update, 'raw' => trim($text),
        'version' => $version, 'file' => $file, 'line' => $line,
    ];
}

/** @param array<string,mixed> $table */
function dbgateParseTableConstraint(string $item, array &$table, string $version = '', string $file = '', int $line = 0): void
{
    $fk = dbgateParseFk($item, $table['name'], $version, $file, $line);
    if ($fk !== null) { $table['fks'][$fk['name']] = $fk; return; }
    $constraintText = trim((string) preg_replace('/\s+/', ' ', $item));
    if (preg_match('/(?:CONSTRAINT\s+(\S+)\s+)?PRIMARY\s+KEY\s*\(([^)]*)\)/i', $constraintText, $constraintMatch) === 1) {
        $table['primary'] = dbgateNames($constraintMatch[2]);
        $table['primary_name'] = isset($constraintMatch[1]) && $constraintMatch[1] !== '' ? dbgateIdent($constraintMatch[1]) : 'pk_' . $table['name'];
        return;
    }
    if (preg_match('/(?:CONSTRAINT\s+(\S+)\s+)?UNIQUE(?:\s+NULLS\s+NOT\s+DISTINCT)?\s*(?:(?:KEY|INDEX)\s+(\S+)\s*)?\(([^)]*)\)/i', $constraintText, $constraintMatch) === 1) {
        $columns = dbgateNames($constraintMatch[3]);
        $name = isset($constraintMatch[1]) && $constraintMatch[1] !== '' ? $constraintMatch[1] : ($constraintMatch[2] ?? '');
        dbgateAddUnique($table, $columns, is_string($name) ? $name : '');
    }
}

/** contract 阶段破坏性变更的机器可读证据头；五个字段缺一即按普通迁移拒绝。 */
function dbgateHasContractEvidence(string $sql): bool
{
    return preg_match('/迁移阶段（migration_phase）：\s*contract\b/', $sql) === 1
        && preg_match('/前置发布版本（prior_release）：\s*\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.\-]+)?/', $sql) === 1
        && preg_match('/旧写方排干证据（drain_evidence）：\s*\S+/', $sql) === 1
        && preg_match('/回填验证证据（backfill_validation）：\s*\S+/', $sql) === 1
        && preg_match('/恢复凭据（recovery_evidence）：\s*\S+/', $sql) === 1;
}

/**
 * @param array<string,mixed> $beforeType
 * @param array<string,mixed> $afterType
 */
function dbgateTypeChangeDestructive(array $beforeType, array $afterType): bool
{
    if ($beforeType['canonical'] === $afterType['canonical']) {
        return false;
    }
    if (($beforeType['unsigned'] ?? false) !== ($afterType['unsigned'] ?? false)) {
        return true;
    }
    if ($beforeType['family'] !== $afterType['family']) {
        return true;
    }
    if ($beforeType['family'] === 'integer') {
        $rank = ['tinyint' => 0, 'smallint' => 1, 'mediumint' => 2, 'int' => 3, 'bigint' => 4];
        return ($rank[$afterType['width']] ?? 0) < ($rank[$beforeType['width']] ?? 0);
    }
    if ($beforeType['family'] === 'string') {
        if ($beforeType['width'] !== $afterType['width']) {
            $expandPairs = ['char:varchar' => true, 'varchar:text' => true, 'text:mediumtext' => true, 'mediumtext:longtext' => true];
            if (!isset($expandPairs[$beforeType['width'] . ':' . $afterType['width']])) {
                return true;
            }
        }
        if ($beforeType['length'] !== null && $afterType['length'] !== null) {
            return $afterType['length'] < $beforeType['length'];
        }
        return false;
    }
    if ($beforeType['family'] === 'decimal') {
        return (int) ($afterType['precision'] ?? 0) < (int) ($beforeType['precision'] ?? 0)
            || (int) ($afterType['scale'] ?? 0) < (int) ($beforeType['scale'] ?? 0);
    }
    if ($beforeType['family'] === 'time') {
        return (int) ($afterType['length'] ?? 0) < (int) ($beforeType['length'] ?? 0);
    }

    return true;
}

/** @param array<string,mixed> $schema */
function dbgateCreateTable(array &$schema, string $statement, string $dialect, string $version, string $file, int $line = 0): void
{
    if (preg_match('/^CREATE\s+(?:UNLOGGED\s+)?TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?((?:`[^`]+`|"[^"]+"|[a-zA-Z_][\w]*)(?:\.(?:`[^`]+`|"[^"]+"|[a-zA-Z_][\w]*))?)\s*\(/is', $statement, $match, PREG_OFFSET_CAPTURE) !== 1) {
        throw new InvalidArgumentException('CREATE_TABLE_UNRECOGNIZED');
    }
    $table = dbgateIdent($match[1][0]);
    $open = strpos($statement, '(', (int) $match[0][1] + strlen($match[0][0]) - 1);
    if ($open === false) { throw new InvalidArgumentException('CREATE_TABLE_UNRECOGNIZED'); }
    $depth = 0; $end = null; $state = 'normal'; $len = strlen($statement);
    for ($i = $open; $i < $len; $i++) {
        $ch = $statement[$i];
        if ($state === 'single') { if ($ch === "'") { $state = 'normal'; } }
        elseif ($state === 'double' || $state === 'backtick') { if ($ch === ($state === 'double' ? '"' : '`')) { $state = 'normal'; } }
        elseif ($ch === "'") { $state = 'single'; }
        elseif ($ch === '"') { $state = 'double'; }
        elseif ($ch === '`') { $state = 'backtick'; }
        elseif ($ch === '(') { $depth++; }
        elseif ($ch === ')') { $depth--; if ($depth === 0) { $end = $i; break; } }
    }
    if ($end === null) { throw new InvalidArgumentException('CREATE_TABLE_UNRECOGNIZED'); }
    $body = substr($statement, $open + 1, $end - $open - 1);
    $tail = substr($statement, $end + 1);
    $charset = null; $collation = null;
    $charset = dbgateCharset($tail);
    if (preg_match('/\bCOLLATE\s*=?\s*([a-zA-Z0-9_]+)/i', $tail, $cm) === 1) { $collation = strtolower($cm[1]); }
    $record = ['name' => $table, 'dialect' => $dialect, 'columns' => [], 'primary' => [], 'primary_name' => '', 'uniques' => [], 'unique_names' => [], 'fks' => [], 'partitioned' => preg_match('/\bPARTITION\s+BY\b/i', $tail) === 1, 'created_version' => $version, 'created_file' => $file, 'charset' => $charset, 'collation' => $collation, 'unparsed' => []];
    foreach (dbgateSplitTopLevel($body) as $item) {
        if (preg_match('/^(CONSTRAINT|PRIMARY|UNIQUE|FOREIGN|CHECK)\b/i', $item) === 1) { dbgateParseTableConstraint($item, $record, $version, $file, $line); }
        elseif (preg_match('/^(?:KEY|INDEX)\b/i', $item) === 1) { continue; }
        elseif (preg_match('/^UNIQUE\s+(?:KEY|INDEX)\s+(\S+)\s*\(([^)]*)\)/i', $item, $um) === 1) { dbgateAddUnique($record, dbgateNames($um[2]), $um[1]); }
        else { dbgateParseColumn($item, $record, $statement); }
    }
    foreach ($record['columns'] as &$column) {
        if ($column['charset'] === null) { $column['charset'] = $charset; }
        if ($column['collation'] === null) { $column['collation'] = $collation; }
    }
    unset($column);
    $schema['tables'][$table] = $record;
}

/** @param array<string,mixed> $schema */
function dbgateApplyAlter(array &$schema, string $statement, string $dialect, bool $contractEvidence = false, bool $breakingDeclared = false, string $version = '', string $file = '', int $line = 0): void
{
    if (preg_match('/^ALTER\s+TABLE\s+((?:`[^`]+`|"[^"]+"|[a-zA-Z_][\w]*)(?:\.(?:`[^`]+`|"[^"]+"|[a-zA-Z_][\w]*))?)\s+(.*)$/is', $statement, $match) !== 1) {
        throw new InvalidArgumentException('ALTER_UNRECOGNIZED');
    }
    $tableName = dbgateIdent($match[1]);
    if (!isset($schema['tables'][$tableName])) { throw new InvalidArgumentException('ALTER_TABLE_MISSING:' . $tableName); }
    $table = &$schema['tables'][$tableName];
    foreach (dbgateSplitTopLevel($match[2]) as $action) {
        $action = trim($action);
        if ($action === '') { continue; }
        if (preg_match('/^ADD\s+COLUMN\s+(.+)$/is', $action, $am) === 1 || preg_match('/^ADD\s+(.+)$/is', $action, $am) === 1 && preg_match('/^\s*(?:CONSTRAINT|PRIMARY|UNIQUE|FOREIGN|CHECK)\b/i', $am[1]) !== 1) {
            dbgateParseColumn(preg_replace('/\s+AFTER\s+\S+\s*$/i', '', $am[1]) ?? $am[1], $table, $statement);
            continue;
        }
        if (preg_match('/^ADD\s+(.+)$/is', $action, $am) === 1) {
            $fk = dbgateParseFk($am[1], $tableName, $version, $file, $line);
            if ($fk !== null) { $table['fks'][$fk['name']] = $fk; continue; }
            if (preg_match('/(?:CONSTRAINT\s+(\S+)\s+)?PRIMARY\s+KEY\s*\(([^)]*)\)/i', $am[1], $pm) === 1) {
                $table['primary'] = dbgateNames($pm[2]);
                $table['primary_name'] = isset($pm[1]) && $pm[1] !== '' ? dbgateIdent($pm[1]) : 'pk_' . $tableName;
                continue;
            }
            if (preg_match('/(?:CONSTRAINT\s+(\S+)\s+)?UNIQUE(?:\s+NULLS\s+NOT\s+DISTINCT)?\s*(?:(?:KEY|INDEX)\s+(\S+)\s*)?\(([^)]*)\)/i', $am[1], $um) === 1) {
                $columns = dbgateNames($um[3]);
                $name = isset($um[1]) && $um[1] !== '' ? $um[1] : ($um[2] ?? '');
                dbgateAddUnique($table, $columns, is_string($name) ? $name : '');
                continue;
            }
            if (preg_match('/\bCHECK\b/i', $am[1]) === 1) { continue; }
        }
        if (preg_match('/^RENAME\s+INDEX\s+\S+\s+TO\s+\S+$/i', $action) === 1) {
            // InnoDB 外键自动支撑索引的定名不改动列、唯一性或表结构语义；N01 用它
            // 把自动索引固定为与 PostgreSQL 对等的显式名称。列/表改名仍按 DIRECT_RENAME 禁止。
            continue;
        }
        if (preg_match('/^DROP\s+COLUMN\s+(?:IF\s+EXISTS\s+)?(\S+)/i', $action, $dm) === 1) {
            dbgateDropColumnRefs($table, dbgateIdent($dm[1]));
            continue;
        }
        if (preg_match('/^RENAME\s+COLUMN\s+(\S+)\s+TO\s+(\S+)/i', $action, $rm) === 1) {
            $oldColumn = dbgateIdent($rm[1]); $renamedColumn = dbgateIdent($rm[2]);
            if (isset($table['columns'][$oldColumn])) { $table['columns'][$renamedColumn] = $table['columns'][$oldColumn]; $table['columns'][$renamedColumn]['name'] = $renamedColumn; unset($table['columns'][$oldColumn]); }
            foreach (['primary'] as $key) { $table[$key] = array_map(static fn($c) => $c === $oldColumn ? $renamedColumn : $c, $table[$key]); }
            foreach ($table['uniques'] as &$unique) { $unique = array_map(static fn($c) => $c === $oldColumn ? $renamedColumn : $c, $unique); }
            unset($unique);
            foreach ($table['unique_names'] as &$uniqueColumns) { $uniqueColumns = array_map(static fn($c) => $c === $oldColumn ? $renamedColumn : $c, $uniqueColumns); }
            unset($uniqueColumns);
            foreach ($table['fks'] as &$fk) { $fk['columns'] = array_map(static fn($c) => $c === $oldColumn ? $renamedColumn : $c, $fk['columns']); }
            unset($fk);
            continue;
        }
        if (preg_match('/^(?:ALTER\s+COLUMN\s+(\S+)\s+TYPE|MODIFY(?:\s+COLUMN)?\s+(\S+))\s+(.+)$/is', $action, $tm) === 1) {
            $col = dbgateIdent($tm[1] !== '' ? $tm[1] : $tm[2]);
            $definition = $col . ' ' . $tm[3];
            $split = dbgateColumnTypeSplit($definition);
            if ($split !== null && isset($table['columns'][$col])) {
                $type = dbgateType($split[0]);
                if (dbgateTypeChangeDestructive($table['columns'][$col]['type'], $type)) {
                    if (!$contractEvidence) {
                        throw new InvalidArgumentException('DESTRUCTIVE_TYPE_CHANGE:' . $action);
                    }
                    if (!$breakingDeclared) {
                        throw new InvalidArgumentException('COMPATIBILITY_CLASSIFICATION_MISMATCH:' . $action);
                    }
                }
                $table['columns'][$col]['type'] = $type;
                $table['columns'][$col]['logical'] = dbgateLogicalType($type, $dialect);
                $table['columns'][$col]['raw'] = trim($action);
                if ($dialect === 'mysql') {
                    $table['columns'][$col]['nullable'] = preg_match('/\bNOT\s+NULL\b/i', $split[1]) !== 1;
                }
                $table['columns'][$col]['charset'] = dbgateCharset($split[1]) ?? ($dialect === 'mysql' ? $table['charset'] : null);
                $table['columns'][$col]['collation'] = dbgateCollation($split[1]) ?? ($dialect === 'mysql' ? $table['collation'] : null);
            }
            continue;
        }
        if (preg_match('/^DROP\s+PRIMARY\s+KEY\b/i', $action) === 1) {
            $table['primary'] = [];
            $table['primary_name'] = '';
            continue;
        }
        if (preg_match('/^DROP\s+(?:INDEX|KEY)\s+(\S+)/i', $action, $dm) === 1) {
            dbgateDropUnique($table, $dm[1]);
            continue;
        }
        if (preg_match('/^DROP\s+(?:CONSTRAINT|CHECK)\s+(\S+)/i', $action, $dm) === 1) {
            $name = dbgateIdent($dm[1]);
            if (isset($table['fks'][$name])) { unset($table['fks'][$name]); continue; }
            if (($table['primary_name'] ?? '') === $name) {
                $table['primary'] = [];
                $table['primary_name'] = '';
                continue;
            }
            dbgateDropUnique($table, $name);
            continue;
        }
        if (preg_match('/^ALTER\s+COLUMN\s+(\S+)\s+(SET|DROP)\s+NOT\s+NULL\b/i', $action, $nm) === 1) {
            $column = dbgateIdent($nm[1]);
            if (isset($table['columns'][$column])) { $table['columns'][$column]['nullable'] = strtoupper($nm[2]) === 'DROP'; }
            continue;
        }
        if (preg_match('/^CONVERT\s+TO\s+(?:CHARACTER\s+SET|CHARSET)\s+([a-zA-Z0-9_]+)(?:\s+COLLATE\s+([a-zA-Z0-9_]+))?/i', $action, $cm) === 1) {
            $table['charset'] = strtolower($cm[1]);
            $collation = isset($cm[2]) && $cm[2] !== '' ? strtolower($cm[2]) : null;
            if ($collation !== null) { $table['collation'] = $collation; }
            foreach ($table['columns'] as &$column) {
                if (($column['type']['family'] ?? '') !== 'string') { continue; }
                $column['charset'] = $table['charset'];
                if ($collation !== null) { $column['collation'] = $collation; }
            }
            unset($column);
            continue;
        }
        if (preg_match('/^(?:DEFAULT\s+)?(?:CHARACTER\s+SET|CHARSET)\s*=?\s*([a-zA-Z0-9_]+)$/i', $action, $cm) === 1) {
            $table['charset'] = strtolower($cm[1]);
            continue;
        }
        if (preg_match('/^COLLATE\s*=?\s*([a-zA-Z0-9_]+)$/i', $action, $cm) === 1) {
            $table['collation'] = strtolower($cm[1]);
            continue;
        }
        // 默认值和注释动作不影响 FK 对照，视为已识别。
        if (preg_match('/^(?:ALTER\s+COLUMN\s+\S+\s+(?:SET|DROP)\s+DEFAULT|DROP\s+DEFAULT)/i', $action) === 1) { continue; }
        throw new InvalidArgumentException('ALTER_ACTION_UNRECOGNIZED:' . $action);
    }
}

/** @param array<string,mixed> $schema */
function dbgateApplyIndex(array &$schema, string $statement): void
{
    if (preg_match('/^CREATE\s+(UNIQUE\s+)?INDEX\s+(?:CONCURRENTLY\s+)?(\S+)\s+ON\s+((?:`[^`]+`|"[^"]+"|[a-zA-Z_][\w]*)(?:\.(?:`[^`]+`|"[^"]+"|[a-zA-Z_][\w]*))?)\s*(?:USING\s+\w+\s*)?\((.*)/is', $statement, $match) !== 1) { return; }
    if (($match[1] ?? '') === '') { return; }
    $indexName = dbgateIdent($match[2]);
    $table = dbgateIdent($match[3]);
    if (!isset($schema['tables'][$table])) { return; }
    $open = strpos($statement, '(', (int) strpos($statement, $match[3]));
    if ($open === false) { return; }
    $depth = 0; $end = null;
    for ($i = $open, $len = strlen($statement); $i < $len; $i++) {
        if ($statement[$i] === '(') { $depth++; } elseif ($statement[$i] === ')') { $depth--; if ($depth === 0) { $end = $i; break; } }
    }
    if ($end === null) { return; }
    $inside = substr($statement, $open + 1, $end - $open - 1);
    $parts = dbgateSplitTopLevel($inside);
    $plain = [];
    foreach ($parts as $part) {
        $part = trim((string) preg_replace('/\s+(ASC|DESC)\b/i', '', trim($part)));
        if (preg_match('/^(?:`[^`]+`|"[^"]+"|[a-zA-Z_][\w]*)$/', $part) !== 1) { return; }
        $plain[] = dbgateIdent($part);
    }
    // 带 WHERE 的部分唯一索引不能保证全表唯一，不能作为外键目标证明。
    if ($plain !== [] && preg_match('/\bWHERE\b/i', substr($statement, $end + 1)) !== 1) { dbgateAddUnique($schema['tables'][$table], $plain, $indexName); }
}

/** @param array<string,mixed> $schema */
function dbgateApplyDropIndex(array &$schema, string $statement): void
{
    if (preg_match('/^DROP\s+INDEX\s+(?:CONCURRENTLY\s+)?(?:IF\s+EXISTS\s+)?(\S+?)(?:\s+ON\s+(\S+))?(?:\s+(?:CASCADE|RESTRICT))?$/is', $statement, $match) !== 1) { return; }
    $name = dbgateIdent($match[1]);
    $tableName = isset($match[2]) && $match[2] !== '' ? dbgateIdent($match[2]) : null;
    foreach ($schema['tables'] as $table => &$record) {
        if ($tableName !== null && $table !== $tableName) { continue; }
        dbgateDropUnique($record, $name);
    }
    unset($record);
}

/** @return array{tables:array<string,mixed>,issues:list<array<string,mixed>>} */
function dbgateLoadSchema(string $dir, string $dialect): array
{
    $schema = ['tables' => []];
    $issues = [];
    $files = array_values(array_filter(glob($dir . '/*.sql') ?: [], static fn($p) => !str_ends_with(basename($p), '.down.sql')));
    sort($files, SORT_STRING);
    foreach ($files as $path) {
        $sql = file_get_contents($path);
        if (!is_string($sql)) { dbgateAdd($issues, 'FILE_UNREADABLE', ['file' => $path]); continue; }
        $version = substr(basename($path), 0, 4);
        // 0001–0007 是冻结历史材料：只按摘要验收，其中 0007 的历史转换不外推为新规则。
        $contractEvidence = (int) $version <= 7 || dbgateHasContractEvidence($sql);
        $breakingDeclared = preg_match('/兼容标记：\s*breaking\b/', $sql) === 1;
        foreach (dbgateSplitStatements($sql) as $item) {
            $statement = trim($item['sql']);
            try {
                if (preg_match('/^CREATE\s+(?:UNLOGGED\s+)?TABLE\b/i', $statement) === 1) { dbgateCreateTable($schema, $statement, $dialect, $version, basename($path), $item['line']); }
                elseif (preg_match('/^ALTER\s+TABLE\b/i', $statement) === 1) { dbgateApplyAlter($schema, $statement, $dialect, $contractEvidence, $breakingDeclared, $version, basename($path), $item['line']); }
                elseif (preg_match('/^CREATE\s+(?:UNIQUE\s+)?INDEX\b/i', $statement) === 1) { dbgateApplyIndex($schema, $statement); }
                elseif (preg_match('/^DROP\s+INDEX\b/i', $statement) === 1) { dbgateApplyDropIndex($schema, $statement); }
                elseif (preg_match('/^COMMENT\s+ON/i', $statement) === 1) { }
                elseif (preg_match('/^DROP\s+TABLE\b/i', $statement) === 1) {
                    if (preg_match('/^DROP\s+TABLE\s+(?:IF\s+EXISTS\s+)?(\S+)/i', $statement, $dm) === 1) { unset($schema['tables'][dbgateIdent($dm[1])]); }
                }
                elseif (preg_match('/^(INSERT|UPDATE|DELETE)\b/i', $statement) === 1) {
                    if ($version !== '0007') { dbgateAdd($issues, 'UNEXPECTED_DML', ['dialect' => $dialect, 'version' => $version, 'file' => basename($path), 'line' => $item['line']]); }
                } else { dbgateAdd($issues, 'UNKNOWN_MANAGED_DDL', ['dialect' => $dialect, 'version' => $version, 'file' => basename($path), 'line' => $item['line'], 'raw' => substr($statement, 0, 180)]); }
            } catch (InvalidArgumentException $e) {
                $parts = explode(':', $e->getMessage(), 2);
                dbgateAdd($issues, $parts[0], ['dialect' => $dialect, 'version' => $version, 'file' => basename($path), 'line' => $item['line'], 'raw' => $parts[1] ?? substr($statement, 0, 180)]);
            }
        }
    }
    foreach ($schema['tables'] as $table => $record) {
        foreach ($record['unparsed'] as $raw) { dbgateAdd($issues, 'COLUMN_UNRECOGNIZED', ['dialect' => $dialect, 'table' => $table, 'raw' => $raw]); }
    }
    return ['tables' => $schema['tables'], 'issues' => $issues];
}

/** @param array<string,mixed> $fk @return array<string,mixed> */
function dbgateFkMeta(array $fk): array
{
    $meta = [];
    foreach (['version', 'file'] as $key) {
        if (isset($fk[$key]) && is_string($fk[$key]) && $fk[$key] !== '') { $meta[$key] = $fk[$key]; }
    }
    if (isset($fk['line']) && is_int($fk['line']) && $fk['line'] > 0) { $meta['line'] = $fk['line']; }
    return $meta;
}

/** @param array<string,mixed> $schema */
function dbgateValidateForeignKeys(array $schema, string $dialect): array
{
    $issues = [];
    foreach ($schema['tables'] as $tableName => $table) {
        foreach ($table['fks'] as $fkName => $fk) {
            $refName = $fk['ref_table'];
            $ref = $schema['tables'][$refName] ?? null;
            if ($ref === null) {
                dbgateAdd($issues, 'FK_TARGET_MISSING', compact('dialect', 'tableName', 'fkName') + ['table' => $tableName, 'fk' => $fkName, 'target' => $refName, 'raw' => $fk['raw']] + dbgateFkMeta($fk));
                continue;
            }
            if (($table['partitioned'] ?? false) || ($ref['partitioned'] ?? false)) {
                dbgateAdd($issues, 'PARTITIONED_FOREIGN_KEY', ['dialect' => $dialect, 'table' => $tableName, 'fk' => $fkName, 'raw' => $fk['raw']] + dbgateFkMeta($fk));
            }
            if (count($fk['columns']) !== count($fk['ref_columns'])) {
                dbgateAdd($issues, 'FK_COLUMN_COUNT_MISMATCH', ['dialect' => $dialect, 'table' => $tableName, 'fk' => $fkName, 'raw' => $fk['raw']] + dbgateFkMeta($fk));
                continue;
            }
            foreach ($fk['columns'] as $i => $col) {
                $refCol = $fk['ref_columns'][$i];
                $child = $table['columns'][$col] ?? null;
                $parent = $ref['columns'][$refCol] ?? null;
                if ($child === null || $parent === null) {
                    dbgateAdd($issues, 'FK_COLUMN_MISSING', ['dialect' => $dialect, 'table' => $tableName, 'fk' => $fkName, 'column' => $col, 'raw' => $fk['raw']] + dbgateFkMeta($fk));
                    continue;
                }
                if ($child['type']['canonical'] !== $parent['type']['canonical']) {
                    dbgateAdd($issues, 'FK_TYPE_MISMATCH', ['dialect' => $dialect, 'table' => $tableName, 'fk' => $fkName, 'column' => $col, 'child_raw' => $child['raw'], 'parent_raw' => $parent['raw'], 'raw' => $fk['raw']] + dbgateFkMeta($fk));
                }
                $childCharset = $child['charset'] ?? (is_string($child['collation']) && str_contains($child['collation'], '_') ? explode('_', $child['collation'], 2)[0] : null);
                $parentCharset = $parent['charset'] ?? (is_string($parent['collation']) && str_contains($parent['collation'], '_') ? explode('_', $parent['collation'], 2)[0] : null);
                if ($childCharset !== $parentCharset || $child['collation'] !== $parent['collation']) {
                    dbgateAdd($issues, 'FK_COLLATION_MISMATCH', ['dialect' => $dialect, 'table' => $tableName, 'fk' => $fkName, 'column' => $col, 'child_raw' => $child['raw'], 'parent_raw' => $parent['raw'], 'raw' => $fk['raw']] + dbgateFkMeta($fk));
                }
                if ($fk['on_delete'] === 'SET NULL' && !$child['nullable']) {
                    dbgateAdd($issues, 'FK_SET_NULL_NOT_NULL', ['dialect' => $dialect, 'table' => $tableName, 'fk' => $fkName, 'column' => $col, 'raw' => $fk['raw']] + dbgateFkMeta($fk));
                }
            }
            $targetOk = false;
            $wanted = $fk['ref_columns'];
            if (($ref['primary'] ?? []) === $wanted) { $targetOk = true; }
            foreach ($ref['uniques'] as $unique) { if ($unique === $wanted) { $targetOk = true; break; } }
            if (!$targetOk) {
                dbgateAdd($issues, 'FK_TARGET_NOT_UNIQUE', ['dialect' => $dialect, 'table' => $tableName, 'fk' => $fkName, 'target' => $refName, 'raw' => $fk['raw']] + dbgateFkMeta($fk));
            }
        }
    }
    return $issues;
}

/** @param array<string,mixed> $pg @param array<string,mixed> $mysql */
function dbgateCompareForeignKeys(array $pg, array $mysql): array
{
    $issues = [];
    foreach ($pg['tables'] as $table => $pgTable) {
        if (!isset($mysql['tables'][$table])) { dbgateAdd($issues, 'CROSS_TABLE_MISSING', ['table' => $table, 'dialect' => 'mysql']); continue; }
        $myTable = $mysql['tables'][$table];
        foreach ($pgTable['fks'] as $fkName => $pfk) {
            $mfk = $myTable['fks'][$fkName] ?? null;
            if ($mfk === null) { dbgateAdd($issues, 'CROSS_FK_MISSING', ['table' => $table, 'fk' => $fkName, 'dialect' => 'mysql', 'raw' => $pfk['raw']] + dbgateFkMeta($pfk)); continue; }
            foreach (['columns', 'ref_table', 'ref_columns', 'on_delete', 'on_update'] as $key) {
                if ($pfk[$key] !== $mfk[$key]) { dbgateAdd($issues, 'CROSS_FK_ACTION_MISMATCH', ['table' => $table, 'fk' => $fkName, 'field' => $key, 'pg' => json_encode($pfk[$key]), 'mysql' => json_encode($mfk[$key]), 'raw' => $pfk['raw']] + dbgateFkMeta($pfk)); }
            }
            foreach ($pfk['columns'] as $i => $col) {
                $pcol = $pgTable['columns'][$col] ?? null;
                $mcol = $myTable['columns'][$col] ?? null;
                if ($pcol !== null && $mcol !== null && $pcol['logical'] !== $mcol['logical']) {
                    dbgateAdd($issues, 'CROSS_FK_TYPE_MISMATCH', ['table' => $table, 'fk' => $fkName, 'column' => $col, 'pg_raw' => $pcol['raw'], 'mysql_raw' => $mcol['raw'], 'raw' => $pfk['raw']] + dbgateFkMeta($pfk));
                }
                $refCol = $pfk['ref_columns'][$i] ?? null;
                $pref = $refCol !== null && isset($pg['tables'][$pfk['ref_table']]) ? ($pg['tables'][$pfk['ref_table']]['columns'][$refCol] ?? null) : null;
                $mref = $refCol !== null && isset($mysql['tables'][$pfk['ref_table']]) ? ($mysql['tables'][$pfk['ref_table']]['columns'][$refCol] ?? null) : null;
                if ($pref !== null && $mref !== null && $pref['logical'] !== $mref['logical']) {
                    dbgateAdd($issues, 'CROSS_FK_TYPE_MISMATCH', ['table' => $pfk['ref_table'], 'fk' => $fkName, 'column' => $refCol, 'pg_raw' => $pref['raw'], 'mysql_raw' => $mref['raw'], 'raw' => $pfk['raw']] + dbgateFkMeta($pfk));
                }
            }
        }
        foreach ($myTable['fks'] as $fkName => $mfk) {
            if (!isset($pgTable['fks'][$fkName])) { dbgateAdd($issues, 'CROSS_FK_MISSING', ['table' => $table, 'fk' => $fkName, 'dialect' => 'pgsql']); }
        }
    }
    foreach ($mysql['tables'] as $table => $_) {
        if (!isset($pg['tables'][$table])) { dbgateAdd($issues, 'CROSS_TABLE_MISSING', ['table' => $table, 'dialect' => 'pgsql']); }
    }
    return $issues;
}


function dbgateReleaseVersionValid(string $sql): bool
{
    return preg_match('/迁移版本（release_version）：\s*(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?(?=\s*[；;\n]|$)/', $sql) === 1;
}

/** @return list<string> */
function dbgateSqlNames(string $dir): array
{
    $names = array_map('basename', glob($dir . '/*.sql') ?: []);
    sort($names, SORT_STRING);
    return $names;
}

/**
 * 退役清单供其他工具读取，必须与 D01 锚点完全一致；缺失、损坏或缩减都 fail-closed。
 *
 * @param list<array<string,mixed>> $issues
 */
function dbgateValidateRetiredManifest(string $pgDir, array &$issues): void
{
    $file = 'retired-host-migrations.json';
    $path = $pgDir . '/' . $file;
    if (!is_file($path)) {
        dbgateAdd($issues, 'RETIRED_MANIFEST_MISSING', ['file' => $file]);
        return;
    }
    $raw = file_get_contents($path);
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($decoded)) {
        dbgateAdd($issues, 'RETIRED_MANIFEST_INVALID', ['file' => $file, 'detail' => '文件不可读、JSON 解析失败或顶层不是对象']);
        return;
    }
    if (($decoded['decision'] ?? null) !== 'D01' || ($decoded['namespace'] ?? null) !== 'host') {
        dbgateAdd($issues, 'RETIRED_MANIFEST_INVALID', ['file' => $file, 'detail' => 'decision/namespace 不是 D01/host']);
    }
    $ranges = $decoded['retired_ranges'] ?? null;
    $range = is_array($ranges) && count($ranges) === 1 ? ($ranges[0] ?? null) : null;
    if (!is_array($range)
        || ($range['from'] ?? null) !== DBGATE_RETIRED_FROM
        || ($range['to'] ?? null) !== DBGATE_RETIRED_TO
        || ($range['next_host_version'] ?? null) !== DBGATE_RETIRED_NEXT) {
        dbgateAdd($issues, 'RETIRED_RANGE_MISMATCH', ['file' => $file, 'expected' => DBGATE_RETIRED_FROM . '-' . DBGATE_RETIRED_TO . '/' . DBGATE_RETIRED_NEXT]);
    }
    $frozen = $decoded['frozen_files'] ?? null;
    foreach (DBGATE_RETIRED_HASHES as $dialect => $expected) {
        $entries = is_array($frozen) ? ($frozen[$dialect] ?? null) : null;
        if (is_array($entries)) { ksort($entries, SORT_STRING); }
        if ($entries !== $expected) {
            dbgateAdd($issues, 'RETIRED_FILES_MISMATCH', ['dialect' => $dialect, 'file' => $file, 'expected' => count($expected)]);
        }
    }
}

function dbgateInRetired(int $version): bool
{
    return $version >= (int) DBGATE_RETIRED_FROM && $version <= (int) DBGATE_RETIRED_TO;
}

function dbgateValidateMigrationFiles(string $pgDir, string $mysqlDir): array
{
    $issues = [];
    $pgNames = dbgateSqlNames($pgDir); $myNames = dbgateSqlNames($mysqlDir);
    if ($pgNames !== $myNames) { dbgateAdd($issues, 'DUAL_FILE_PAIR_MISMATCH', ['pgsql' => implode(',', $pgNames), 'mysql' => implode(',', $myNames)]); }
    dbgateValidateRetiredManifest($pgDir, $issues);
    $ups = [];
    foreach ($pgNames as $name) {
        if (str_ends_with($name, '.down.sql')) { continue; }
        if (preg_match('/^(\d{4})_[a-z0-9_]+\.sql$/', $name, $match) !== 1) { dbgateAdd($issues, 'MIGRATION_NAME_INVALID', ['file' => $name]); continue; }
        if (isset($ups[$match[1]])) { dbgateAdd($issues, 'MIGRATION_VERSION_DUPLICATE', ['version' => $match[1], 'file' => $name]); }
        $ups[$match[1]] = $name;
    }
    ksort($ups, SORT_STRING);
    $expected = 1;
    foreach (array_keys($ups) as $version) {
        $num = (int) $version;
        while ($num > $expected && dbgateInRetired($expected)) {
            $expected++;
        }
        if ($num !== $expected) { dbgateAdd($issues, 'MIGRATION_SEQUENCE_GAP', ['expected' => sprintf('%04d', $expected), 'actual' => $version]); break; }
        $expected++;
    }
    foreach ($ups as $version => $name) {
        foreach (['pgsql' => $pgDir, 'mysql' => $mysqlDir] as $dialect => $dir) {
            $path = $dir . '/' . $name;
            $sql = is_file($path) ? file_get_contents($path) : false;
            if (!is_string($sql)) { dbgateAdd($issues, 'FILE_UNREADABLE', ['dialect' => $dialect, 'file' => $name]); continue; }
            if (!str_ends_with($name, '.down.sql')) {
                if (!dbgateReleaseVersionValid($sql)) {
                    dbgateAdd($issues, 'RELEASE_VERSION_HEADER_MISSING', ['dialect' => $dialect, 'version' => $version, 'file' => $name]);
                }
                if (preg_match('/兼容标记：\s*(compatible|breaking)\b/', $sql) !== 1) {
                    dbgateAdd($issues, 'COMPATIBILITY_HEADER_MISSING', ['dialect' => $dialect, 'version' => $version, 'file' => $name]);
                }
            }
            $down = substr($name, 0, -4) . '.down.sql';
            if ((int) $version >= 4 && !in_array($down, $pgNames, true)) { dbgateAdd($issues, 'DOWN_PAIR_MISSING', ['version' => $version, 'file' => $down]); }
            if ((int) $version >= 8) { dbgateValidateStructuralUnit($sql, $dialect, $version, $name, $issues); }
            if ((int) $version >= 8) {
                $downPath = $dir . '/' . $down;
                $downSql = is_file($downPath) ? file_get_contents($downPath) : false;
                if (!is_string($downSql)) {
                    dbgateAdd($issues, 'DOWN_PAIR_MISSING', ['dialect' => $dialect, 'version' => $version, 'file' => $down]);
                } else {
                    if (!dbgateReleaseVersionValid($downSql)) {
                        dbgateAdd($issues, 'RELEASE_VERSION_HEADER_MISSING', ['dialect' => $dialect, 'version' => $version, 'file' => $down]);
                    }
                    if (preg_match('/兼容标记：\s*(compatible|breaking)\b/', $downSql) !== 1) {
                        dbgateAdd($issues, 'COMPATIBILITY_HEADER_MISSING', ['dialect' => $dialect, 'version' => $version, 'file' => $down]);
                    }
                    dbgateValidateStructuralUnit($downSql, $dialect, $version, $down, $issues);
                }
            }
        }
    }
    foreach (['pgsql' => $pgDir, 'mysql' => $mysqlDir] as $dialect => $dir) {
        foreach (dbgateSqlNames($dir) as $name) {
            if (preg_match('/^(\d{4})_/', $name, $match) === 1 && dbgateInRetired((int) $match[1]) && !isset(DBGATE_RETIRED_HASHES[$dialect][$name])) {
                dbgateAdd($issues, 'RETIRED_VERSION_REUSED', ['dialect' => $dialect, 'version' => $match[1], 'file' => $name]);
            }
        }
        foreach (DBGATE_FROZEN_HASHES[$dialect] + DBGATE_RETIRED_HASHES[$dialect] as $name => $expectedHash) {
            $path = $dir . '/' . $name;
            if (!is_file($path)) { dbgateAdd($issues, 'FROZEN_FILE_MISSING', ['dialect' => $dialect, 'file' => $name]); continue; }
            $fileHash = hash_file('sha256', $path);
            if ($fileHash !== $expectedHash) { dbgateAdd($issues, 'FROZEN_BYTES_CHANGED', ['dialect' => $dialect, 'file' => $name, 'expected' => $expectedHash, 'actual' => $fileHash]); }
        }
    }
    return $issues;
}

/** @param list<array<string,mixed>> $issues */
function dbgateValidateStructuralUnit(string $sql, string $dialect, string $version, string $file, array &$issues): void
{
    $statements = dbgateSplitStatements($sql);
    $contractEvidence = dbgateHasContractEvidence($sql);
    $compatibility = preg_match('/兼容标记：\s*(compatible|breaking)\b/', $sql, $compatMatch) === 1 ? $compatMatch[1] : null;
    $tables = []; $kinds = []; $objects = []; $structuralCount = 0;
    foreach ($statements as $item) {
        $statementText = trim($item['sql']);
        if (preg_match('/\bIF\s+NOT\s+EXISTS\b/i', $statementText) === 1) { dbgateAdd($issues, 'IF_NOT_EXISTS_FORBIDDEN', ['dialect' => $dialect, 'version' => $version, 'file' => $file, 'line' => $item['line']]); }
        if (preg_match('/\bCREATE\s+(?:UNIQUE\s+)?INDEX\s+CONCURRENTLY\b/i', $statementText) === 1) { dbgateAdd($issues, 'CONCURRENT_INDEX_IN_MIGRATION', ['dialect' => $dialect, 'version' => $version, 'file' => $file, 'line' => $item['line']]); }
        if (preg_match('/\b(BEGIN|COMMIT|ROLLBACK|START\s+TRANSACTION|SET\s+SESSION)\b/i', $statementText) === 1) { dbgateAdd($issues, 'SESSION_OR_TRANSACTION_SQL', ['dialect' => $dialect, 'version' => $version, 'file' => $file, 'line' => $item['line']]); }
        if (preg_match('/^(INSERT|UPDATE|DELETE)\b/i', $statementText) === 1) { dbgateAdd($issues, 'BACKFILL_IN_MIGRATION', ['dialect' => $dialect, 'version' => $version, 'file' => $file, 'line' => $item['line']]); }
        if (preg_match('/^CREATE\s+(?:UNLOGGED\s+)?TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?(\S+)/i', $statementText, $match) === 1) { $kinds['create_table'] = true; $structuralCount++; $objects[] = dbgateIdent($match[1]); }
        elseif (preg_match('/^COMMENT\s+ON\s+(TABLE|COLUMN)\s+(\S+)/i', $statementText, $match) === 1) { $kinds['comment'] = true; $objectName = strtolower($match[1]) === 'column' && str_contains($match[2], '.') ? substr($match[2], 0, (int) strpos($match[2], '.')) : $match[2]; $objects[] = dbgateIdent($objectName); }
        elseif (preg_match('/^CREATE\s+(?:UNIQUE\s+)?INDEX\s+\S+\s+ON\s+(\S+)/i', $statementText, $match) === 1) { $kinds['create_index'] = true; $structuralCount++; $objects[] = dbgateIdent($match[1]); }
        elseif (preg_match('/^ALTER\s+TABLE\s+(\S+)\s+(.*)$/is', $statementText, $match) === 1) {
            $objects[] = dbgateIdent($match[1]);
            foreach (dbgateSplitTopLevel($match[2]) as $action) {
                if (preg_match('/\bRENAME\s+(?:COLUMN|TO)\b/i', $action) === 1) { dbgateAdd($issues, 'DIRECT_RENAME_FORBIDDEN', ['dialect' => $dialect, 'version' => $version, 'file' => $file, 'line' => $item['line'], 'raw' => $action]); }
                if (preg_match('/\b(?:ALTER\s+COLUMN\s+\S+\s+TYPE|MODIFY(?:\s+COLUMN)?)\b/i', $action) === 1) { $kinds['type_change'] = true; $structuralCount++; }
                elseif (preg_match('/\bDROP\s+COLUMN\b/i', $action) === 1) { $kinds['drop_column'] = true; $structuralCount++; }
                elseif (preg_match('/\bADD\s+COLUMN\b/i', $action) === 1) { $kinds['add_column'] = true; $structuralCount++; }
                elseif (preg_match('/\bADD\s+(?:CONSTRAINT|UNIQUE|INDEX|KEY)\b/i', $action) === 1) { $kinds['add_constraint'] = true; $structuralCount++; }
                elseif (preg_match('/\bDROP\s+(?:CONSTRAINT|CHECK|PRIMARY\s+KEY|INDEX|KEY)\b/i', $action) === 1) { $kinds['drop_constraint'] = true; $structuralCount++; }
                elseif (preg_match('/\bALTER\s+COLUMN\s+\S+\s+(?:SET|DROP)\s+(?:DEFAULT|NOT\s+NULL)\b/i', $action) === 1) { $kinds['column_default'] = true; $structuralCount++; }
                elseif (trim($action) !== '') { $kinds['alter_other'] = true; $structuralCount++; }
            }
        } elseif (preg_match('/^DROP\s+TABLE\s+(\S+)/i', $statementText, $match) === 1) { $kinds['drop_table'] = true; $structuralCount++; $objects[] = dbgateIdent($match[1]); }
        elseif (preg_match('/^DROP\s+INDEX\b/i', $statementText) === 1) { $kinds['drop_index'] = true; $structuralCount++; }
    }
    // down 是 up 的逆向验证文件；expand 建表的 down 必然 DROP 该新表，
    // 不把这种逆操作误判为独立 contract 破坏性发布。
    if (!$contractEvidence && !str_ends_with($file, '.down.sql')) {
        foreach (['drop_column', 'drop_table'] as $destructiveKind) {
            if (isset($kinds[$destructiveKind])) {
                dbgateAdd($issues, 'DESTRUCTIVE_CHANGE_REQUIRES_CONTRACT_EVIDENCE', ['dialect' => $dialect, 'version' => $version, 'file' => $file, 'unit' => $destructiveKind]);
            }
        }
    }
    $hasDestructiveUnit = isset($kinds['drop_column']) || isset($kinds['drop_table'])
        || (isset($kinds['type_change']) && $contractEvidence);
    if ($hasDestructiveUnit && !str_ends_with($file, '.down.sql')) {
        if ($compatibility !== 'breaking') {
            dbgateAdd($issues, 'COMPATIBILITY_CLASSIFICATION_MISMATCH', ['dialect' => $dialect, 'version' => $version, 'file' => $file, 'expected' => 'breaking', 'actual' => $compatibility]);
        }
        if (preg_match('/迁移版本（release_version）：\s*([0-9]+\.[0-9]+\.[0-9]+(?:[-+][0-9A-Za-z.\-]+)?)/', $sql, $releaseMatch) === 1
            && preg_match('/前置发布版本（prior_release）：\s*([0-9]+\.[0-9]+\.[0-9]+(?:[-+][0-9A-Za-z.\-]+)?)/', $sql, $priorMatch) === 1) {
            $releaseParts = array_map('intval', explode('.', preg_replace('/[-+].*$/', '', $releaseMatch[1]) ?? $releaseMatch[1]));
            $priorParts = array_map('intval', explode('.', preg_replace('/[-+].*$/', '', $priorMatch[1]) ?? $priorMatch[1]));
            if ($priorParts >= $releaseParts) {
                dbgateAdd($issues, 'CONTRACT_RELEASE_NOT_INDEPENDENT', ['dialect' => $dialect, 'version' => $version, 'file' => $file, 'release' => $releaseMatch[1], 'prior' => $priorMatch[1]]);
            }
        }
    }
    $objectNames = array_values(array_unique(array_filter($objects)));
    if (count($objectNames) > 1) { dbgateAdd($issues, 'MULTI_TABLE_DDL', ['dialect' => $dialect, 'version' => $version, 'file' => $file, 'tables' => implode(',', $objectNames)]); }
    if ($structuralCount > 1) {
        dbgateAdd($issues, 'MULTIPLE_STRUCTURAL_UNITS', ['dialect' => $dialect, 'version' => $version, 'file' => $file, 'count' => $structuralCount]);
    }
    $structural = array_filter(array_keys($kinds), static fn($k) => $k !== 'comment');
    if (count($structural) > 1 && !(isset($kinds['create_table']) && count($structural) === 1)) {
        dbgateAdd($issues, 'MIXED_STRUCTURAL_UNITS', ['dialect' => $dialect, 'version' => $version, 'file' => $file, 'units' => implode(',', $structural)]);
    }
    if (isset($kinds['create_table'], $kinds['create_index'])) { dbgateAdd($issues, 'INDEX_NOT_SEPARATE_MIGRATION', ['dialect' => $dialect, 'version' => $version, 'file' => $file]); }
    if (isset($kinds['drop_column'], $kinds['add_column'])) { dbgateAdd($issues, 'MIXED_STRUCTURAL_UNITS', ['dialect' => $dialect, 'version' => $version, 'file' => $file, 'units' => 'add_column,drop_column']); }
}

/** @return list<array<string,mixed>> */
function dbgateRun(string $pgDir, string $mysqlDir): array
{
    $issues = dbgateValidateMigrationFiles($pgDir, $mysqlDir);
    $pg = dbgateLoadSchema($pgDir, 'pgsql');
    $mysql = dbgateLoadSchema($mysqlDir, 'mysql');
    $issues = array_merge($issues, $pg['issues'], $mysql['issues']);
    $issues = array_merge($issues, dbgateValidateForeignKeys(['tables' => $pg['tables']], 'pgsql'));
    $issues = array_merge($issues, dbgateValidateForeignKeys(['tables' => $mysql['tables']], 'mysql'));
    $issues = array_merge($issues, dbgateCompareForeignKeys(['tables' => $pg['tables']], ['tables' => $mysql['tables']]));
    return $issues;
}

/** @param list<array<string,mixed>> $issues */
function dbgatePrint(array $issues, string $format): void
{
    if ($format === 'json') { echo json_encode(['ok' => $issues === [], 'issues' => $issues], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n"; return; }
    foreach ($issues as $issue) {
        $line = 'FAIL reason=' . $issue['reason'];
        foreach (['dialect', 'version', 'file', 'table', 'fk', 'column', 'line', 'raw', 'child_raw', 'parent_raw', 'pg_raw', 'mysql_raw'] as $key) {
            if (isset($issue[$key]) && is_scalar($issue[$key])) { $line .= ' ' . $key . '=' . str_replace(["\n", ' '], [' ', '_'], (string) $issue[$key]); }
        }
        echo $line, "\n";
    }
    echo 'check-db-schema: ', ($issues === [] ? 'PASS' : 'FAIL'), ' issues=', count($issues), "\n";
}

function dbgateMain(array $argv): int
{
    $root = dirname(__DIR__);
    $pgDir = $root . '/server/plugin/sandadmin/database/migrations';
    $mysqlDir = $root . '/server/plugin/sandadmin/database/migrations/mysql';
    $format = 'text';
    foreach ($argv as $arg) {
        if (str_starts_with($arg, '--pg-dir=')) { $pgDir = substr($arg, 9); }
        elseif (str_starts_with($arg, '--mysql-dir=')) { $mysqlDir = substr($arg, 12); }
        elseif (str_starts_with($arg, '--format=')) { $format = substr($arg, 9); }
        else { fwrite(STDERR, "未知参数：{$arg}\n"); return 2; }
    }
    if (!in_array($format, ['text', 'json'], true) || !is_dir($pgDir) || !is_dir($mysqlDir)) { fwrite(STDERR, "目录或格式非法\n"); return 2; }
    $issues = dbgateRun($pgDir, $mysqlDir);
    dbgatePrint($issues, $format);
    return $issues === [] ? 0 : 1;
}

if (realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    exit(dbgateMain(array_slice($_SERVER['argv'], 1)));
}
