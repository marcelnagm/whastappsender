@extends('layouts.app-master')

@section('template_title', __('Chatbot flows'))

@section('content')
<div class="container py-4" style="max-width:980px" id="flowApp">
  <div class="d-flex justify-content-between align-items-center mb-2">
    <h4 class="mb-0"><a href="{{ route('flows.index') }}" class="text-decoration-none"><i class="bi bi-arrow-left"></i></a> {{ __('Chatbot flow') }}</h4>
    <div><span id="fMsg" class="small me-2"></span><button class="btn btn-primary btn-sm" id="fSave">{{ __('Save') }}</button></div>
  </div>
  <div class="card border-0 shadow-sm mb-3"><div class="card-body row g-2">
    <div class="col-md-5"><label class="form-label small">{{ __('Name') }}</label><input id="fName" class="form-control" maxlength="120" value="{{ $flow->name }}"></div>
    <div class="col-md-3"><label class="form-label small">{{ __('Starts') }}</label><select id="fTrigger" class="form-select"><option value="keyword">{{ __('By keyword') }}</option><option value="first">{{ __('On the first message') }}</option><option value="manual">{{ __('Only by hand or API') }}</option></select></div>
    <div class="col-md-4"><label class="form-label small">{{ __('Keywords (comma separated)') }}</label><input id="fKeys" class="form-control" maxlength="300" value="{{ $flow->keywords }}"></div>
    <div class="col-md-4"><label class="form-label small">{{ __('First block') }}</label><select id="fStart" class="form-select"></select></div>
    <div class="col-md-4 d-flex align-items-end"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="fActive" @checked($flow->active)><label class="form-check-label" for="fActive">{{ __('Flow is on') }}</label></div></div>
  </div></div>
  <div id="fBlocks"></div>
  <div class="mb-3">
    @foreach ($types as $t)<button type="button" class="btn btn-outline-secondary btn-sm me-1 mb-1" data-add="{{ $t }}">+ {{ __(ucfirst($t)) }}</button>@endforeach
  </div>
  <div class="small text-muted">{{ __('Drag a block by its handle to reorder. Put a variable name between double curly braces (for example name, or the variable of a question) inside texts to insert it. A question with options accepts the number or the text of the option.') }}</div>
  @if ($flow->id)<form method="POST" action="{{ route('flows.destroy', $flow->id) }}" class="mt-3" onsubmit="return confirm('{{ __('Delete this flow?') }}')">@csrf @method('DELETE')<button class="btn btn-outline-danger btn-sm">{{ __('Delete flow') }}</button></form>@endif
</div>
@php
$jsFlow = ['id' => $flow->id, 'trigger' => $flow->trigger ?: 'keyword', 'start' => $flow->start, 'nodes' => (object) ($flow->nodes ?? [])];
$jsL = ['message' => __('Message'), 'question' => __('Question'), 'condition' => __('Condition'), 'tag' => __('Tag'), 'deal' => __('Deal'), 'ai' => __('AI'), 'handoff' => __('Handoff'), 'end' => __('End'),
    'next' => __('Next block'), 'yes' => __('If yes'), 'no' => __('If no'), 'none' => __('(end)'), 'text' => __('Text'), 'var' => __('Variable'), 'options' => __('Options (one per line)'), 'op' => __('Test'), 'value' => __('Value'),
    'tagname' => __('Tag name'), 'title' => __('Deal title'), 'prompt' => __('What the AI should answer'), 'note' => __('Note for the person'), 'saved' => __('Saved.'), 'del' => __('Remove')];
