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

use Modules\ModuleBeepCall\Models\ModuleBeepCall;

/**
 * Утилиты модуля: настройки АТС, валидация, нормализация номеров.
 */
class BeepCallMain
{
    /**
     * Получение настроек АТС.
     * @param $name
     * @return string
     */
    public static function getDiSetting($name): string
    {
        $di = MikoPBXVersion::getDefaultDi();
        if ($di === null) {
            return '';
        }
        return (string)$di->getShared('config')->path($name);
    }

    /**
     * Возвращает настройки модуля (создаёт запись с дефолтами при первом обращении).
     * @return ModuleBeepCall
     */
    public static function getSettings(): ModuleBeepCall
    {
        $settings = ModuleBeepCall::findFirst();
        if ($settings === null) {
            $settings = new ModuleBeepCall();
            $settings->save();
        }
        return $settings;
    }

    /**
     * Валидация номера телефона: опциональный '+' и 3-20 цифр.
     * @param string $number
     * @return bool
     */
    public static function isValidNumber(string $number): bool
    {
        return preg_match('/^\+?[0-9]{3,20}$/', $number) === 1;
    }

    /**
     * Нормализация номера: срезает ведущий '+' (контекст outgoing всё равно его срежет,
     * а журнал/дедупликация/CDR должны использовать одно и то же значение).
     * @param string $number
     * @return string
     */
    public static function normalizeNumber(string $number): string
    {
        return ltrim(trim($number), '+');
    }

    /**
     * Валидация идентификатора звонящего: цифровой номер или слово.
     * Whitelist без кавычек, пробелов и переносов — исключает инъекции в call-файл.
     * @param string $callerId
     * @return bool
     */
    public static function isValidCallerId(string $callerId): bool
    {
        return preg_match('/^[0-9a-zA-Zа-яА-ЯёЁ+_-]{1,32}$/u', $callerId) === 1;
    }

    /**
     * Валидация префикса набора: только цифры (метасимволы glob/диалплана запрещены).
     * @param string $dialPrefix
     * @return bool
     */
    public static function isValidDialPrefix(string $dialPrefix): bool
    {
        return $dialPrefix === '' || preg_match('/^[0-9]{1,10}$/', $dialPrefix) === 1;
    }

    /**
     * Каталог call-файлов Asterisk.
     * @return string
     */
    public static function getOutgoingDir(): string
    {
        return self::getDiSetting('asterisk.astspooldir') . '/outgoing';
    }

    /**
     * Каталог временных файлов модуля (lock-файлы).
     * @return string
     */
    public static function getModuleTempDir(): string
    {
        $tmpDir = self::getDiSetting('core.tempDir');
        if ($tmpDir === '') {
            $tmpDir = sys_get_temp_dir();
        }
        return $tmpDir . '/ModuleBeepCall';
    }
}