<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\FreeGiftImportAmasty\Test\Integration;

use Psr\Log\AbstractLogger;

/**
 * Keeps every line logged to it, with its level
 */
class RecordingLogger extends AbstractLogger
{
    /**
     * @var list<array{level: string, message: string}>
     */
    private array $lines = [];

    /**
     * @inheritDoc
     */
    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $this->lines[] = ['level' => is_scalar($level) ? (string)$level : '', 'message' => (string)$message];
    }

    /**
     * Get the messages logged at one level
     *
     * @param string $level Log level
     * @return list<string>
     */
    public function messagesAt(string $level): array
    {
        $messages = [];
        foreach ($this->lines as $line) {
            if ($line['level'] === $level) {
                $messages[] = $line['message'];
            }
        }

        return $messages;
    }
}
