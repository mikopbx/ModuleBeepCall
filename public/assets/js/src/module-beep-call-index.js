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

/* global globalRootUrl, globalTranslate, Form */
var idUrl = 'module-beep-call';
var idForm = 'module-beep-call-form';
var className = 'ModuleBeepCall';

var ModuleBeepCall = {
	$formObj: $('#' + idForm),

	/**
	 * Field validation rules
	 * https://semantic-ui.com/behaviors/form.html
	 */
	validateRules: {
		callerId: {
			identifier: 'callerId',
			rules: [
				{
					type: 'empty',
					prompt: globalTranslate.mod_BeepCall_ValidateCallerId
				},
				{
					type: 'regExp',
					value: /^[0-9a-zA-Zа-яА-ЯёЁ+_-]{1,32}$/,
					prompt: globalTranslate.mod_BeepCall_ValidateCallerId
				}
			]
		},
		ringTimeout: {
			identifier: 'ringTimeout',
			rules: [
				{
					type: 'integer[5..600]',
					prompt: globalTranslate.mod_BeepCall_ValidateNumeric
				}
			]
		},
		duplicateTimeout: {
			identifier: 'duplicateTimeout',
			rules: [
				{
					type: 'integer[0..86400]',
					prompt: globalTranslate.mod_BeepCall_ValidateNumeric
				}
			]
		},
		maxConcurrent: {
			identifier: 'maxConcurrent',
			rules: [
				{
					type: 'integer[1..100]',
					prompt: globalTranslate.mod_BeepCall_ValidateNumeric
				}
			]
		}
	},

	/**
	 * On page load we init some Semantic UI library
	 */
	initialize: function () {
		$('.menu .item').tab();
		window[className].initializeForm();
	},

	/**
	 * We can modify some data before form send
	 * @param settings
	 * @returns {*}
	 */
	cbBeforeSendForm: function (settings) {
		var result = settings;
		result.data = window[className].$formObj.form('get values');
		return result;
	},

	/**
	 * Some actions after forms send
	 */
	cbAfterSendForm: function () {
	},

	/**
	 * Initialize form parameters
	 */
	initializeForm: function () {
		Form.$formObj = window[className].$formObj;
		Form.url = globalRootUrl + idUrl + '/save';
		Form.validateRules = window[className].validateRules;
		Form.cbBeforeSendForm = window[className].cbBeforeSendForm;
		Form.cbAfterSendForm = window[className].cbAfterSendForm;
		Form.initialize();
	}
};

$(document).ready(function () {
	ModuleBeepCall.initialize();
});