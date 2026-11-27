<!doctype html>
<html lang="en">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f5f7fb">
    <title>Attendance dashboard</title>
    <link rel="stylesheet" href="/static/dashboard.css">
    <script src="/static/dashboard.js" defer></script>
  </head>
  <body>
    <main class="shell">
      <header class="page-header">
        <div>
          <p class="eyebrow">RFID ATTENDANCE</p>
          <h1>Attendance dashboard</h1>
          <p class="subtitle">Review attendance activity, manage check-ins, and export reports.</p>
        </div>
        <span class="connection"><span class="connection-dot"></span> MySQL database</span>
      </header>

      <section class="panel filters" aria-labelledby="filters-heading">
        <div class="section-heading">
          <div>
            <p class="eyebrow">REPORT</p>
            <h2 id="filters-heading">Filters</h2>
          </div>
          <button class="button button-muted" id="reset-filters" type="button">Reset</button>
        </div>
        <form id="filters-form" class="filter-grid">
          <label>From date
            <input id="start-date" name="start_date" type="date" value="<?= htmlspecialchars($today, ENT_QUOTES, 'UTF-8') ?>" required>
          </label>
          <label>To date
            <input id="end-date" name="end_date" type="date" value="<?= htmlspecialchars($today, ENT_QUOTES, 'UTF-8') ?>" required>
          </label>
          <label>From time
            <input id="start-time" name="start_time" type="time" value="00:00" required>
          </label>
          <label>To time
            <input id="end-time" name="end_time" type="time" value="23:59" required>
          </label>
          <label>Time zone
            <input id="time-zone" name="time_zone" type="text" value="UTC" maxlength="80" required>
          </label>
          <label>Action
            <select id="action-filter" name="action">
              <option value="ALL">All actions</option>
              <option value="IN">Checked in</option>
              <option value="OUT">Checked out</option>
            </select>
          </label>
          <label class="search-field">Search staff or UID
            <input id="search" name="search" type="search" maxlength="100" placeholder="Name or RFID UID">
          </label>
          <button class="button button-primary apply-button" type="submit">Apply filters</button>
        </form>
        <div class="export-row" aria-label="Export filtered attendance">
          <span>Export filtered records</span>
          <a class="button button-outline" data-export="csv" href="#">CSV</a>
          <a class="button button-outline" data-export="xlsx" href="#">Excel</a>
          <a class="button button-outline" data-export="pdf" href="#">PDF</a>
        </div>
      </section>

      <div id="notice" class="notice" role="status" aria-live="polite" hidden></div>

      <section class="summary-grid" aria-label="Attendance summary">
        <article class="summary-card">
          <span class="summary-icon icon-green">IN</span>
          <div><p>Checked in now</p><strong id="checked-in">—</strong></div>
        </article>
        <article class="summary-card">
          <span class="summary-icon icon-blue">#</span>
          <div><p>Scans in selected period</p><strong id="scan-count">—</strong></div>
        </article>
        <article class="summary-card">
          <span class="summary-icon icon-violet">ID</span>
          <div><p>Staff in selected period</p><strong id="staff-count">—</strong></div>
        </article>
        <article class="summary-card">
          <span class="summary-icon icon-orange">↻</span>
          <div><p>Matching records</p><strong id="record-count">—</strong></div>
        </article>
      </section>

      <section class="content-grid">
        <article class="panel chart-panel">
          <div class="section-heading">
            <div><p class="eyebrow">ACTIVITY</p><h2>Daily attendance</h2></div>
          </div>
          <div id="daily-chart" class="daily-chart" aria-label="Daily attendance chart"></div>
        </article>
        <article class="panel manual-panel">
          <div class="section-heading">
            <div><p class="eyebrow">MANUAL ENTRY</p><h2>Mark attendance</h2></div>
          </div>
          <form id="manual-form" class="manual-form">
            <label>Staff name
              <input name="staff_name" type="text" maxlength="40" autocomplete="name" required>
            </label>
            <label>RFID UID
              <input name="uid" type="text" maxlength="32" required>
            </label>
            <div class="manual-row">
              <label>Action
                <select name="action" required>
                  <option value="IN">Check in</option>
                  <option value="OUT">Check out</option>
                </select>
              </label>
              <label>Time
                <input name="timestamp" type="datetime-local" required>
              </label>
            </div>
            <button class="button button-primary" type="submit">Save attendance</button>
          </form>
        </article>
      </section>

      <section class="panel table-panel">
        <div class="section-heading">
          <div><p class="eyebrow">ACTIVITY LOG</p><h2>Attendance records</h2></div>
          <span id="table-caption" class="table-caption">Filtered by selected date and time</span>
        </div>
        <div class="table-scroll">
          <table>
            <thead>
              <tr><th>Staff</th><th>UID</th><th>Device</th><th>Action</th><th>Time</th></tr>
            </thead>
            <tbody id="records-body">
              <tr><td class="empty-state" colspan="5">Loading attendance…</td></tr>
            </tbody>
          </table>
        </div>
      </section>

      <section class="panel table-panel staff-panel">
        <div class="section-heading">
          <div><p class="eyebrow">STAFF SUMMARY</p><h2>Attendance by staff</h2></div>
        </div>
        <div class="table-scroll">
          <table>
            <thead>
              <tr><th>Staff</th><th>UID</th><th>Days present</th><th>Scans</th><th>First in</th><th>Last out</th></tr>
            </thead>
            <tbody id="staff-body">
              <tr><td class="empty-state" colspan="6">Loading staff summary…</td></tr>
            </tbody>
          </table>
        </div>
      </section>
      <footer>Attendance records are stored in the MySQL database.</footer>
    </main>
  </body>
</html>
