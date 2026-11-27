const filterForm = document.querySelector('#filters-form');
const notice = document.querySelector('#notice');
const localTimeZone = Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';

document.querySelector('#time-zone').value = localTimeZone;
setCurrentLocalDateTime();

filterForm.addEventListener('submit', (event) => {
  event.preventDefault();
  refreshDashboard();
});

document.querySelector('#reset-filters').addEventListener('click', () => {
  const today = getLocalDateString(new Date());
  document.querySelector('#start-date').value = today;
  document.querySelector('#end-date').value = today;
  document.querySelector('#start-time').value = '00:00';
  document.querySelector('#end-time').value = '23:59';
  document.querySelector('#time-zone').value = localTimeZone;
  document.querySelector('#action-filter').value = 'ALL';
  document.querySelector('#search').value = '';
  refreshDashboard();
});

document.querySelector('#manual-form').addEventListener('submit', async (event) => {
  event.preventDefault();
  hideNotice();
  const form = event.currentTarget;
  const formData = new FormData(form);
  const localTimestamp = new Date(formData.get('timestamp'));
  const payload = {
    uid: formData.get('uid').trim(),
    staff_name: formData.get('staff_name').trim(),
    device_id: 'dashboard',
    action: formData.get('action'),
    timestamp: localTimestamp.toISOString(),
  };

  try {
    const response = await fetch('/api/attendance', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
    });
    const result = await response.json();
    if (!response.ok) throw new Error(result.error || `Request failed (${response.status}).`);
    showNotice('Attendance saved.', true);
    form.reset();
    setCurrentLocalDateTime();
    await refreshDashboard();
  } catch (error) {
    showNotice(error.message || 'Could not save attendance.');
  }
});

document.querySelectorAll('[data-export]').forEach((link) => {
  link.addEventListener('click', (event) => {
    event.preventDefault();
    const url = `/api/attendance/export/${link.dataset.export}?${filterQuery()}`;
    window.location.assign(url);
  });
});

async function refreshDashboard() {
  hideNotice();
  const query = filterQuery();
  updateExportLinks(query);
  setLoading('#records-body', 5);
  setLoading('#staff-body', 6);

  const filters = currentFilters();
  const dashboardRequest = fetch('/api/attendance/dashboard', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
      p_start_date: filters.start_date,
      p_end_date: filters.end_date,
      p_start_time: filters.start_time,
      p_end_time: filters.end_time,
      p_timezone: filters.time_zone,
      p_action: filters.action,
      p_search: filters.search,
    }),
  });

  try {
    const [dashboardResponse, recordsResponse] = await Promise.all([
      dashboardRequest,
      fetch(`/api/attendance/records?${query}`),
    ]);
    const dashboard = await responseJson(dashboardResponse);
    const records = await responseJson(recordsResponse);
    renderSummary(dashboard.summary, records.total);
    renderDaily(dashboard.daily);
    renderStaff(dashboard.staff, filters.time_zone);
    renderRecords(records.records, filters.time_zone);
    document.querySelector('#table-caption').textContent =
      `${records.total} matching ${records.total === 1 ? 'record' : 'records'}`;
  } catch (error) {
    setLoading('#records-body', 5, 'Could not load records');
    setLoading('#staff-body', 6, 'Could not load staff summary');
    showNotice(error.message || 'Could not load attendance data.');
  }
}

async function responseJson(response) {
  const result = await response.json();
  if (!response.ok) throw new Error(result.error || `Request failed (${response.status}).`);
  return result;
}

function currentFilters() {
  return Object.fromEntries(new FormData(filterForm).entries());
}

function filterQuery() {
  return new URLSearchParams(currentFilters()).toString();
}

function updateExportLinks(query) {
  document.querySelectorAll('[data-export]').forEach((link) => {
    link.href = `/api/attendance/export/${link.dataset.export}?${query}`;
  });
}

function renderSummary(summary, recordCount) {
  document.querySelector('#checked-in').textContent = summary.checked_in_now;
  document.querySelector('#scan-count').textContent = summary.scans_in_range;
  document.querySelector('#staff-count').textContent = summary.staff_in_range;
  document.querySelector('#record-count').textContent = recordCount;
}

