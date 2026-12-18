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
    'repModuleBeepCall'             => 'Beep call - %repesent%',
    'mo_ModuleModuleBeepCall'       => 'Beep call',
    'BreadcrumbModuleBeepCall'      => 'Module Beep call',
    'SubHeaderModuleBeepCall'       => 'Outgoing call via REST API: play a beep and hang up',

    'mod_BeepCall_TabSettings'      => 'Settings',
    'mod_BeepCall_TabJournal'       => 'Request journal',
    'mod_BeepCall_TabApi'           => 'REST API',

    'mod_BeepCall_callerId'         => 'Caller ID (number or word)',
    'mod_BeepCall_callerIdTooltip'  => 'Shown in the "From" field of the call history. A numeric number or a word (letters, digits, +_-). A non-numeric ID may be rejected by the provider.',
    'mod_BeepCall_dialPrefix'       => 'Dial prefix',
    'mod_BeepCall_dialPrefixTooltip'=> 'Digits only. Prepended to the number from the API request (e.g. an outside line prefix).',
    'mod_BeepCall_ringTimeout'      => 'Ring timeout, seconds (5-600)',
    'mod_BeepCall_duplicateTimeout' => 'Duplicate protection: interval between calls to the same number, seconds',
    'mod_BeepCall_duplicateTimeoutTooltip' => 'A repeated request to the same number within this interval is rejected. 0 — disable.',
    'mod_BeepCall_maxConcurrent'    => 'Maximum concurrent beep calls',

    'mod_BeepCall_journalId'        => 'ID',
    'mod_BeepCall_journalPhone'     => 'Requested number',
    'mod_BeepCall_journalDialNumber'=> 'Dialed number',
    'mod_BeepCall_journalCallerId'  => 'From',
    'mod_BeepCall_journalCreated'   => 'Request time',
    'mod_BeepCall_journalState'     => 'State',
    'mod_BeepCall_journalLinkedId'  => 'Call linkedid',
    'mod_BeepCall_journalHint'      => 'See the PBX call history for the call result (answer, duration, recording).',

    'mod_BeepCall_apiCreateHeader'  => 'Create a beep call',
    'mod_BeepCall_apiCreateHint'    => 'The system calls the number, plays a beep after answer and hangs up. In the call history "From" = the ID from settings, "To" = the dialed number. Response: {"result":true,"data":{"id":...}}. POST is recommended for integrations; GET is kept for simple clients.',
    'mod_BeepCall_apiStatusHeader'  => 'Request status',
    'mod_BeepCall_apiStatusHint'    => 'state: pending (queued), in-progress (call active), completed (finished, see disposition), unknown (CDR not ready yet), failed (creation error).',
    'mod_BeepCall_apiRejectHeader'  => 'Rejection reasons (data.reason)',
    'mod_BeepCall_apiRejectHint'    => 'On rejection result=false, HTTP 200. Protection against multiple call files:',
    'mod_BeepCall_reasonAlreadyQueued'   => 'a call to this number is still queued in Asterisk',
    'mod_BeepCall_reasonCooldown'        => 'repeated request to the same number within the protection interval',
    'mod_BeepCall_reasonInProgress'      => 'a call to this number is already in progress',
    'mod_BeepCall_reasonBusy'            => 'concurrent call limit exceeded or temporary lock',
    'mod_BeepCall_reasonInvalidNumber'   => 'invalid phone number',
    'mod_BeepCall_reasonInvalidSettings' => 'invalid module settings (callerId or prefix)',
    'mod_BeepCall_reasonInvalidKey'      => 'idempotency key is longer than 64 characters or contains control characters',

    'mod_BeepCall_ValidateCallerId' => 'Enter a number or a word: letters, digits, +_- (up to 32 characters)',
    'mod_BeepCall_ValidateNumeric'  => 'Enter an integer',
];