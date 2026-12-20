@extends('layouts.app-master')

@section('template_title', __('Custom reports'))

@section('content')
@php
$jsL = ['deals' => __('Deals'), 'contacts' => __('Contacts'), 'tickets' => __('Tickets'), 'orders' => __('Orders'), 'charges' => __('Charges'), 'tasks' => __('Tasks'),
  'count' => __('Count'), 'sum' => __('Sum'), 'avg' => __('Average'), 'none' => __('(no grouping)'), 'saved' => __('Saved.'), 'name' => __('Name the report'), 'group' => __('Group'), 'value' => __('Value'), 'records' => __('Records'), 'total' => __('Total'), 'trunc' => __('Only the first 50,000 records were used.'), 'del' => __('Delete this report?')];
@endphp
<div class="container py-4" style="max-width:1000px" id="crApp">
  <h4 class="mb-1"><i class="bi bi-sliders me-1"></i> {{ __('Custom reports') }}</h4>
  <p class="text-muted small">{{ __('Pick what to analyse, filter it, group it and choose a metric. Save the report to run it again or download it as CSV.') }}</p>
  <div class="row g-3">
    <div class="col-lg-4">
      <div class="card border-0 shadow-sm"><div class="card-body">
        <label class="form-label small mb-0">{{ __('Report on') }}</label><select id="crEntity" class="form-select form-select-sm mb-2"></select>
        <div class="row g-2 mb-2"><div class="col-6"><label class="form-label small mb-0">{{ __('Metric') }}</label><select id="crMetric" class="form-select form-select-sm"></select></div>
          <div class="col-6"><label class="form-label small mb-0">{{ __('Field') }}</label><select id="crField" class="form-select form-select-sm"></select></div></div>
        <div class="row g-2 mb-2"><div class="col-7"><label class="form-label small mb-0">{{ __('Group by') }}</label><select id="crGroup" class="form-select form-select-sm"></select></div>
          <div class="col-5"><label class="form-label small mb-0">{{ __('Period') }}</label><select id="crBucket" class="form-select form-select-sm"></select></div></div>
        <div class="row g-2 mb-2"><div class="col-7"><label class="form-label small mb-0">{{ __('Date field') }}</label><select id="crDate" class="form-select form-select-sm"></select></div>
          <div class="col-5"><label class="form-label small mb-0">{{ __('Last N days') }}</label><input id="crDays" type="number" min="1" max="1825" class="form-control form-control-sm" value="90"></div></div>
        <label class="form-label small mb-0">{{ __('Filters') }}</label><div id="crFilters"></div>
        <button type="button" class="btn btn-link btn-sm p-0 mb-2" id="crAddF">+ {{ __('Add filter') }}</button>
        <div class="d-flex gap-2"><button type="button" class="btn btn-primary btn-sm" id="crRun">{{ __('Run') }}</button><button type="button" class="btn btn-outline-secondary btn-sm" id="crSave">{{ __('Save') }}</button></div>
      </div></div>
      <div class="card border-0 shadow-sm mt-3"><div class="card-body"><h6>{{ __('Saved reports') }}</h6><div id="crSaved" class="small"></div></div></div>
    </div>
    <div class="col-lg-8"><div class="card border-0 shadow-sm"><div class="card-body"><div id="crMsg" class="small text-danger mb-2"></div><div id="crOut" class="text-muted small">{{ __('Run a report to see the result.') }}</div></div></div></div>
  </div>