@endphp
<script>
(function () {
  var flow = {!! json_encode($jsFlow) !!};
  var tags = {!! json_encode($tags) !!};
  var L = {!! json_encode($jsL) !!};
  var nodes = flow.nodes, order = Object.keys(nodes), $ = function (id) { return document.getElementById(id); };
  $('fTrigger').value = flow.trigger;
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]; }); }
  function sel(id, key, val, withNone) {
    var h = '<select class="form-select form-select-sm" data-k="' + key + '">' + (withNone ? '<option value="">' + L.none + '</option>' : '');
    order.forEach(function (o) { if (o !== id) h += '<option value="' + o + '"' + (o === val ? ' selected' : '') + '>' + o + ' · ' + L[nodes[o].type] + '</option>'; });
    return h + '</select>';
  }
  function field(label, html, w) { return '<div class="col-md-' + (w || 6) + '"><label class="form-label small mb-0">' + label + '</label>' + html + '</div>'; }
  function inp(k, v, ph) { return '<input class="form-control form-control-sm" data-k="' + k + '" value="' + esc(v) + '"' + (ph ? ' placeholder="' + esc(ph) + '"' : '') + '>'; }
  function render() {
    var box = $('fBlocks'); box.innerHTML = '';
    order.forEach(function (id) {
      var n = nodes[id], t = n.type, h = '';
      if (t === 'message' || t === 'question' || t === 'handoff') h += field(L.text, '<textarea class="form-control form-control-sm" rows="2" maxlength="1000" data-k="text">' + esc(n.text) + '</textarea>', 12);
      if (t === 'question') { h += field(L.var, inp('var', n.var, 'email'), 4) + field(L.options, '<textarea class="form-control form-control-sm" rows="2" data-k="options">' + esc((n.options || []).join('\n')) + '</textarea>', 8); }
      if (t === 'condition') { h += field(L.var, inp('var', n.var), 3) + field(L.op, '<select class="form-select form-select-sm" data-k="op">' + ['equals', 'contains', 'not_empty', 'number_gt'].map(function (o) { return '<option' + (n.op === o ? ' selected' : '') + '>' + o + '</option>'; }).join('') + '</select>', 3) + field(L.value, inp('value', n.value), 6) + field(L.yes, sel(id, 'yes', n.yes, true), 6) + field(L.no, sel(id, 'no', n.no, true), 6); }
      if (t === 'tag') h += field(L.tagname, '<input class="form-control form-control-sm" list="fTags" data-k="tag" value="' + esc(n.tag) + '">', 12);
      if (t === 'deal') h += field(L.title, inp('title', n.title), 12);
      if (t === 'ai') h += field(L.prompt, '<textarea class="form-control form-control-sm" rows="2" maxlength="1000" data-k="prompt">' + esc(n.prompt) + '</textarea>', 12);
      if (t === 'handoff') h += field(L.note, inp('note', n.note), 12);
      if (t !== 'condition' && t !== 'handoff' && t !== 'end') h += field(L.next, sel(id, 'next', n.next, true), 6);
      var d = document.createElement('div');
      d.className = 'card border-0 shadow-sm mb-2'; d.draggable = true; d.dataset.id = id;
      d.innerHTML = '<div class="card-body py-2"><div class="d-flex justify-content-between mb-1"><span><i class="bi bi-grip-vertical" style="cursor:grab"></i> <strong>' + esc(id) + '</strong> · ' + L[t] + '</span><button type="button" class="btn btn-link btn-sm text-danger p-0" data-del="' + id + '">' + L.del + '</button></div><div class="row g-2">' + h + '</div></div>';
      box.appendChild(d);
    });
    var s = $('fStart'); s.innerHTML = order.map(function (o) { return '<option value="' + o + '"' + (o === flow.start ? ' selected' : '') + '>' + o + ' · ' + L[nodes[o].type] + '</option>'; }).join('');
    if (!flow.start && order.length) { flow.start = order[0]; s.value = flow.start; }
  }
  var dl = document.createElement('datalist'); dl.id = 'fTags'; dl.innerHTML = tags.map(function (t) { return '<option value="' + esc(t) + '">'; }).join(''); document.body.appendChild(dl);
  $('fBlocks').addEventListener('input', function (e) {
    var k = e.target.dataset.k, id = e.target.closest('[data-id]').dataset.id; if (!k) return;
    var v = e.target.value; nodes[id][k] = k === 'options' ? v.split('\n').map(function (x) { return x.trim(); }).filter(Boolean) : v;
  });
  $('fBlocks').addEventListener('change', function (e) { if (e.target.tagName === 'SELECT') { var k = e.target.dataset.k, id = e.target.closest('[data-id]').dataset.id; nodes[id][k] = e.target.value; } });
  $('fBlocks').addEventListener('click', function (e) {
    var id = e.target.dataset.del; if (!id) return; delete nodes[id]; order = order.filter(function (o) { return o !== id; });
    Object.keys(nodes).forEach(function (o) { ['next', 'yes', 'no'].forEach(function (k) { if (nodes[o][k] === id) delete nodes[o][k]; }); });
    if (flow.start === id) flow.start = order[0] || null; render();
  });
  var dragId = null;
  $('fBlocks').addEventListener('dragstart', function (e) { var c = e.target.closest('[data-id]'); dragId = c ? c.dataset.id : null; });
  $('fBlocks').addEventListener('dragover', function (e) { e.preventDefault(); });
  $('fBlocks').addEventListener('drop', function (e) {
    e.preventDefault(); var c = e.target.closest('[data-id]'); if (!c || !dragId || c.dataset.id === dragId) return;
    order.splice(order.indexOf(dragId), 1); order.splice(order.indexOf(c.dataset.id), 0, dragId); render();
  });
  document.querySelectorAll('[data-add]').forEach(function (b) {
    b.addEventListener('click', function () {
      var t = b.dataset.add, i = 1; while (nodes[t + '_' + i]) i++; var id = t + '_' + i;
      nodes[id] = {type: t}; if (t === 'question') nodes[id].var = 'answer'; order.push(id); render();
    });
  });
  $('fStart').addEventListener('change', function (e) { flow.start = e.target.value; });
  $('fSave').addEventListener('click', function () {
    var body = {name: $('fName').value, trigger: $('fTrigger').value, keywords: $('fKeys').value, start: flow.start, active: $('fActive').checked, nodes: {}};
    order.forEach(function (id) { body.nodes[id] = nodes[id]; });
    var url = flow.id ? '{{ url('flows') }}/' + flow.id : '{{ route('flows.store') }}';
    fetch(url, {method: flow.id ? 'PUT' : 'POST', headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}'}, body: JSON.stringify(body)})
      .then(function (r) { return r.json().then(function (j) { return [r.ok, j]; }); })
      .then(function (x) {
        var m = $('fMsg'); m.className = 'small me-2 ' + (x[0] ? 'text-success' : 'text-danger');
        m.textContent = x[0] ? (x[1].problems && x[1].problems.length ? x[1].problems[0] : L.saved) : (x[1].message || 'Error');
        if (x[0] && !flow.id) { flow.id = x[1].id; history.replaceState(null, '', '{{ url('flows') }}/' + flow.id); }
      });
  });
  render();
})();
</script>
@endsection
