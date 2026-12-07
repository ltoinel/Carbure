// Read-only member (role viewer, #539): every tab still reads the household data, the
// actions that would write it are not offered (the API refuses them anyway, see users.spec.js);
// what belongs to the member himself (insight alerts, profile, AI agent tokens) stays his
const { test, expect, tr, openTab, euros, currentMonth, offerBudgetCopy } = require('../fixtures');

/** First day of the current month (YYYY-MM-DD): the start of a tag holding its transactions */
function monthStart() {
    const { month, year } = currentMonth();
    return `${year}-${String(month).padStart(2, '0')}-01`;
}

/** Row of a transaction, by its label */
const row = (page, label) => page.locator('.transaction-item').filter({ hasText: label });

test('the transactions are read, none of them changed', async ({ viewerPage: page, api }) => {
    // A tag and a comment set by another member
    const [zinc] = await (await api.get('/api/transaction/search?query=PETIT%20ZINC')).json();
    const tag = await (await api.post('/api/tag', { data: { name: 'vacances', start_date: monthStart() } })).json();
    expect((await api.put('/api/transaction/tags', { data: { ids: [Number(zinc.id)], add: [Number(tag.id)] } })).ok()).toBeTruthy();
    expect((await api.put('/api/transaction/comment', { data: { id: Number(zinc.id), comment: 'Avec Paul' } })).ok()).toBeTruthy();
    await page.reload();

    // Said next to his name
    await expect(page.locator('.read-only-chip')).toHaveText(tr('role_viewer'));

    // The list and its filters
    await expect(row(page, 'CB SUPERMARCHE CASINO')).toBeVisible();
    await expect(row(page, 'CB RESTAURANT LE PETIT ZINC').locator('.transaction-comment')).toContainText('Avec Paul');
    await expect(page.getByRole('switch', { name: new RegExp(tr('uncategorizedCount', { count: 1 })) })).toBeVisible();
    await expect(page.getByRole('searchbox', { name: tr('searchPlaceholder') })).toBeVisible();

    // No selection, import, entry by hand, checking nor categorization
    const toolbar = page.locator('.transactions-toolbar');
    await expect(toolbar.getByRole('button', { name: tr('tagSelect') })).toHaveCount(0);
    await expect(toolbar.locator('.btn-import')).toHaveCount(0);
    await expect(page.getByRole('button', { name: tr('manualTransactionTitle') })).toHaveCount(0);
    await expect(page.locator('button.transaction-check')).toHaveCount(0);
    await expect(page.locator('.transactions-list .category-picker-button')).toHaveCount(0);
    // Whether a transaction is checked is still told, as an image with its name
    await expect(row(page, 'PRLV LOYER AGENCE').getByRole('img', { name: tr('transactionChecked') })).toBeVisible();
    await expect(row(page, 'CB BOULANGERIE PAUL').getByRole('img', { name: tr('transactionNotChecked') })).toBeVisible();

    // The detail: everything as text, nothing to save, focus inside the dialog
    await row(page, 'CB RESTAURANT LE PETIT ZINC').getByRole('button', { name: new RegExp(tr('transactionDetail')) }).click();
    const detail = page.getByRole('dialog', { name: tr('transactionDetail') });
    await expect(detail.getByRole('button', { name: tr('close') }).first()).toBeFocused();
    await expect(detail).toContainText(tr('transactionNotChecked'));
    await expect(detail.locator('.transaction-detail-category')).toHaveText('Restaurant');
    await expect(detail.locator('.transaction-detail-comment-text')).toHaveText('Avec Paul');
    await expect(detail.locator('.tag-chip')).toHaveText('#vacances');
    await expect(detail.locator('input, textarea, select')).toHaveCount(0);
    await expect(detail.locator('.category-picker-button, .tag-chip-remove')).toHaveCount(0);
    for (const name of [tr('save'), tr('deleteTransaction'), tr('splitButton'), tr('cancel')]) {
        await expect(detail.getByRole('button', { name, exact: true })).toHaveCount(0);
    }
    // Reading still offered: the similar transactions
    await expect(detail.getByRole('button', { name: tr('searchSimilarTransactions') })).toBeVisible();
    await detail.locator('.modal-footer').getByRole('button', { name: tr('close') }).click();
    await expect(detail).toHaveCount(0);
});

test('the budgets are read, not edited nor copied', async ({ viewerPage: page }) => {
    await openTab(page, tr('tabBudget'));
    await page.getByRole('tab', { name: tr('budgetConfigTab') }).click();
    const card = page.locator('.budget-card').filter({ has: page.locator('.budget-card-name', { hasText: /^Alimentation$/ }) });
    await expect(card).toBeVisible();
    await expect(page.locator('.budget-card-edit')).toHaveCount(0);
    await expect(page.locator('.budget-copy-button')).toHaveCount(0);
    // The transactions of a category, still opened from its card, without their check button
    await card.click();
    await expect(page.locator('.budget-transactions .transaction-item').filter({ hasText: 'CB SUPERMARCHE CASINO' })).toBeVisible();
    await expect(page.locator('.budget-transactions button.transaction-check')).toHaveCount(0);
});