function renderDaily(days) {
  const chart = document.querySelector('#daily-chart');
  chart.replaceChildren();
  if (!days.length || days.every((day) => day.scans === 0)) {
    chart.innerHTML = '<p class="chart-empty">No attendance for this date range.</p>';
    return;
  }
  const maxScans = Math.max(...days.map((day) => day.scans), 1);
  days.forEach((day) => {
    const column = document.createElement('div');
    column.className = 'bar-column';
    const count = document.createElement('span');
    count.className = 'bar-count';
    count.textContent = day.scans;
    const track = document.createElement('div');
    track.className = 'bar-track';
    const bar = document.createElement('div');
    bar.className = 'bar-fill';
    bar.style.height = `${Math.max((day.scans / maxScans) * 100, 3)}%`;
    bar.title = `${day.date}: ${day.scans} scans, ${day.staff_count} staff`;
    track.append(bar);
    const label = document.createElement('span');
    label.className = 'bar-date';
    label.textContent = day.date.slice(5);
    column.append(count, track, label);
    chart.append(column);
  });
}

function renderRecords(records, timeZone) {
  const body = document.querySelector('#records-body');
  body.replaceChildren();
  if (!records.length) {
    setLoading('#records-body', 5, 'No matching attendance records');
    return;
  }
  records.forEach((record) => {
    const row = document.createElement('tr');
    appendTextCell(row, record.staff_name, 'person-name');
    appendTextCell(row, record.uid);
    appendTextCell(row, record.device_id);
    const actionCell = document.createElement('td');
    const badge = document.createElement('span');
    badge.className = `action-pill action-${record.action.toLowerCase()}`;
    badge.textContent = record.action === 'IN' ? 'CHECKED IN' : 'CHECKED OUT';
    actionCell.append(badge);
    row.append(actionCell);
    appendTextCell(row, formatTimestamp(record.timestamp, timeZone));
    body.append(row);
  });
}

function renderStaff(staff, timeZone) {
  const body = document.querySelector('#staff-body');
  body.replaceChildren();
  if (!staff.length) {
    setLoading('#staff-body', 6, 'No staff attendance in this date range');
    return;
  }
  staff.forEach((person) => {
    const row = document.createElement('tr');
    appendTextCell(row, person.staff_name, 'person-name');
    appendTextCell(row, person.uid);
    appendTextCell(row, person.days_present);
    appendTextCell(row, person.scans);
    appendTextCell(row, person.first_in ? formatTimestamp(person.first_in, timeZone) : '—');
    appendTextCell(row, person.last_out ? formatTimestamp(person.last_out, timeZone) : '—');
    body.append(row);
  });
}

function appendTextCell(row, value, className = '') {
  const cell = document.createElement('td');
  cell.textContent = value;
  if (className) cell.className = className;
  row.append(cell);
}

function formatTimestamp(value, timeZone) {
  return new Intl.DateTimeFormat(undefined, {
    dateStyle: 'medium',
    timeStyle: 'short',
    timeZone,
  }).format(new Date(value));
}

function setLoading(selector, columns, message = 'Loading…') {
  const row = document.createElement('tr');
  const cell = document.createElement('td');
  cell.colSpan = columns;
  cell.className = 'empty-state';
  cell.textContent = message;
  row.append(cell);
  document.querySelector(selector).replaceChildren(row);
}

function setCurrentLocalDateTime() {
  const input = document.querySelector('#manual-form [name="timestamp"]');
  const localDate = new Date(Date.now() - new Date().getTimezoneOffset() * 60000);
  input.value = localDate.toISOString().slice(0, 16);
}

function getLocalDateString(date) {
  const year = date.getFullYear();
  const month = String(date.getMonth() + 1).padStart(2, '0');
  const day = String(date.getDate()).padStart(2, '0');
  return `${year}-${month}-${day}`;
}

function showNotice(message, success = false) {
  notice.textContent = message;
  notice.classList.toggle('success', success);
  notice.hidden = false;
}

function hideNotice() {
  notice.hidden = true;
  notice.classList.remove('success');
}

refreshDashboard();
