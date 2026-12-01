<x-app-layout>
  @php
    $columns = ['view' => 'View', 'create' => 'Create', 'edit' => 'Edit', 'show' => 'Show', 'delete' => 'Delete',
      'active' => 'Active', 'upload' => 'Upload', 'download' => 'Download', 'template' => 'Template'];
  @endphp

  <style>
    .rp * { letter-spacing: normal; }
    .rp-panel { border: 1px solid var(--fk-list-border); border-radius: 16px; background: var(--fk-list-panel); color: var(--fk-list-text); }
    .rp-head-actions { display: flex; gap: 10px; align-items: center; }
    .rp-btn { display: inline-flex; align-items: center; gap: 6px; height: 40px; padding: 0 16px; border: 1px solid var(--fk-list-border-strong); border-radius: 10px; background: var(--fk-list-control); color: var(--fk-list-text) !important; font-size: 13px; font-weight: 600; white-space: nowrap; cursor: pointer; }
    .rp-btn:hover:not(:disabled) { border-color: var(--fk-list-accent); }
    .rp-btn:disabled { opacity: .45; cursor: not-allowed; }
    .rp-btn .material-icons { font-size: 18px; }
    .rp-btn.is-primary { border: 0; background: linear-gradient(135deg, var(--fk-list-accent), var(--fk-list-accent-2)); color: var(--fk-list-primary-text) !important; }
    .rp-btn.is-danger { color: #f87171 !important; border-color: rgba(248, 113, 113, .45); background: rgba(239, 68, 68, .08); }
    .rp-btn.is-danger:hover:not(:disabled) { border-color: #f87171; }

    .rp-layout { display: grid; grid-template-columns: 300px minmax(0, 1fr); gap: 16px; align-items: start; }
    @media (max-width: 991px) { .rp-layout { grid-template-columns: 1fr; } }

    /* Roles list */
    .rp-roles { padding: 16px; position: sticky; top: 90px; }
    .rp-label { margin: 0 0 10px; font-size: 11px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: var(--fk-list-muted); }
    .rp-role-list { display: flex; flex-direction: column; gap: 6px; max-height: calc(100vh - 300px); overflow-y: auto; }
    .rp-role { display: block; width: 100%; padding: 12px 14px; border: 1px solid transparent; border-radius: 12px; background: transparent; color: var(--fk-list-text); text-align: left; cursor: pointer; transition: background .12s ease, border-color .12s ease; }
    .rp-role:hover { background: var(--fk-list-control); }
    .rp-role.is-active { background: linear-gradient(135deg, rgba(56, 189, 248, .18), rgba(144, 133, 233, .14)); border-color: var(--fk-list-accent); }
    .rp-role strong { display: flex; align-items: center; gap: 6px; font-size: 14px; font-weight: 700; color: var(--fk-list-heading); }
    .rp-role strong .material-icons { font-size: 15px; color: var(--fk-list-muted); }
    .rp-role span { display: block; margin-top: 3px; font-size: 12px; color: var(--fk-list-muted); }
    .rp-role .rp-dirty-dot { display: none; width: 7px; height: 7px; border-radius: 50%; background: #f59e0b; }
    .rp-role.is-dirty .rp-dirty-dot { display: inline-block; }
    .rp-add { margin-top: 12px; }
    .rp-add .rp-btn { width: 100%; justify-content: center; border-style: dashed; }
    .rp-add-form { display: none; gap: 6px; }
    .rp-add.is-open .rp-add-form { display: flex; }
    .rp-add.is-open > .rp-btn { display: none; }
    .rp-input { height: 40px; width: 100%; padding: 0 12px; border: 1px solid var(--fk-list-border-strong); border-radius: 10px; background: var(--fk-list-control); color: var(--fk-list-text); font-size: 13.5px; outline: none; }
    .rp-input:focus { border-color: var(--fk-list-accent); }

    /* Editor */
    .rp-editor { padding: 16px 18px; min-width: 0; }
    .rp-toolbar { display: flex; flex-wrap: wrap; gap: 10px; align-items: end; margin-bottom: 14px; }
    .rp-toolbar .rp-name { flex: 1 1 240px; }
    .rp-toolbar .rp-search { position: relative; flex: 1 1 220px; }
    .rp-search .material-icons { position: absolute; left: 10px; top: 50%; transform: translateY(-50%); font-size: 18px; color: var(--fk-list-muted); }
    .rp-search .rp-input { padding-left: 36px; }
    .rp-field-label { display: block; margin-bottom: 5px; font-size: 11px; font-weight: 600; letter-spacing: .05em; text-transform: uppercase; color: var(--fk-list-muted); }
    .rp-note { margin: 0 0 12px; padding: 9px 12px; border-radius: 10px; font-size: 12.5px; color: #fbbf24; background: rgba(245, 158, 11, .08); border: 1px solid rgba(245, 158, 11, .25); }

    .rp-grid-wrap { border: 1px solid var(--fk-list-border); border-radius: 12px; overflow: auto; max-height: calc(100vh - 330px); }
    .rp-grid { width: 100%; border-collapse: separate; border-spacing: 0; }
    .rp-grid th { position: sticky; top: 0; z-index: 2; padding: 11px 8px; background: var(--fk-list-panel); border-bottom: 1px solid var(--fk-list-border-strong); font-size: 11.5px; font-weight: 700; color: var(--fk-list-muted); text-align: center; white-space: nowrap; }
    .rp-grid th.is-module { text-align: left; padding-left: 16px; min-width: 200px; }
    .rp-grid th[data-col] { cursor: pointer; user-select: none; }
    .rp-grid th[data-col]:hover { color: var(--fk-list-accent); }
    .rp-grid td { padding: 9px 8px; border-bottom: 1px solid var(--fk-list-border); text-align: center; vertical-align: middle; }
    .rp-grid tr:last-child td { border-bottom: 0; }
    .rp-grid tbody tr:hover td { background: rgba(56, 189, 248, .04); }
    .rp-grid td.is-module { text-align: left; padding-left: 16px; font-size: 13.5px; font-weight: 600; color: var(--fk-list-heading); }
    .rp-grid td.is-module small { display: block; font-size: 11px; font-weight: 400; color: var(--fk-list-muted); }
    .rp-grid td.is-other { text-align: left; min-width: 200px; max-width: 420px; white-space: normal; }
    .rp-grid td.is-all { border-right: 1px solid var(--fk-list-border); }
    .rp-none { color: var(--fk-list-dim, #475569); }
    .rp-check { width: 18px; height: 18px; cursor: pointer; accent-color: var(--fk-list-accent); vertical-align: middle; }
    .rp-check:disabled { cursor: not-allowed; opacity: .5; }
    .rp-chip { display: inline-flex !important; align-items: center; gap: 5px; margin: 2px 6px 2px 0 !important; padding: 3px 10px 3px 6px !important; border: 1px solid var(--fk-list-border-strong); border-radius: 14px; font-size: 12px !important; font-weight: 500 !important; line-height: 1.4 !important; letter-spacing: normal !important; text-transform: none !important; color: var(--fk-list-text) !important; cursor: pointer; white-space: nowrap; }
    .rp-grid td.is-other { padding-right: 14px; }
    .rp-chip:has(input:checked) { border-color: var(--fk-list-accent); background: rgba(56, 189, 248, .1); color: var(--fk-list-heading); }
    .rp-chip .rp-check { width: 14px; height: 14px; }
    .rp-empty { padding: 30px; text-align: center; color: var(--fk-list-muted); }
    .rp-foot { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 8px; margin-top: 12px; font-size: 12.5px; color: var(--fk-list-muted); }
    .rp-foot b { color: var(--fk-list-heading); }

    .rp-toast { position: fixed; right: 24px; bottom: 24px; z-index: 3000; max-width: 380px; padding: 12px 16px; border-radius: 12px; font-size: 13px; font-weight: 600; color: #fff; background: #059669; box-shadow: 0 10px 30px rgba(0,0,0,.35); opacity: 0; transform: translateY(10px); transition: all .2s ease; pointer-events: none; }
    .rp-toast.is-error { background: #dc2626; }
    .rp-toast.is-visible { opacity: 1; transform: none; }
  </style>

  <section class="fk-manual-listing rp">
    <div class="fk-list-page-head">
      <div class="fk-list-heading-block">
        <div class="fk-list-breadcrumb">
          <span>Settings</span><span>&rsaquo;</span><span class="fk-current">Roles</span>
        </div>
        <div class="fk-list-title-row">
          <h1 class="fk-list-title">Roles &amp; Permissions</h1>
          <span class="fk-list-count is-visible">{{ count($roles) }} roles</span>
        </div>
        <p style="margin:6px 0 0;font-size:13px;color:var(--fk-list-muted)">Pick a role on the left, tick what it can do, then Save.</p>
      </div>
      @if($can['edit'])
      <div class="rp-head-actions">
        <button type="button" class="rp-btn" id="rpDiscard" disabled>Discard</button>
        <button type="button" class="rp-btn is-primary" id="rpSave" disabled><span class="material-icons">check</span>Save</button>
      </div>
      @endif
    </div>

    <div class="rp-layout">
      {{-- Roles --}}
      <aside class="rp-panel rp-roles">
        <p class="rp-label">Roles</p>
        <div class="rp-role-list" id="rpRoleList"></div>
        @if($can['create'])
        <div class="rp-add" id="rpAdd">
          <button type="button" class="rp-btn" id="rpAddOpen"><span class="material-icons">person_add</span>Add role</button>
          <form class="rp-add-form" id="rpAddForm">
            <input type="text" class="rp-input" id="rpAddName" placeholder="New role name" maxlength="100" autocomplete="off">
            <button type="submit" class="rp-btn is-primary" title="Create role"><span class="material-icons">check</span></button>
            <button type="button" class="rp-btn" id="rpAddCancel" title="Cancel"><span class="material-icons">close</span></button>
          </form>
        </div>
        @endif
      </aside>

      {{-- Editor --}}
      <div class="rp-panel rp-editor">
        <div class="rp-toolbar">
          <div class="rp-name">
            <label class="rp-field-label" for="rpName">Editing role</label>
            <input type="text" class="rp-input" id="rpName" maxlength="100" autocomplete="off">
          </div>
          <div class="rp-search">
            <label class="rp-field-label" for="rpSearch">Find</label>
            <span class="material-icons" style="top:auto;bottom:11px;transform:none">search</span>
            <input type="search" class="rp-input" id="rpSearch" placeholder="Search module or permission" autocomplete="off">
          </div>
          @if($can['edit'])
          <button type="button" class="rp-btn" id="rpSelectAll" title="Tick every permission in the rows shown">Select all</button>
          <button type="button" class="rp-btn" id="rpClearAll" title="Untick every permission in the rows shown">Clear all</button>
          @endif
          @if($can['delete'])
          <button type="button" class="rp-btn is-danger" id="rpRemove"><span class="material-icons">delete_outline</span>Remove role</button>
          @endif
        </div>
        <p class="rp-note" id="rpNote" hidden></p>

        <div class="rp-grid-wrap">
          <table class="rp-grid">
            <thead>
              <tr>
                <th class="is-module">Module</th>
                <th>All</th>
                @foreach($columns as $key => $label)
                <th data-col="{{ $key }}" title="Click to tick / untick {{ $label }} for every row shown">{{ $label }}</th>
                @endforeach
                <th style="text-align:left">Other</th>
              </tr>
            </thead>
            <tbody id="rpRows"></tbody>
          </table>
        </div>

        <div class="rp-foot">
          <span><b id="rpSelectedCount">0</b> of {{ $permissionCount }} permissions selected</span>
          <span id="rpDirtyText"></span>
        </div>
      </div>
    </div>
  </section>

  <div class="rp-toast" id="rpToast"></div>

  <script>
    (function () {
      var MODULES = @json($modules);
      var ROLES = @json($roles);
      var CAN = @json($can);
      var COLUMNS = @json(array_keys($columns));
      var BASE = @json(url('roles'));
      var csrf = document.querySelector('meta[name="csrf-token"]').getAttribute('content');

      var current = null;      // role being edited
      var working = new Set(); // its ticked permission ids
      var workingName = '';

      var $ = function (id) { return document.getElementById(id); };
      var esc = function (text) { return String(text == null ? '' : text).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
      var roleById = function (id) { return ROLES.find(function (r) { return r.id === id; }); };
      var editable = function () { return CAN.edit && current && (!current.protected || CAN.superadmin); };

      function toast(message, isError) {
        var el = $('rpToast');
        el.textContent = message;
        el.classList.toggle('is-error', !!isError);
        el.classList.add('is-visible');
        clearTimeout(toast.timer);
        toast.timer = setTimeout(function () { el.classList.remove('is-visible'); }, 3200);
      }

      function isDirty() {
        if (!current) return false;
        if (workingName.trim() !== current.name) return true;
        var saved = current.permissions;
        if (saved.length !== working.size) return true;
        return saved.some(function (id) { return !working.has(id); });
      }

      // ---- Left list -------------------------------------------------------
      function renderRoles() {
        $('rpRoleList').innerHTML = ROLES.map(function (role) {
          var count = current && role.id === current.id ? working.size : role.permissions.length;
          var active = current && role.id === current.id;
          return '<button type="button" class="rp-role' + (active ? ' is-active' : '') + (active && isDirty() ? ' is-dirty' : '') + '" data-role="' + role.id + '">' +
            '<strong>' + esc(active ? (workingName || role.name) : role.name) + (role.protected ? ' <span class="material-icons" title="Protected role">lock</span>' : '') + '<i class="rp-dirty-dot" title="Unsaved changes"></i></strong>' +
            '<span>' + count + ' permission' + (count === 1 ? '' : 's') + ' · ' + role.users + ' user' + (role.users === 1 ? '' : 's') + '</span></button>';
        }).join('') || '<div class="rp-empty">No roles yet.</div>';
      }

      // ---- Grid ------------------------------------------------------------
      function checkbox(id, extraClass) {
        return '<input type="checkbox" class="rp-check ' + (extraClass || '') + '" data-id="' + id + '"' + (working.has(id) ? ' checked' : '') + (editable() ? '' : ' disabled') + '>';
      }

      function rowIds(module) {
        var ids = [];
        COLUMNS.forEach(function (col) { if (module.actions[col]) ids.push(module.actions[col].id); });
        module.other.forEach(function (item) { ids.push(item.id); });
        return ids;
      }

      function renderGrid() {
        var query = $('rpSearch').value.trim().toLowerCase();
        var html = MODULES.map(function (module, index) {
          if (query) {
            var hay = (module.label + ' ' + module.key + ' ' + module.other.map(function (o) { return o.name; }).join(' ')).toLowerCase();
            if (hay.indexOf(query) === -1) return '';
          }
          var cells = COLUMNS.map(function (col) {
            var p = module.actions[col];
            return '<td>' + (p ? '<span title="' + esc(p.name) + '">' + checkbox(p.id) + '</span>' : '<span class="rp-none">–</span>') + '</td>';
          }).join('');
          var other = module.other.map(function (item) {
            return '<label class="rp-chip" title="' + esc(item.name) + '">' + checkbox(item.id) + esc(item.label) + '</label>';
          }).join('');
          return '<tr data-module="' + index + '">' +
            '<td class="is-module">' + esc(module.label) + '</td>' +
            '<td class="is-all"><input type="checkbox" class="rp-check rp-all" data-module="' + index + '"' + (editable() ? '' : ' disabled') + ' title="Tick / untick the whole row"></td>' +
            cells + '<td class="is-other">' + (other || '<span class="rp-none">–</span>') + '</td></tr>';
        }).join('');
        $('rpRows').innerHTML = html || '<tr><td colspan="12" class="rp-empty">No module matches “' + esc(query) + '”.</td></tr>';
        syncState();
      }

      // Row "All" boxes (checked / mixed), counts, buttons.
      function syncState() {
        document.querySelectorAll('.rp-all').forEach(function (box) {
          var ids = rowIds(MODULES[box.getAttribute('data-module')]);
          var on = ids.filter(function (id) { return working.has(id); }).length;
          box.checked = ids.length > 0 && on === ids.length;
          box.indeterminate = on > 0 && on < ids.length;
        });
        $('rpSelectedCount').textContent = working.size;
        var dirty = isDirty();
        if ($('rpSave')) { $('rpSave').disabled = !dirty; $('rpDiscard').disabled = !dirty; }
        $('rpDirtyText').textContent = dirty ? 'Unsaved changes' : '';
        $('rpDirtyText').style.color = dirty ? '#f59e0b' : '';
        renderRoles();
      }

      function visibleModules() {
        return Array.prototype.map.call(document.querySelectorAll('#rpRows tr[data-module]'), function (tr) { return MODULES[tr.getAttribute('data-module')]; });
      }

      // ---- Select a role -----------------------------------------------------
      function selectRole(id, force) {
        var role = roleById(id);
        if (!role) return;
        if (!force && isDirty() && !confirm('You have unsaved changes for "' + current.name + '". Discard them?')) return;
        current = role;
        working = new Set(role.permissions);
        workingName = role.name;
        $('rpName').value = role.name;
        $('rpName').disabled = !editable() || role.protected;
        var note = '';
        if (role.protected) note = CAN.superadmin ? 'Superadmin role: its name cannot change and it cannot be removed.' : 'Only a superadmin can change this role.';
        else if (!CAN.edit) note = 'You can view this role but not change it.';
        $('rpNote').hidden = !note;
        $('rpNote').textContent = note;
        if ($('rpRemove')) $('rpRemove').disabled = role.protected;
        try { history.replaceState(null, '', BASE + '?role=' + role.id); } catch (e) {}
        renderGrid();
      }

      // ---- Events ---------------------------------------------------------------
      $('rpRoleList').addEventListener('click', function (event) {
        var button = event.target.closest('[data-role]');
        if (button) selectRole(parseInt(button.getAttribute('data-role'), 10));
      });

      $('rpRows').addEventListener('change', function (event) {
        var box = event.target;
        if (box.classList.contains('rp-all')) {
          rowIds(MODULES[box.getAttribute('data-module')]).forEach(function (id) { box.checked ? working.add(id) : working.delete(id); });
          renderGrid();
          return;
        }
        var id = parseInt(box.getAttribute('data-id'), 10);
        if (!id) return;
        box.checked ? working.add(id) : working.delete(id);
        syncState();
      });

      document.querySelectorAll('.rp-grid th[data-col]').forEach(function (th) {
        th.addEventListener('click', function () {
          if (!editable()) return;
          var col = th.getAttribute('data-col');
          var ids = visibleModules().map(function (m) { return m.actions[col] && m.actions[col].id; }).filter(Boolean);
          var allOn = ids.length && ids.every(function (id) { return working.has(id); });
          ids.forEach(function (id) { allOn ? working.delete(id) : working.add(id); });
          renderGrid();
        });
      });

      $('rpSearch').addEventListener('input', renderGrid);
      $('rpName').addEventListener('input', function () { workingName = this.value; syncState(); });

      if ($('rpSelectAll')) {
        $('rpSelectAll').addEventListener('click', function () {
          if (!editable()) return;
          visibleModules().forEach(function (m) { rowIds(m).forEach(function (id) { working.add(id); }); });
          renderGrid();
        });
        $('rpClearAll').addEventListener('click', function () {
          if (!editable()) return;
          visibleModules().forEach(function (m) { rowIds(m).forEach(function (id) { working.delete(id); }); });
          renderGrid();
        });
      }

      function request(method, url, body) {
        return fetch(url, {
          method: method,
          headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
          body: body ? JSON.stringify(body) : undefined,
          credentials: 'same-origin'
        }).then(function (response) {
          return response.json().catch(function () { return {}; }).then(function (data) {
            if (!response.ok) {
              var message = data.message || 'Something went wrong.';
              if (data.errors) message = Object.values(data.errors)[0][0];
              throw new Error(message);
            }
            return data;
          });
        });
      }

      if ($('rpSave')) {
        $('rpSave').addEventListener('click', function () {
          if (!current || !isDirty()) return;
          var button = this;
          button.disabled = true;
          request('PUT', BASE + '/' + current.id + '/permissions', { name: workingName.trim(), permissions: Array.from(working) })
            .then(function (data) {
              current.name = data.role.name;
              current.permissions = data.role.permissions;
              working = new Set(current.permissions);
              workingName = current.name;
              $('rpName').value = current.name;
              syncState();
              toast(data.message || 'Saved.');
            })
            .catch(function (error) { button.disabled = false; toast(error.message, true); });
        });
        $('rpDiscard').addEventListener('click', function () { if (current) selectRole(current.id, true); });
      }

      if ($('rpRemove')) {
        $('rpRemove').addEventListener('click', function () {
          if (!current || current.protected) return;
          if (current.users > 0) { toast('This role is given to ' + current.users + ' user(s). Move them to another role first.', true); return; }
          if (!confirm('Remove the role "' + current.name + '"? This cannot be undone.')) return;
          request('DELETE', BASE + '/' + current.id)
            .then(function (data) {
              ROLES = ROLES.filter(function (r) { return r.id !== current.id; });
              current = null;
              toast(data.message || 'Role removed.');
              if (ROLES.length) selectRole(ROLES[0].id, true); else { renderRoles(); $('rpRows').innerHTML = ''; }
            })
            .catch(function (error) { toast(error.message, true); });
        });
      }

      if ($('rpAdd')) {
        $('rpAddOpen').addEventListener('click', function () { $('rpAdd').classList.add('is-open'); $('rpAddName').focus(); });
        $('rpAddCancel').addEventListener('click', function () { $('rpAdd').classList.remove('is-open'); $('rpAddName').value = ''; });
        $('rpAddForm').addEventListener('submit', function (event) {
          event.preventDefault();
          var name = $('rpAddName').value.trim();
          if (!name) return;
          if (isDirty() && !confirm('You have unsaved changes for "' + current.name + '". Discard them?')) return;
          request('POST', BASE, { name: name })
            .then(function (data) {
              ROLES.push(data.role);
              $('rpAdd').classList.remove('is-open');
              $('rpAddName').value = '';
              selectRole(data.role.id, true);
              toast('Role "' + data.role.name + '" created. Tick its permissions and Save.');
            })
            .catch(function (error) { toast(error.message, true); });
        });
      }

      window.addEventListener('beforeunload', function (event) {
        if (isDirty()) { event.preventDefault(); event.returnValue = ''; }
      });

      var start = @json($selectedRole);
      if (start && roleById(start)) selectRole(start, true);
      else if (ROLES.length) selectRole(ROLES[0].id, true);
      else renderRoles();
    })();
  </script>
</x-app-layout>
