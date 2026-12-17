# sh-demo 2206 端口定位与替换结果

## 修改前非 vendor 命中
```
/Users/code/htdocs/shenghai/sh-demo/sandadmin/server/database/migrations/schema-contract.json:1831:                                "sha256": "013883e6a41726787bbb22069372226540c951c55e7a6e6eb44b35b9f58c0ffd"
/Users/code/htdocs/shenghai/sh-demo/sandadmin/server/config/plugin/webman/channel/process.php:21:        'listen'  => 'frame://127.0.0.1:' . env('SANDADMIN_CHANNEL_PORT', 2206),
/Users/code/htdocs/shenghai/sh-demo/sandadmin/server/plugin/sandadmin/tools/attach-existing.php:314:        . "SANDADMIN_SERVER_PORT = 8787\nSANDADMIN_CHANNEL_PORT = 2206\n";
/Users/code/htdocs/shenghai/sh-demo/sandadmin/server/plugin/sandadmin/app/logic/tool/CrontabLogic.php:165:        ChannelClient::connect('127.0.0.1', (int) env('SANDADMIN_CHANNEL_PORT', 2206));
/Users/code/htdocs/shenghai/sh-demo/sandadmin/server/plugin/sandadmin/service/DatabaseInstaller.php:271:        // 常改项，--force 重装也不能回写为默认 8787/2206；安装器不管理的键
/Users/code/htdocs/shenghai/sh-demo/sandadmin/server/plugin/sandadmin/service/DatabaseInstaller.php:302:            'SANDADMIN_CHANNEL_PORT' => $existingEnv['SANDADMIN_CHANNEL_PORT'] ?? '2206',
/Users/code/htdocs/shenghai/sh-demo/sandadmin/server/plugin/sandadmin/process/Task.php:41:        Client::connect('127.0.0.1', (int) env('SANDADMIN_CHANNEL_PORT', 2206));
/Users/code/htdocs/shenghai/sh-demo/sandadmin/server/.env:28:SANDADMIN_CHANNEL_PORT=2206
/Users/code/htdocs/shenghai/sh-demo/sandadmin/server/.env.example:107:SANDADMIN_CHANNEL_PORT = 2206
/Users/code/htdocs/shenghai/sh-demo/sandadmin/server/resource/security/weak-passwords.txt:2924:2206
```

## 已改为 2216 的文件
- /Users/code/htdocs/shenghai/sh-demo/sandadmin/server/.env
- /Users/code/htdocs/shenghai/sh-demo/sandadmin/server/.env.example
- /Users/code/htdocs/shenghai/sh-demo/sandadmin/server/config/plugin/webman/channel/process.php
- /Users/code/htdocs/shenghai/sh-demo/sandadmin/server/database/migrations/schema-contract.json
- /Users/code/htdocs/shenghai/sh-demo/sandadmin/server/plugin/sandadmin/app/logic/tool/CrontabLogic.php
- /Users/code/htdocs/shenghai/sh-demo/sandadmin/server/plugin/sandadmin/process/Task.php
- /Users/code/htdocs/shenghai/sh-demo/sandadmin/server/plugin/sandadmin/service/DatabaseInstaller.php
- /Users/code/htdocs/shenghai/sh-demo/sandadmin/server/plugin/sandadmin/tools/attach-existing.php
- /Users/code/htdocs/shenghai/sh-demo/sandadmin/server/resource/security/weak-passwords.txt

## 修改后非 vendor 残留 2206
```
无
```

