// Administration > Devices: every device of the platform, the mobile apps and the web
// browsers of every member, and their removal after a confirmation (#576)
const { test, expect, tr } = require('../fixtures');

test('lists the devices of every member and removes one', async ({ adminPage: page, api }) => {
    const before = await (await api.get('/api/device/all')).json();
    const browser = before.find(d => d.kind === 'browser' && d.username === 'admin');
    expect(browser).toBeTruthy();

    await page.locator('.tabs').getByRole('button', { name: tr('tabAdministration'), exact: true }).click();
    await page.getByRole('tab', { name: tr('tabDevices'), exact: true }).click();
    const table = page.getByRole('table', { name: tr('adminDevicesTitle') });
    await expect(table).toBeVisible();
    await expect(table.locator('tbody tr')).toHaveCount(before.length);
    await expect(page.locator('.admin-devices')).toContainText(tr('adminDevicesHelp'));

    // The browser of this session: removed after a confirmation that says its session stays
    const row = table.locator('tbody tr').filter({ hasText: tr('adminDeviceBrowser') }).filter({ hasText: 'admin' }).first();
    await row.getByRole('button', { name: tr('deleteDevice') }).click();
    const dialog = page.getByRole('dialog', { name: tr('deleteDevice') });
    await expect(dialog).toContainText(tr('deleteDeviceSessionWarning', { user: 'admin' }));
    await dialog.getByRole('button', { name: tr('deleteDevice'), exact: true }).click();
    await expect(dialog).toHaveCount(0);
    await expect(table.locator('tbody tr')).toHaveCount(before.length - 1);
    await expect(page.getByRole('heading', { name: tr('adminDevicesTitle') })).toBeFocused();

    const after = await (await api.get('/api/device/all')).json();
    expect(after.some(d => d.kind === 'browser' && d.id === browser.id)).toBe(false);
    // Its session is not closed
    expect((await api.get('/api/user/me')).status()).toBe(200);
});

test('the devices of the platform are reserved to the administrators', async ({ userPage: page, request }) => {
    await expect(page.locator('.tabs').getByRole('button', { name: tr('tabAdministration'), exact: true })).toHaveCount(0);
    expect((await request.get('/api/device/all')).status()).toBe(401);
});