test('the copy of the budgets of the previous month is not offered to him', async ({ viewerPage: page, api }) => {
    await offerBudgetCopy(api);
    // The API says the copy is possible: the portal does not offer it to a read-only member
    const status = page.waitForResponse(response => response.url().includes('/api/budget/copy?'));
    await openTab(page, tr('tabBudget'));
    await page.getByRole('tab', { name: tr('budgetConfigTab') }).click();
    expect((await (await status).json()).copyable).toBe(true);
    await expect(page.locator('.budget-copy-button')).toHaveCount(0);
});

test('the insights are read; only his own alert is set', async ({ viewerPage: page }) => {
    await openTab(page, tr('tabInsights'));
    const expenses = page.locator('.insight-card').filter({ has: page.locator('.insight-label', { hasText: /^Dépenses$/ }) });
    await expect(expenses.locator('.insight-value')).toHaveText(euros(-1584.2));
    // Not added, moved nor hidden for the household
    await expect(page.getByRole('button', { name: tr('addInsight') })).toHaveCount(0);
    await expect(page.locator('.insight-drag')).toHaveCount(0);
    await expect(page.getByRole('button', { name: tr('hideInsightOf', { name: 'Dépenses' }) })).toHaveCount(0);
    await expect(expenses.getByRole('button')).toHaveCount(1);

    // His alert (a route of his own): saved
    await expenses.getByRole('button', { name: tr('insightAlertOf', { name: 'Dépenses' }) }).click();
    const modal = page.getByRole('dialog', { name: tr('insightAlertOf', { name: 'Dépenses' }) });
    await modal.getByLabel(tr('insightAlertThreshold')).fill('2000');
    await modal.getByRole('button', { name: tr('save') }).click();
    await expect(page.locator('.toast')).toHaveText(tr('insightAlertSaved', { name: 'Dépenses' }));
    await expect(expenses.locator('.insight-alert-text')).toHaveText(tr('insightAlert_above', { amount: euros(2000) }));
});

test('the tags are read, not created, edited nor deleted', async ({ viewerPage: page, api }) => {
    await api.post('/api/tag', { data: { name: 'vacances', start_date: monthStart() } });
    await openTab(page, tr('tabTags'));
    await expect(page.locator('.tag-list-active .tag-name')).toHaveText('#vacances');
    await expect(page.getByRole('button', { name: tr('tagNew') })).toHaveCount(0);
    await expect(page.locator('.tag-item-actions')).toHaveCount(0);

    // Its summary, without its edit button
    await page.getByRole('button', { name: new RegExp(tr('tagSummaryOf', { name: 'vacances' })) }).click();
    await expect(page.locator('.tag-summary-title')).toContainText('#vacances');
    await expect(page.locator('.tag-summary-actions').getByRole('button', { name: tr('tagEdit') })).toHaveCount(0);
    await expect(page.getByRole('button', { name: tr('tagShowTransactions') })).toBeVisible();
});

test('the trends are read, the management tabs are not offered', async ({ viewerPage: page }) => {
    await openTab(page, tr('tabTrends'));
    await expect(page.locator('.trends-card').first()).toBeVisible();
    await expect(page.getByRole('button', { name: tr('trendChartAdd') })).toHaveCount(0);
    for (const tab of ['tabRules', 'tabAccounts', 'tabAdministration']) {
        await expect(page.locator('.tabs').getByRole('button', { name: tr(tab), exact: true })).toHaveCount(0);
    }
});

test('the rules are applied for him, none of them offered to change (#530)', async ({ viewerPage: page, request }) => {
    // Neither the Rules tab nor, on a phone, its entry of the menu "More"
    await expect(page.locator('.tabs').getByRole('button', { name: tr('tabRules'), exact: true })).toHaveCount(0);
    await page.setViewportSize({ width: 390, height: 844 });
    await page.locator('.bottom-nav').getByRole('button', { name: tr('navMore') }).click();
    const menu = page.getByRole('dialog', { name: 'marie' });
    await expect(menu.getByRole('button', { name: tr('tabAgents') })).toBeVisible();
    await expect(menu.getByRole('button', { name: tr('tabRules') })).toHaveCount(0);
    await page.keyboard.press('Escape');

    // The API still reads them to him, and refuses him every change of them
    const token = (await (await request.post('/api/user/login', { data: { username: 'marie', password: 'marie-password' } })).json()).token;
    const headers = { Authorization: `Bearer ${token}` };
    const rules = await (await request.get('/api/rule', { headers })).json();
    expect(rules.map(rule => rule.conditions[0].value)).toEqual(['SUPERMARCHE', 'RESTAURANT', 'LOYER', 'SALAIRE']);
    const ids = rules.map(rule => Number(rule.id)).reverse();
    for (const [method, url, data] of [['put', '/api/rule/order', { ids }], ['post', '/api/rule/count', { conditions: rules[0].conditions }],
        ['put', '/api/rule', { id: ids[0], category: 5, conditions: rules[3].conditions, enabled: false }], ['post', '/api/rule/apply', {}]]) {
        expect((await request[method](url, { headers, data })).status(), url).toBe(403);
    }
});

test('his own account stays his: profile and AI agent tokens', async ({ viewerPage: page }) => {
    await page.locator('.user-menu-toggle').click();
    await page.getByRole('menuitem', { name: tr('myProfile') }).click();
    await page.getByLabel(tr('firstname')).fill('Marion');
    await page.getByRole('button', { name: tr('save') }).click();
    await expect(page.locator('.toast')).toHaveText(tr('profileUpdated'));

    await openTab(page, tr('tabAgents'));
    await expect(page.locator('.tab-panel')).toBeVisible();
});