## vendor 中 2206 参考（仅定位，未改）
```
Binary file /Users/code/htdocs/shenghai/sh-demo/sandadmin/server/vendor/phpstan/phpstan/phpstan.phar matches
/Users/code/htdocs/shenghai/sh-demo/sandadmin/server/vendor/supdger/sand-core/server/plugin/sandadmin/tools/attach-existing.php:314:        . "SANDADMIN_SERVER_PORT = 8787\nSANDADMIN_CHANNEL_PORT = 2206\n";
/Users/code/htdocs/shenghai/sh-demo/sandadmin/server/vendor/supdger/sand-core/server/plugin/sandadmin/app/logic/tool/CrontabLogic.php:165:        ChannelClient::connect('127.0.0.1', (int) env('SANDADMIN_CHANNEL_PORT', 2206));
/Users/code/htdocs/shenghai/sh-demo/sandadmin/server/vendor/supdger/sand-core/server/plugin/sandadmin/service/DatabaseInstaller.php:271:        // 常改项，--force 重装也不能回写为默认 8787/2206；安装器不管理的键
/Users/code/htdocs/shenghai/sh-demo/sandadmin/server/vendor/supdger/sand-core/server/plugin/sandadmin/service/DatabaseInstaller.php:302:            'SANDADMIN_CHANNEL_PORT' => $existingEnv['SANDADMIN_CHANNEL_PORT'] ?? '2206',
/Users/code/htdocs/shenghai/sh-demo/sandadmin/server/vendor/supdger/sand-core/server/plugin/sandadmin/process/Task.php:41:        Client::connect('127.0.0.1', (int) env('SANDADMIN_CHANNEL_PORT', 2206));
/Users/code/htdocs/shenghai/sh-demo/sandadmin/server/vendor/smalot/pdfparser/src/Smalot/PdfParser/Encoding/PostScriptGlyphs.php:409:            'Delta' => '0x2206',
/Users/code/htdocs/shenghai/sh-demo/sandadmin/server/vendor/workerman/channel/test/start_client.php:26:    Channel\Client::connect('127.0.0.1' , 2206);
/Users/code/htdocs/shenghai/sh-demo/sandadmin/server/vendor/workerman/channel/test/start_send.php:25:    Channel\Client::connect('127.0.0.1' , 2206);
/Users/code/htdocs/shenghai/sh-demo/sandadmin/server/vendor/workerman/channel/test/start_channel.php:18:$channel_server = new Channel\Server('0.0.0.0', 2206);
/Users/code/htdocs/shenghai/sh-demo/sandadmin/server/vendor/workerman/channel/README.md:19:$channel_server = new Channel\Server('0.0.0.0', 2206);
/Users/code/htdocs/shenghai/sh-demo/sandadmin/server/vendor/workerman/channel/README.md:38:    Channel\Client::connect('<Channel服务端ip>', 2206);
/Users/code/htdocs/shenghai/sh-demo/sandadmin/server/vendor/workerman/channel/src/Server.php:32:    public function __construct($ip = '0.0.0.0', $port = 2206)
/Users/code/htdocs/shenghai/sh-demo/sandadmin/server/vendor/workerman/channel/src/Client.php:91:    public static function connect($ip = '127.0.0.1', $port = 2206)
Binary file /Users/code/htdocs/shenghai/sh-demo/sandadmin/server/vendor/webman/captcha/src/Font/captcha4.ttf matches
/Users/code/htdocs/shenghai/sh-demo/sandadmin/server/vendor/webman/channel/src/config/plugin/webman/channel/process.php:21:        'listen'  => 'frame://0.0.0.0:2206',
/Users/code/htdocs/shenghai/sh-demo/sandadmin/server/vendor/jetbrains/phpstorm-stubs/pq/pq.php:2454:    public const REGTYPE = 2206;
/Users/code/htdocs/shenghai/sh-demo/sandadmin/server/vendor/jetbrains/phpstorm-stubs/tests/cache/StubsClasses.json:508496:                "value": 2206,
/Users/code/htdocs/shenghai/sh-demo/sandadmin/server/vendor/jetbrains/phpstorm-stubs/tests/cache/StubsConstants.json:41706:        "value": 2206,
/Users/code/htdocs/shenghai/sh-demo/sandadmin/server/vendor/jetbrains/phpstorm-stubs/mqseries/mqseries.php:325:define('MQSERIES_MQRC_MSG_ID_ERROR', 2206);
```

## PHP 语法校验
```
No syntax errors detected in /Users/code/htdocs/shenghai/sh-demo/sandadmin/server/config/plugin/webman/channel/process.php
No syntax errors detected in /Users/code/htdocs/shenghai/sh-demo/sandadmin/server/plugin/sandadmin/app/logic/tool/CrontabLogic.php
No syntax errors detected in /Users/code/htdocs/shenghai/sh-demo/sandadmin/server/plugin/sandadmin/process/Task.php
No syntax errors detected in /Users/code/htdocs/shenghai/sh-demo/sandadmin/server/plugin/sandadmin/service/DatabaseInstaller.php
No syntax errors detected in /Users/code/htdocs/shenghai/sh-demo/sandadmin/server/plugin/sandadmin/tools/attach-existing.php
```

=== RUN COMPLETE ===
