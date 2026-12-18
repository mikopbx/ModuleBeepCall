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

namespace Modules\ModuleBeepCall\Models;

use MikoPBX\Modules\Models\ModulesModelsBase;

/**
 * Глобальные настройки модуля ModuleBeepCall.
 *
 * @package Modules\ModuleBeepCall\Models
 */
class ModuleBeepCall extends ModulesModelsBase
{
    /**
     * @Primary
     * @Identity
     * @Column(type="integer", nullable=false)
     */
    public $id;

    /**
     * Идентификатор звонящего ("Кто" в истории звонков).
     * Цифровой номер или слово, например: 74951234567, beep, ROBOT.
     * @Column(type="string", nullable=true, default="beep")
     */
    public $callerId = 'beep';

    /**
     * Префикс набора номера (только цифры, добавляется перед номером из API-запроса).
     * @Column(type="string", nullable=true, default="")
     */
    public $dialPrefix = '';

    /**
     * Время ожидания ответа абонента, секунд (WaitTime call-файла).
     * @Column(type="integer", nullable=true, default="60")
     */
    public $ringTimeout = 60;

    /**
     * Защита от дублей: минимальный интервал между вызовами на один номер, секунд.
     * @Column(type="integer", nullable=true, default="60")
     */
    public $duplicateTimeout = 60;

    /**
     * Максимум одновременно активных beep-вызовов модуля.
     * @Column(type="integer", nullable=true, default="5")
     */
    public $maxConcurrent = 5;

    /**
     * @param $calledModelObject
     * @return void
     */
    public static function getDynamicRelations(&$calledModelObject): void
    {
    }

    public function initialize(): void
    {
        $this->setSource('m_ModuleBeepCall');
        parent::initialize();
    }
}