</div>
<script>
(function () {
  var meta = {!! json_encode($meta) !!}, saved = {!! json_encode($reports) !!}, L = {!! json_encode($jsL) !!};
  var $ = function (i) { return document.getElementById(i); }, tok = '{{ csrf_token() }}';
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]; }); }
  function opts(sel, list, labels, none) { sel.innerHTML = (none ? '<option value="">' + none + '</option>' : '') + list.map(function (x) { return '<option value="' + x + '">' + esc((labels && labels[x]) || x) + '</option>'; }).join(''); }
  opts($('crEntity'), Object.keys(meta.entities), L); opts($('crMetric'), meta.metrics, L); opts($('crBucket'), meta.buckets);
  function fields() { var e = meta.entities[$('crEntity').value]; opts($('crField'), e.nums); opts($('crGroup'), e.dims.concat(e.dates), null, L.none); opts($('crDate'), e.dates); $('crFilters').innerHTML = ''; toggle(); }
  function toggle() { $('crField').disabled = $('crMetric').value === 'count'; var e = meta.entities[$('crEntity').value]; $('crBucket').disabled = e.dates.indexOf($('crGroup').value) < 0; }
  $('crEntity').addEventListener('change', fields); $('crMetric').addEventListener('change', toggle); $('crGroup').addEventListener('change', toggle); fields();
  $('crAddF').addEventListener('click', function () {
    var e = meta.entities[$('crEntity').value], d = document.createElement('div'); d.className = 'd-flex gap-1 mb-1';
    d.innerHTML = '<select class="form-select form-select-sm" data-f="field">' + e.dims.concat(e.nums, e.dates).map(function (x) { return '<option>' + x + '</option>'; }).join('') + '</select><select class="form-select form-select-sm" data-f="op" style="max-width:90px">' + meta.ops.map(function (x) { return '<option>' + x + '</option>'; }).join('') + '</select><input class="form-control form-control-sm" data-f="value"><button type="button" class="btn btn-link btn-sm text-danger p-0">×</button>';
    d.querySelector('button').addEventListener('click', function () { d.remove(); }); $('crFilters').appendChild(d);
  });
  function def() {
    var f = []; $('crFilters').querySelectorAll('div').forEach(function (r) { f.push({field: r.querySelector('[data-f=field]').value, op: r.querySelector('[data-f=op]').value, value: r.querySelector('[data-f=value]').value}); });
    return {entity: $('crEntity').value, metric: $('crMetric').value, field: $('crField').value || null, group_by: $('crGroup').value || null, bucket: $('crBucket').value, date_field: $('crDate').value, days: $('crDays').value || null, filters: f, order: 'label'};
  }
  function post(url, body) { return fetch(url, {method: 'POST', headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': tok}, body: JSON.stringify(body)}).then(function (r) { return r.json().then(function (j) { return [r.ok, j]; }); }); }
  function show(res) {
    var max = Math.max.apply(null, res.rows.map(function (r) { return Math.abs(r.value); }).concat([1]));
    $('crOut').innerHTML = '<div class="fw-bold mb-2">' + L.total + ': ' + res.total + ' <span class="text-muted fw-normal">(' + res.count + ' ' + L.records.toLowerCase() + ')</span></div>' + (res.truncated ? '<div class="text-warning small mb-2">' + L.trunc + '</div>' : '') +
      '<table class="table table-sm align-middle"><thead><tr><th>' + L.group + '</th><th style="width:45%"></th><th class="text-end">' + L.value + '</th><th class="text-end">' + L.records + '</th></tr></thead><tbody>' +
      res.rows.map(function (r) { return '<tr><td>' + esc(r.label) + '</td><td><div style="background:#0d6efd;height:10px;border-radius:5px;width:' + Math.round(Math.abs(r.value) / max * 100) + '%"></div></td><td class="text-end">' + r.value + '</td><td class="text-end">' + r.count + '</td></tr>'; }).join('') + '</tbody></table>';
  }
  $('crRun').addEventListener('click', function () { $('crMsg').textContent = ''; post('{{ route('custom-reports.preview') }}', def()).then(function (x) { if (!x[0]) { $('crMsg').textContent = x[1].message || 'Error'; return; } show(x[1].data); }); });
  function list() {
    $('crSaved').innerHTML = saved.length ? saved.map(function (r) { return '<div class="d-flex justify-content-between border-bottom py-1"><a href="#" data-run="' + r.id + '">' + esc(r.name) + '</a><span><a href="{{ url('custom-reports') }}/' + r.id + '/csv">CSV</a> <a href="#" class="text-danger" data-del="' + r.id + '">×</a></span></div>'; }).join('') : '<span class="text-muted">—</span>';
  }
  $('crSaved').addEventListener('click', function (e) {
    var t = e.target; if (t.dataset.run) { e.preventDefault(); var r = saved.filter(function (x) { return x.id == t.dataset.run; })[0]; post('{{ route('custom-reports.preview') }}', r.definition).then(function (x) { if (x[0]) show(x[1].data); }); }
    if (t.dataset.del) { e.preventDefault(); if (!confirm(L.del)) return; fetch('{{ url('custom-reports') }}/' + t.dataset.del, {method: 'DELETE', headers: {'Accept': 'application/json', 'X-CSRF-TOKEN': tok}}).then(function () { saved = saved.filter(function (x) { return x.id != t.dataset.del; }); list(); }); }
  });
  $('crSave').addEventListener('click', function () {
    var n = prompt(L.name); if (!n) return; var b = def(); b.name = n;
    post('{{ route('custom-reports.store') }}', b).then(function (x) { if (!x[0]) { $('crMsg').textContent = x[1].message || 'Error'; return; } saved.push({id: x[1].data.id, name: n, definition: x[1].data.definition}); list(); $('crMsg').textContent = ''; });
  });
  list();
})();
</script>
@endsection
