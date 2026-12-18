<div class="ui top attached tabular menu">
  <a class="active item" data-tab="settings">{{ t._('mod_BeepCall_TabSettings') }}</a>
  <a class="item" data-tab="journal">{{ t._('mod_BeepCall_TabJournal') }}</a>
  <a class="item" data-tab="api">{{ t._('mod_BeepCall_TabApi') }}</a>
</div>

<div class="ui bottom attached active tab segment" data-tab="settings">
  <form class="ui large grey segment form" id="module-beep-call-form">
      <div class="eight wide field">
          <label>{{ t._('mod_BeepCall_callerId') }}</label>
          {{ form.render('callerId') }}
          <div class="ui pointing label">{{ t._('mod_BeepCall_callerIdTooltip') }}</div>
      </div>
      <div class="eight wide field">
          <label>{{ t._('mod_BeepCall_dialPrefix') }}</label>
          {{ form.render('dialPrefix') }}
          <div class="ui pointing label">{{ t._('mod_BeepCall_dialPrefixTooltip') }}</div>
      </div>
      <div class="eight wide field">
          <label>{{ t._('mod_BeepCall_ringTimeout') }}</label>
          {{ form.render('ringTimeout') }}
      </div>
      <div class="eight wide field">
          <label>{{ t._('mod_BeepCall_duplicateTimeout') }}</label>
          {{ form.render('duplicateTimeout') }}
          <div class="ui pointing label">{{ t._('mod_BeepCall_duplicateTimeoutTooltip') }}</div>
      </div>
      <div class="eight wide field">
          <label>{{ t._('mod_BeepCall_maxConcurrent') }}</label>
          {{ form.render('maxConcurrent') }}
      </div>
      {{ partial("partials/submitbutton",['indexurl':'pbx-extension-modules/index/']) }}
  </form>
</div>

<div class="ui bottom attached tab segment" data-tab="journal">
  <table class="ui small very compact single line unstackable celled striped table">
    <thead>
    <tr>
        <th>{{ t._('mod_BeepCall_journalId') }}</th>
        <th>{{ t._('mod_BeepCall_journalPhone') }}</th>
        <th>{{ t._('mod_BeepCall_journalDialNumber') }}</th>
        <th>{{ t._('mod_BeepCall_journalCallerId') }}</th>
        <th>{{ t._('mod_BeepCall_journalCreated') }}</th>
        <th>{{ t._('mod_BeepCall_journalState') }}</th>
        <th>{{ t._('mod_BeepCall_journalLinkedId') }}</th>
    </tr>
    </thead>
    <tbody>
    {% for row in journal %}
    <tr>
        <td>{{ row['id'] }}</td>
        <td>{{ row['phone'] }}</td>
        <td>{{ row['dialNumber'] }}</td>
        <td>{{ row['callerId'] }}</td>
        <td>{{ row['createdAt'] }}</td>
        <td>
            {% if row['state'] == 'failed' %}
                <span class="ui red text">{{ row['state'] }}</span>
                {% if row['error'] is not empty %}<small>({{ row['error'] }})</small>{% endif %}
            {% else %}
                {{ row['state'] }}
            {% endif %}
        </td>
        <td>{{ row['linkedId'] }}</td>
    </tr>
    {% else %}
    <tr>
        <td colspan="7" class="dataTables_empty">{{ t._('dt_TableIsEmpty') }}</td>
    </tr>
    {% endfor %}
    </tbody>
  </table>
  <p>{{ t._('mod_BeepCall_journalHint') }}</p>
</div>

<div class="ui bottom attached tab segment" data-tab="api">
  <h4 class="ui dividing header">{{ t._('mod_BeepCall_apiCreateHeader') }}</h4>
  <pre><code>curl 'http://PBX_ADDRESS/pbxcore/api/module-beep-call/v1/call/79990000228'
curl 'http://PBX_ADDRESS/pbxcore/api/module-beep-call/v1/call?number=79990000228'
curl -X POST -H 'Content-Type: application/json' \
     -d '{"number":"79990000228","idempotencyKey":"crm-42"}' \
     'http://PBX_ADDRESS/pbxcore/api/module-beep-call/v1/call'</code></pre>
  <p>{{ t._('mod_BeepCall_apiCreateHint') }}</p>
  <h4 class="ui dividing header">{{ t._('mod_BeepCall_apiStatusHeader') }}</h4>
  <pre><code>curl 'http://PBX_ADDRESS/pbxcore/api/module-beep-call/v1/status/1'</code></pre>
  <p>{{ t._('mod_BeepCall_apiStatusHint') }}</p>
  <h4 class="ui dividing header">{{ t._('mod_BeepCall_apiRejectHeader') }}</h4>
  <p>{{ t._('mod_BeepCall_apiRejectHint') }}</p>
  <ul>
    <li><code>already_queued</code> — {{ t._('mod_BeepCall_reasonAlreadyQueued') }}</li>
    <li><code>cooldown</code> — {{ t._('mod_BeepCall_reasonCooldown') }}</li>
    <li><code>in_progress</code> — {{ t._('mod_BeepCall_reasonInProgress') }}</li>
    <li><code>busy</code> — {{ t._('mod_BeepCall_reasonBusy') }}</li>
    <li><code>invalid_number</code> — {{ t._('mod_BeepCall_reasonInvalidNumber') }}</li>
    <li><code>invalid_settings</code> — {{ t._('mod_BeepCall_reasonInvalidSettings') }}</li>
    <li><code>invalid_idempotency_key</code> — {{ t._('mod_BeepCall_reasonInvalidKey') }}</li>
  </ul>
</div>