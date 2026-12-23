import { expect, test } from '@playwright/test';

test('shows the attendance dashboard', async ({ page }) => {
  await page.goto('/');
  await expect(page.getByRole('heading', { name: 'Attendance overview' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'CSV' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Excel' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'PDF' })).toBeVisible();
});

test('downloads the visible attendance in each export format', async ({ page }) => {
  const timestamp = new Date().toISOString();
  await page.route('**/rest/v1/rpc/get_attendance_dashboard', (route) =>
    route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({
        records: [
          {
            id: 1,
            uid: 'a1b2c3',
            staff_name: 'Jordan Lee',
            device_id: 'reader-1',
            action: 'IN',
            timestamp,
          },
        ],
        summary: { checked_in_now: 1, scans_in_range: 1, staff_in_range: 1 },
        daily: [{ date: timestamp.slice(0, 10), scans: 1, staff_count: 1 }],
        staff: [
          {
            uid: 'a1b2c3',
            staff_name: 'Jordan Lee',
            days_present: 1,
            scans: 1,
            first_in: timestamp,
            last_out: null,
            last_action: 'IN',
            last_scan: timestamp,
          },
        ],
      }),
    }),
  );
  await page.goto('/');
  await expect(page.getByRole('button', { name: 'CSV' })).toBeEnabled();

  for (const [format, extension] of [
    ['CSV', '.csv'],
    ['Excel', '.xlsx'],
    ['PDF', '.pdf'],
  ]) {
    const downloadPromise = page.waitForEvent('download');
    await page.getByRole('button', { name: format }).click();
    const download = await downloadPromise;
    expect(download.suggestedFilename()).toMatch(new RegExp(`${extension.replace('.', '\\.')}$`));
  }
});
