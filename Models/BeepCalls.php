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
 * Журнал запросов на beep-вызов.
 * Единственный писатель — WorkerBeepCall (root).
 * Результат вызова хранится в истории звонков АТС (CDR),
 * здесь фиксируется запрос и привязка к вызову (linkedId).
 *
 * @package Modules\ModuleBeepCall\Models
 * @Indexes(
 *     [name='phone', columns=['phone'], type=''],
 *     [name='dialNumber', columns=['dialNumber'], type=''],
 *     [name='createdAt', columns=['createdAt'], type=''],
 *     [name='idempotencyKey', columns=['idempotencyKey'], type='unique']
 * )
 */
class BeepCalls extends ModulesModelsBase
{
    public const STATE_PENDING = 'pending';
    public const STATE_FAILED  = 'failed';

    /**
     * @Primary
     * @Identity
     * @Column(type="integer", nullable=false)
     */
    public $id;

    /**
     * Номер телефона из API-запроса (нормализованный, без '+').
     * @Column(type="string", nullable=true)
     */
    public $phone;

    /**
     * Фактически набираемый номер (префикс + номер).
     * @Column(type="string", nullable=true)
     */
    public $dialNumber;

    /**
     * Идентификатор звонящего из настроек на момент запроса.
     * @Column(type="string", nullable=true)
     */
    public $callerId;

    /**
     * Время создания запроса (Y-m-d H:i:s).
     * @Column(type="string", nullable=true)
     */
    public $createdAt;

    /**
     * Имя call-файла Asterisk.
     * @Column(type="string", nullable=true)
     */
    public $callFile;

    /**
     * Состояние запроса: pending (создан) / failed (ошибка создания или зависший вызов).
     * @Column(type="string", nullable=true, default="pending")
     */
    public $state = self::STATE_PENDING;

    /**
     * Текст ошибки при state=failed.
     * @Column(type="string", nullable=true)
     */
    public $error;

    /**
     * Ключ идемпотентности от клиента (повтор возвращает существующую запись).
     * @Column(type="string", nullable=true)
     */
    public $idempotencyKey;

    /**
     * linkedid вызова Asterisk (заполняется AGI после ответа абонента).
     * @Column(type="string", nullable=true)
     */
    public $linkedId;

    /**
     * @param $calledModelObject
     * @return void
     */
    public static function getDynamicRelations(&$calledModelObject): void
    {
    }

    public function initialize(): void
    {
        $this->setSource('m_BeepCalls');
        parent::initialize();
    }
}