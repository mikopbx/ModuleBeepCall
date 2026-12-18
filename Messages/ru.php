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

return [
    'repModuleBeepCall'             => 'Beep-вызов - %repesent%',
    'mo_ModuleModuleBeepCall'       => 'Beep-вызов',
    'BreadcrumbModuleBeepCall'      => 'Модуль Beep-вызов',
    'SubHeaderModuleBeepCall'       => 'Исходящий вызов по REST API: проиграть beep и завершить вызов',

    'mod_BeepCall_TabSettings'      => 'Настройки',
    'mod_BeepCall_TabJournal'       => 'Журнал запросов',
    'mod_BeepCall_TabApi'           => 'REST API',

    'mod_BeepCall_callerId'         => 'Кто звонит (номер или слово)',
    'mod_BeepCall_callerIdTooltip'  => 'Отображается в поле «Кто» истории звонков. Цифровой номер или слово (буквы, цифры, +_-). Нечисловой идентификатор может отклоняться провайдером.',
    'mod_BeepCall_dialPrefix'       => 'Префикс набора номера',
    'mod_BeepCall_dialPrefixTooltip'=> 'Только цифры. Добавляется перед номером из API-запроса (например, префикс выхода на внешнюю линию).',
    'mod_BeepCall_ringTimeout'      => 'Время ожидания ответа, секунд (5-600)',
    'mod_BeepCall_duplicateTimeout' => 'Защита от дублей: интервал между вызовами на один номер, секунд',
    'mod_BeepCall_duplicateTimeoutTooltip' => 'Повторный запрос на тот же номер раньше этого интервала отклоняется. 0 — отключить.',
    'mod_BeepCall_maxConcurrent'    => 'Максимум одновременных beep-вызовов',

    'mod_BeepCall_journalId'        => 'ID',
    'mod_BeepCall_journalPhone'     => 'Номер из запроса',
    'mod_BeepCall_journalDialNumber'=> 'Набранный номер',
    'mod_BeepCall_journalCallerId'  => 'Кто',
    'mod_BeepCall_journalCreated'   => 'Время запроса',
    'mod_BeepCall_journalState'     => 'Состояние',
    'mod_BeepCall_journalLinkedId'  => 'linkedid вызова',
    'mod_BeepCall_journalHint'      => 'Результат вызова (ответ, длительность, запись) смотрите в истории звонков АТС.',

    'mod_BeepCall_apiCreateHeader'  => 'Создать beep-вызов',
    'mod_BeepCall_apiCreateHint'    => 'Система позвонит на номер, после ответа проиграет beep и завершит вызов. В истории звонков «Кто» = идентификатор из настроек, «Кому» = набранный номер. Ответ: {"result":true,"data":{"id":...}}. Для интеграций рекомендуется POST; GET оставлен для простых клиентов.',
    'mod_BeepCall_apiStatusHeader'  => 'Статус запроса',
    'mod_BeepCall_apiStatusHint'    => 'state: pending (в очереди), in-progress (идёт вызов), completed (завершён, см. disposition), unknown (CDR ещё не сформирован), failed (ошибка создания).',
    'mod_BeepCall_apiRejectHeader'  => 'Причины отказа (data.reason)',
    'mod_BeepCall_apiRejectHint'    => 'При отказе result=false, HTTP 200. Защита от множественных call-файлов:',
    'mod_BeepCall_reasonAlreadyQueued'   => 'вызов на этот номер ещё в очереди Asterisk',
    'mod_BeepCall_reasonCooldown'        => 'повторный запрос на тот же номер раньше интервала защиты',
    'mod_BeepCall_reasonInProgress'      => 'на этот номер уже идёт вызов',
    'mod_BeepCall_reasonBusy'            => 'превышен лимит одновременных вызовов или временная блокировка',
    'mod_BeepCall_reasonInvalidNumber'   => 'некорректный номер телефона',
    'mod_BeepCall_reasonInvalidSettings' => 'некорректные настройки модуля (callerId или префикс)',
    'mod_BeepCall_reasonInvalidKey'      => 'ключ идемпотентности длиннее 64 символов или содержит управляющие символы',

    'mod_BeepCall_ValidateCallerId' => 'Укажите номер или слово: буквы, цифры, +_- (до 32 символов)',
    'mod_BeepCall_ValidateNumeric'  => 'Введите целое число',
];