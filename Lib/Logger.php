<?php
/*
 * MikoPBX - free phone system for small business
 * Copyright © 2017-2026 Alexey Portnov and Nikolay Beketov
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along with this program.
 * If not, see <https://www.gnu.org/licenses/>.
 */

namespace Modules\ModuleBeepCall\Lib;

use MikoPBX\Core\System\System;
use MikoPBX\Core\System\Util;
use Phalcon\Logger\Adapter\Stream;

/**
 * Логгер модуля с ротацией без внешних зависимостей:
 * при размере >10MB файл переименовывается в .1 ... .5.
 */
class Logger
{
    private const MAX_SIZE  = 10485760; // 10MB
    private const MAX_FILES = 5;

    public bool $debug = true;
    private $logger;
    private string $logFile;

    public function __construct(string $class, string $module_name)
    {
        $logPath = System::getLogDir() . '/' . $module_name . '/';
        if (!is_dir($logPath)) {
            Util::mwMkdir($logPath);
            Util::addRegularWWWRights($logPath);
        }
        $this->logFile = $logPath . $class . '.log';
        $adapter       = new Stream($this->logFile);

        $loggerClass  = MikoPBXVersion::getLoggerClass();
        $this->logger = new $loggerClass(
            'messages',
            [
                'main' => $adapter,
            ]
        );
    }

    /**
     * Ротация лога: .log -> .1 -> ... -> .5 (старые удаляются).
     * @return void
     */
    public function rotate(): void
    {
        if (!file_exists($this->logFile) || filesize($this->logFile) < self::MAX_SIZE) {
            return;
        }
        $oldest = $this->logFile . '.' . self::MAX_FILES;
        if (file_exists($oldest)) {
            unlink($oldest);
        }
        for ($i = self::MAX_FILES - 1; $i >= 1; $i--) {
            $from = $this->logFile . '.' . $i;
            if (file_exists($from)) {
                rename($from, $this->logFile . '.' . ($i + 1));
            }
        }
        rename($this->logFile, $this->logFile . '.1');
    }

    public function writeError($data): void
    {
        if ($this->debug) {
            $this->logger->error($this->getDecodedString($data));
        }
    }

    public function writeInfo($data): void
    {
        if ($this->debug) {
            $this->logger->info($this->getDecodedString($data));
        }
    }

    private function getDecodedString($data): string
    {
        $printedData = json_encode($data, JSON_THROW_ON_ERROR);
        if (is_bool($printedData)) {
            return '';
        }
        return urldecode($printedData);
    }
}