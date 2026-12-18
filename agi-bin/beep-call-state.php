#!/usr/bin/php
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

use MikoPBX\Core\Asterisk\AGI;
use Modules\ModuleBeepCall\bin\WorkerBeepCall;
use Modules\ModuleBeepCall\Lib\BeepCallMain;

require_once 'Globals.php';

$agi    = new AGI();
$callId = (int)$agi->get_variable('M_BEEP_CALL_ID', true);
if ($callId <= 0) {
    exit(0);
}

// Привязка linkedid вызова к записи журнала — точный status без эвристик.
$linkedId = (string)$agi->get_variable('CHANNEL(linkedid)', true);
if ($linkedId !== '') {
    WorkerBeepCall::invoke('linkCall', [$callId, $linkedId], false);
}

// Удаляем call-файл после ответа: pbx_spool не всегда удаляет его сам при
// Local-канале, а удерживаемый файл блокировал бы повторные вызовы (already_queued)
// и мешал корректному статусу. Вызов уже размещён — файл больше не нужен.
$callFile = (string)$agi->get_variable('M_BEEP_CALL_FILE', true);
if ($callFile !== '') {
    $path = BeepCallMain::getOutgoingDir() . '/' . basename($callFile);
    if (file_exists($path)) {
        unlink($path);
    }
}
exit(0);