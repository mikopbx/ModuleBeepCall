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

use MikoPBX\Common\Models\PbxSettings;

/**
 * Совместимость Phalcon 4 / Phalcon 5 (по версии PBX).
 */
class MikoPBXVersion
{
    /**
     * Return true if current version of PBX based on Phalcon 5+
     * @return bool
     */
    public static function isPhalcon5Version(): bool
    {
        $pbxVersion = PbxSettings::getValueByKey('PBXVersion');
        return version_compare($pbxVersion, '2024.2.3', '>');
    }

    /**
     * Return Di interface for the current version of PBX
     * @return \Phalcon\Di\DiInterface|null
     */
    public static function getDefaultDi()
    {
        if (self::isPhalcon5Version()) {
            return \Phalcon\Di\Di::getDefault();
        }

        return \Phalcon\Di::getDefault();
    }

    /**
     * Return Logger class for the current version of PBX
     * @return class-string<\Phalcon\Logger\Logger>|class-string<\Phalcon\Logger>
     */
    public static function getLoggerClass(): string
    {
        if (self::isPhalcon5Version()) {
            return \Phalcon\Logger\Logger::class;
        }

        return \Phalcon\Logger::class;
    }
}