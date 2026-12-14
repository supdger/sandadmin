<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Ai;

/** SSE 线路增量解析器；只吃字节流，事件以空行定界，data 多行按规范拼接。 */
final class AiSseParser
{
    private string $buffer = '';

    /** @return list<array{event:string,data:string}> */
    public function feed(string $bytes): array
    {
        $this->buffer .= str_replace("\r\n", "\n", $bytes);
        $events = [];
        while (($end = strpos($this->buffer, "\n\n")) !== false) {
            $block = substr($this->buffer, 0, $end);
            $this->buffer = substr($this->buffer, $end + 2);
            $event = 'message';
            $data = [];
            foreach (explode("\n", $block) as $line) {
                if ($line === '' || str_starts_with($line, ':')) {
                    continue;
                }
                $colon = strpos($line, ':');
                if ($colon === false) {
                    continue;
                }
                $name = substr($line, 0, $colon);
                $value = substr($line, $colon + 1);
                if (str_starts_with($value, ' ')) {
                    $value = substr($value, 1);
                }
                if ($name === 'event') {
                    $event = $value;
                } elseif ($name === 'data') {
                    $data[] = $value;
                }
            }
            if ($data !== []) {
                $events[] = ['event' => $event, 'data' => implode("\n", $data)];
            }
        }

        return $events;
    }
}
