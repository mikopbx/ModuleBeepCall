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

namespace Modules\ModuleBeepCall\App\Controllers;

use MikoPBX\AdminCabinet\Controllers\BaseController;
use MikoPBX\Modules\PbxExtensionUtils;
use Modules\ModuleBeepCall\App\Forms\ModuleBeepCallForm;
use Modules\ModuleBeepCall\Models\BeepCalls;
use Modules\ModuleBeepCall\Models\ModuleBeepCall;

class ModuleBeepCallController extends BaseController
{
    private $moduleUniqueID = 'ModuleBeepCall';
    private $moduleDir;

    /**
     * Basic initial class
     */
    public function initialize(): void
    {
        $this->moduleDir = PbxExtensionUtils::getModuleDir($this->moduleUniqueID);
        $this->view->logoImagePath = "{$this->url->get()}assets/img/cache/{$this->moduleUniqueID}/logo.svg";
        $this->view->submitMode = null;
        parent::initialize();
    }

    /**
     * Renders the index page for the module: settings form + journal + API examples.
     *
     * @return void
     */
    public function indexAction(): void
    {
        $footerCollection = $this->assets->collection('footerJS');
        $footerCollection->addJs('js/pbx/main/form.js', true);
        $footerCollection->addJs("js/cache/{$this->moduleUniqueID}/module-beep-call-index.js", true);

        $settings = ModuleBeepCall::findFirst();
        if ($settings === null) {
            $settings = new ModuleBeepCall();
        }

        // Журнал: последние 30 запросов.
        $journal = BeepCalls::find([
            'order' => 'id DESC',
            'limit' => 30,
        ])->toArray();

        $this->view->journal = $journal;
        $this->view->form = new ModuleBeepCallForm($settings, []);
        $this->view->pick("{$this->moduleDir}/App/Views/index");
    }

    /**
     * Saves the settings form data to the database.
     *
     * @return void
     */
    public function saveAction(): void
    {
        $data   = $this->request->getPost();
        $record = ModuleBeepCall::findFirst();
        if ($record === null) {
            $record = new ModuleBeepCall();
        }
        $this->db->begin();

        foreach ($record as $key => $value) {
            if ($key === 'id') {
                continue;
            }
            $record->$key = array_key_exists($key, $data) ? $data[$key] : '';
        }

        if ($record->save() === false) {
            $errors = $record->getMessages();
            $this->flash->error(implode('<br>', $errors));
            $this->view->success = false;
            $this->db->rollback();
            return;
        }

        $this->flash->success($this->translation->_('ms_SuccessfulSaved'));
        $this->view->success = true;
        $this->db->commit();
    }
}